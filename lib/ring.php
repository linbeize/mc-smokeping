<?php
// lib/ring.php — F3+3 风格的精细采样存储（最近 24 小时）
//
// 两个定长环形文件（写满后自动覆盖最旧的数据，文件大小固定）：
//   raw/<id>.raw  原始样本：每 50ms 一个槽，每槽 2 字节（单位 0.1ms），共 24h = 1,728,000 槽 ≈ 3.5MB
//   raw/<id>.sec  每秒摘要：每秒 12 字节（最小/P25/中位/P75/最大 + 丢失数 + 有效数），共 24h ≈ 1MB
// 超过 24 小时的数据由采集器每分钟写入 RRD（见 rrd_collector.php），这里不保存。
//
// 查询时按窗口自动选层：≤10 分钟用原始样本（可看到逐个 ping，与 F3+3 一致），更长用每秒摘要。

const RING_SLOT_MS   = 50;
const RING_SLOTS     = 1728000;   // 24h / 50ms
const RING_SEC_ROWS  = 86400;     // 24h / 1s
const RING_HDR       = 64;
const RING_LOST      = 0xFFFF;    // 发出了 ping，超时没收到回应
const RING_NONE      = 0xFFFE;    // 没有测量（采集器没在运行、连接断开期间等）
const RING_MAX_VAL   = 0xFFFD;    // 6553.3ms，超出的按此截断
const RING_SEC_BYTES = 12;
const FINE_RAW_MAX_WINDOW = 600;  // 秒；不超过这个窗口用原始样本

function ring_dir(): string {
  $d = data_dir() . '/raw';
  if (!is_dir($d)) @mkdir($d, 0775, true);
  return $d;
}

/** 毫秒 → 环形文件里的数值（0.1ms 为单位） */
function ring_encode(float $ms): int { return (int)min(RING_MAX_VAL, max(0, round($ms * 10))); }

/**
 * 定长环形文件。头部 64 字节：magic 'MC3R'、版本、槽宽、槽数、head（最后写入的绝对槽号，u64）。
 * 槽位置 = (绝对槽号 mod 槽数) × 每槽字节数 + 头部长度。
 */
class Ring {
  private $fp;
  private int $slots;
  private int $bytes;     // 每槽字节数
  private int $unit;      // 槽宽（毫秒或秒，仅写入头部做校验）
  private int $head = 0;  // 最后写入的绝对槽号，0 = 还没有数据
  private string $none;   // 一个「空」槽的二进制内容

  public function __construct(string $path, int $slots, int $bytes, int $unit, string $noneSlot) {
    $this->slots = $slots; $this->bytes = $bytes; $this->unit = $unit; $this->none = $noneSlot;
    $new = !is_file($path);
    $this->fp = @fopen($path, $new ? 'c+b' : 'r+b');
    if (!$this->fp) throw new RuntimeException("无法打开 $path");
    @chmod($path, 0664);
    if ($new || filesize($path) < RING_HDR + $slots * $bytes) $this->initialize();
    else $this->loadHeader();
  }

  private function initialize(): void {
    $this->head = 0;
    ftruncate($this->fp, 0);
    fseek($this->fp, 0);
    fwrite($this->fp, $this->header());
    // 预先全部填成「无数据」，之后读到没写过的位置也是正确的
    $chunk = str_repeat($this->none, 4096);
    $left = $this->slots;
    while ($left > 0) { $n = min($left, 4096); fwrite($this->fp, $n === 4096 ? $chunk : str_repeat($this->none, $n)); $left -= $n; }
    fflush($this->fp);
  }

  private function header(): string {
    return str_pad('MC3R' . pack('VVVP', 1, $this->unit, $this->slots, $this->head), RING_HDR, "\0");
  }

  private function loadHeader(): void {
    fseek($this->fp, 0);
    $h = (string)fread($this->fp, RING_HDR);
    if (strlen($h) < 24 || substr($h, 0, 4) !== 'MC3R') { $this->initialize(); return; }
    $v = unpack('Vver/Vunit/Vslots/Phead', substr($h, 4, 20));
    if ($v['slots'] !== $this->slots || $v['unit'] !== $this->unit) { $this->initialize(); return; }   // 参数变了：重建
    $this->head = (int)$v['head'];
  }

  public function head(): int { return $this->head; }

  /** 从绝对槽号 $start 起连续写入若干槽（$data 为已打包的二进制，长度是 bytes 的整数倍）。中间的空洞填「无数据」 */
  public function write(int $start, string $data): void {
    $count = intdiv(strlen($data), $this->bytes);
    if ($count <= 0) return;
    if ($this->head > 0 && $start > $this->head + 1) {
      $gap = min($start - $this->head - 1, $this->slots);
      $this->put($start - $gap, str_repeat($this->none, $gap));
    }
    $this->put($start, $data);
    $last = $start + $count - 1;
    if ($last > $this->head) {
      $this->head = $last;
      fseek($this->fp, 0);
      fwrite($this->fp, $this->header());
    }
    fflush($this->fp);
  }

  private function put(int $start, string $data): void {
    $count = intdiv(strlen($data), $this->bytes);
    $pos = $start % $this->slots; $done = 0;
    while ($done < $count) {
      $n = min($count - $done, $this->slots - $pos);
      fseek($this->fp, RING_HDR + $pos * $this->bytes);
      fwrite($this->fp, substr($data, $done * $this->bytes, $n * $this->bytes));
      $done += $n; $pos = 0;
    }
  }

  /** 读 [start, end]（含）的绝对槽号；范围外或已被覆盖的槽按「无数据」返回。返回长度 = (end-start+1)×bytes 的二进制 */
  public function read(int $start, int $end): string {
    if ($end < $start) return '';
    $count = $end - $start + 1;
    $oldest = max(1, $this->head - $this->slots + 1);
    $out = str_repeat($this->none, $count);
    $s = max($start, $oldest); $e = min($end, $this->head);
    if ($this->head <= 0 || $s > $e) return $out;
    $pos = $s % $this->slots; $left = $e - $s + 1; $dst = ($s - $start) * $this->bytes;
    while ($left > 0) {
      $n = min($left, $this->slots - $pos);
      fseek($this->fp, RING_HDR + $pos * $this->bytes);
      $chunk = (string)fread($this->fp, $n * $this->bytes);
      $out = substr_replace($out, $chunk, $dst, strlen($chunk));
      $left -= $n; $dst += $n * $this->bytes; $pos = 0;
    }
    return $out;
  }

  /** 文件被别的进程（采集器）更新后，重新读头部取得最新的 head */
  public function refresh(): void { $this->loadHeader(); }

  public function __destruct() { if (is_resource($this->fp)) fclose($this->fp); }
}

function ring_open_raw(string $id): Ring {
  return new Ring(ring_dir() . "/$id.raw", RING_SLOTS, 2, RING_SLOT_MS, pack('v', RING_NONE));
}

function ring_open_sec(string $id): Ring {
  return new Ring(ring_dir() . "/$id.sec", RING_SEC_ROWS, RING_SEC_BYTES, 1, str_repeat("\xff\xff", 5) . "\0\0");
}

/** 一秒的摘要行（$vals 为这一秒内各槽的原始值，包含 LOST/NONE） */
function ring_sec_row(array $vals): string {
  $ok = []; $lost = 0;
  foreach ($vals as $v) { if ($v === RING_LOST) $lost++; elseif ($v !== RING_NONE) $ok[] = $v; }
  if (!$ok) return str_repeat("\xff\xff", 5) . chr(min(255, $lost)) . "\0";
  sort($ok);
  return pack('v5CC', (int)round(percentile($ok, 0)), (int)round(percentile($ok, .25)), (int)round(percentile($ok, .5)),
    (int)round(percentile($ok, .75)), (int)round(percentile($ok, 1)), min(255, $lost), min(255, count($ok)));
}

/**
 * 查询精细数据，输出与 rrd_series() 相同的结构，前端图表可以直接使用。
 * @return array|string 失败返回错误信息
 */
function fine_series(string $id, int $start, int $end, int $buckets = 800) {
  $path = ring_dir() . "/$id.raw";
  if (!is_file($path)) return '该目标还没有精细数据（采集器未运行，或不是 F3+3 模式）';
  $buckets = max(50, min(1500, $buckets));
  $window = max(1, $end - $start);
  $names = ['p0', 'p25', 'p50', 'p75', 'p100', 'loss'];
  $out = ['start' => $start, 'end' => $end, 'ts' => []]; foreach ($names as $n) $out[$n] = [];

  if ($window <= FINE_RAW_MAX_WINDOW) {
    $ring = ring_open_raw($id);
    $s0 = (int)floor($start * 1000 / RING_SLOT_MS); $s1 = (int)floor($end * 1000 / RING_SLOT_MS);
    $total = $s1 - $s0 + 1;
    $per = max(1, (int)floor($total / $buckets));
    $bin = $ring->read($s0, $s1);
    $out['source'] = 'raw'; $out['step'] = round($per * RING_SLOT_MS / 1000, 3);
    for ($i = 0; $i < $total; $i += $per) {
      $n = min($per, $total - $i);
      $vals = array_values(unpack('v*', substr($bin, $i * 2, $n * 2)));
      $ok = []; $lost = 0;
      foreach ($vals as $v) { if ($v === RING_LOST) $lost++; elseif ($v !== RING_NONE) $ok[] = $v; }
      $out['ts'][] = round((($s0 + $i + $n) * RING_SLOT_MS) / 1000, 3);
      if ($ok) {
        sort($ok);
        foreach ([0, .25, .5, .75, 1] as $k => $q) $out[$names[$k]][] = round(percentile($ok, $q) / 10, 2);
        $out['loss'][] = round($lost / ($lost + count($ok)), 4);
      } else {
        foreach (['p0', 'p25', 'p50', 'p75', 'p100'] as $n2) $out[$n2][] = null;
        $out['loss'][] = $lost > 0 ? 1.0 : null;
      }
    }
    return $out;
  }

  $ring = ring_open_sec($id);
  $per = max(1, (int)ceil($window / $buckets));
  $bin = $ring->read($start, $end);
  $rows = $end - $start + 1;
  $out['source'] = 'sec'; $out['step'] = $per;
  for ($i = 0; $i < $rows; $i += $per) {
    $n = min($per, $rows - $i);
    $mins = $p25 = $p50 = $p75 = $maxs = []; $lost = 0; $okc = 0;
    for ($j = 0; $j < $n; $j++) {
      $r = unpack('v5/Clost/Cok', substr($bin, ($i + $j) * RING_SEC_BYTES, RING_SEC_BYTES));
      if ($r[1] === 0xFFFF) { $lost += $r['lost']; continue; }      // 该秒没有有效样本
      $mins[] = $r[1]; $p25[] = $r[2]; $p50[] = $r[3]; $p75[] = $r[4]; $maxs[] = $r[5];
      $lost += $r['lost']; $okc += $r['ok'];
    }
    $out['ts'][] = $start + $i + $n;
    if ($mins) {
      // 最小/最大取真实极值；P25/中位/P75 取各秒对应分位数的中位数（近似，但对稳定性判断足够）
      sort($p25); sort($p50); sort($p75);
      $out['p0'][] = round(min($mins) / 10, 2);
      $out['p25'][] = round(percentile($p25, .5) / 10, 2);
      $out['p50'][] = round(percentile($p50, .5) / 10, 2);
      $out['p75'][] = round(percentile($p75, .5) / 10, 2);
      $out['p100'][] = round(max($maxs) / 10, 2);
      $out['loss'][] = round($lost / max(1, $lost + $okc), 4);
    } else {
      foreach (['p0', 'p25', 'p50', 'p75', 'p100'] as $n2) $out[$n2][] = null;
      $out['loss'][] = $lost > 0 ? 1.0 : null;
    }
  }
  return $out;
}

/** F3+3 风格的实时图数据：最近 $n 个已确定的样本（毫秒，null = 丢失/无数据） */
function fine_live(string $id, int $n = 240) {
  $path = ring_dir() . "/$id.raw";
  if (!is_file($path)) return '该目标还没有精细数据';
  $ring = ring_open_raw($id);
  $head = $ring->head();
  if ($head <= 0) return '采集器还没有写入数据';
  $vals = array_values(unpack('v*', $ring->read($head - $n + 1, $head)));
  $ms = []; $ok = []; $lost = 0;
  foreach ($vals as $v) {
    if ($v === RING_NONE) { $ms[] = null; continue; }
    if ($v === RING_LOST) { $ms[] = null; $lost++; continue; }
    $ms[] = $v / 10; $ok[] = $v / 10;
  }
  sort($ok);
  $m = count($ok);
  return [
    'samples' => $ms, 'head_ts' => ($head * RING_SLOT_MS) / 1000, 'now' => microtime(true),
    'min' => $m ? $ok[0] : null, 'max' => $m ? $ok[$m - 1] : null,
    'avg' => $m ? round(array_sum($ok) / $m, 1) : null, 'p99' => $m ? round(percentile($ok, .99), 1) : null,
    'lost' => $lost, 'n' => count($ms),
  ];
}
