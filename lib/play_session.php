<?php
// lib/play_session.php — 游戏内 ping（F3+3 同款）所需的最小 Minecraft Java 客户端
//
// 以离线模式登录（不需要正版账号）并进入游戏阶段，之后每个游戏刻（50ms）发一个带编号的 ping，
// 服务器原样回 pong，延迟 = 收到 pong 的时间 − 发出 ping 的时间。这与客户端 F3+3 延迟图的做法一致
// （1.20.2 起游戏阶段才有 ping 包）。目标必须是不要求正版验证的服务器，例如本项目配套的测试服。
//
// 协议版本固定为 1.21.4（769）。非阻塞状态机：一个进程可以同时维护很多个连接。

const PLAY_PROTOCOL = 769;
// 1.21.4 的包 ID
const PLAY_ID = [
  'login_success' => 2, 'login_ack' => 3, 'login_disconnect' => 0, 'login_encryption' => 1, 'login_compression' => 3,
  'cfg_known_packs_cb' => 14, 'cfg_known_packs_sb' => 7, 'cfg_keepalive_cb' => 4, 'cfg_keepalive_sb' => 4,
  'cfg_finish_cb' => 3, 'cfg_finish_sb' => 3, 'cfg_disconnect' => 2,
  'play_keepalive_cb' => 39, 'play_keepalive_sb' => 26, 'play_ping_sb' => 36, 'play_pong_cb' => 56, 'play_disconnect' => 29,
];
const PLAY_PING_TIMEOUT_NS = 2000000000;   // 2 秒没回应算丢失
const PLAY_DEAD_AFTER_NS   = 6000000000;   // 6 秒完全没有 pong：认为连接已死，重连
const PLAY_WARMUP_S = 2.0;                 // 进入游戏后先等这么久再开始测（避开登录时的区块/数据洪流）
const PLAY_CONNECT_TIMEOUT = 5.0;          // 连接/登录阶段最长等待秒数
const PLAY_MAX_FRAME       = 8388608;

function pl_varint(int $n): string {
  $n &= 0xFFFFFFFF; $o = '';
  do { $b = $n & 0x7F; $n >>= 7; if ($n) $b |= 0x80; $o .= chr($b); } while ($n);
  return $o;
}
function pl_str(string $s): string { return pl_varint(strlen($s)) . $s; }
function pl_frame(int $id, string $body = ''): string { $d = pl_varint($id) . $body; return pl_varint(strlen($d)) . $d; }

/** 离线模式 UUID（与原版一致：md5("OfflinePlayer:" + 名字)，设置 v3 标志位） */
function pl_offline_uuid(string $name): string {
  $h = md5('OfflinePlayer:' . $name, true);
  $h[6] = chr((ord($h[6]) & 0x0F) | 0x30);
  $h[8] = chr((ord($h[8]) & 0x3F) | 0x80);
  return $h;
}

class PlayLink {
  public string $id;
  public string $host;
  public int $port;
  public string $name;
  /** down | connecting | login | config | play */
  public string $state = 'down';
  public $fp = null;
  public ?string $lastError = null;
  public float $stateSince = 0.0;
  public float $playSince = 0.0;
  public float $nextConnectAt = 0.0;
  public int $connects = 0;
  public ?float $firstPlay = null;   // 本进程第一次进入游戏阶段的时间

  private string $rbuf = '';
  private string $wbuf = '';
  private int $backoff = 1;
  private int $seq = 0;
  /** seq => [槽号, 发出时的 hrtime(ns)] */
  private array $pending = [];
  /** 槽号 => 数值（0.1ms 为单位，或 RING_LOST） */
  private array $vals = [];
  private int $lastPongNs = 0;
  private string $addr = '';
  private float $addrAt = 0.0;

  public function __construct(string $id, string $host, int $port) {
    $this->id = $id; $this->host = $host; $this->port = $port;
    $this->name = 'mc3-' . substr(preg_replace('/[^A-Za-z0-9_]/', '', $id), 0, 11);
    $this->stateSince = microtime(true);
  }

  /* ------------------------------------------------------------ 连接管理 */

  public function wantsRead(): bool { return $this->fp !== null && $this->state !== 'connecting'; }
  public function wantsWrite(): bool { return $this->fp !== null && ($this->state === 'connecting' || $this->wbuf !== ''); }

  /** 调度入口：每次循环调用，处理重连与连接超时 */
  public function maintain(float $now): void {
    if ($this->state === 'down' && $now >= $this->nextConnectAt) $this->connect($now);
    elseif (in_array($this->state, ['connecting', 'login', 'config'], true) && $now - $this->stateSince > PLAY_CONNECT_TIMEOUT) {
      $this->fail("连接/登录超时（停在 {$this->state} 阶段）", $now);
    } elseif ($this->state === 'play' && $this->lastPongNs > 0 && hrtime(true) - $this->lastPongNs > PLAY_DEAD_AFTER_NS) {
      $this->fail('6 秒内没有收到 pong', $now);
    }
  }

  private function resolve(float $now): string {
    if ($this->addr !== '' && $now - $this->addrAt < 300) return $this->addr;
    $ip = $this->host;
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
      // 先找 IPv4；只有 AAAA 记录的域名（纯 IPv6 节点）gethostbyname 解析不到，再查 AAAA
      $r = @gethostbyname($this->host);
      $ip = ($r !== $this->host) ? $r : '';
      if ($ip === '' && function_exists('dns_get_record')) {
        foreach ((array)@dns_get_record($this->host, DNS_AAAA) as $rec) if (!empty($rec['ipv6'])) { $ip = $rec['ipv6']; break; }
      }
    }
    $this->addr = $ip; $this->addrAt = $now;
    return $ip;
  }

  private function connect(float $now): void {
    $ip = $this->resolve($now);
    if ($ip === '') { $this->fail('域名解析失败', $now); return; }
    $target = (strpos($ip, ':') !== false ? "[$ip]" : $ip) . ':' . $this->port;
    // 必须关掉 Nagle（与原版客户端一致）：否则 50ms 一次的小包会被攒在一起发，延迟读数出现锯齿状假抖动
    $ctx = stream_context_create(['socket' => ['tcp_nodelay' => true]]);
    $fp = @stream_socket_client("tcp://$target", $en, $es, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $ctx);
    if (!$fp) { $this->fail("连接失败：$es", $now); return; }
    stream_set_blocking($fp, false);
    $this->fp = $fp; $this->rbuf = ''; $this->wbuf = '';
    $this->setState('connecting', $now);
    $this->connects++;
  }

  public function onWritable(float $now): void {
    if ($this->state === 'connecting') {
      if (@stream_socket_get_name($this->fp, true) === false) { $this->fail('连接被拒绝或超时', $now); return; }
      $hs = pl_varint(PLAY_PROTOCOL) . pl_str($this->host) . pack('n', $this->port) . pl_varint(2);
      $this->wbuf = pl_frame(0, $hs) . pl_frame(0, pl_str($this->name) . pl_offline_uuid($this->name));
      $this->setState('login', $now);
    }
    $this->flush($now);
  }

  private function flush(float $now): void {
    if ($this->wbuf === '' || !$this->fp) return;
    $n = @fwrite($this->fp, $this->wbuf);
    if ($n === false) { $this->fail('写入失败', $now); return; }
    $this->wbuf = (string)substr($this->wbuf, $n);
  }

  public function onReadable(float $now): void {
    if (!$this->fp) return;
    for ($i = 0; $i < 64; $i++) {                       // 一次最多读 64 块，避免被大数据流独占
      $chunk = @fread($this->fp, 65536);
      if ($chunk === false || $chunk === '') {
        if (feof($this->fp)) $this->fail('连接被服务器关闭', $now);
        return;
      }
      $this->rbuf .= $chunk;
      $this->parse($now);
      if (!$this->fp || strlen($chunk) < 65536) return;
    }
  }

  private function setState(string $s, float $now): void {
    $this->state = $s; $this->stateSince = $now;
    if ($s === 'play') { if ($this->firstPlay === null) $this->firstPlay = $now; $this->playSince = $now; $this->lastPongNs = hrtime(true); $this->backoff = 1; }
  }

  /** 连接失败/断开：未回应的 ping 记为丢失，退避后重连 */
  public function fail(string $reason, float $now): void {
    $this->lastError = $reason;
    if ($this->fp) { @fclose($this->fp); $this->fp = null; }
    foreach ($this->pending as [$slot]) $this->vals[$slot] = RING_LOST;
    $this->pending = []; $this->rbuf = ''; $this->wbuf = '';
    $this->setState('down', $now);
    $this->nextConnectAt = $now + $this->backoff;
    $this->backoff = min(30, $this->backoff * 2);
  }

  /* ------------------------------------------------------------ 协议解析 */

  /** 测试用：直接喂入服务器发来的字节 */
  public function feed(string $bytes, float $now): void { $this->rbuf .= $bytes; $this->parse($now); }
  public function takeOutput(): string { $o = $this->wbuf; $this->wbuf = ''; return $o; }

  private function parse(float $now): void {
    $buf = $this->rbuf; $len = strlen($buf); $off = 0;
    while ($this->fp !== null || $this->state !== 'down') {
      $r = 0; $s = 0; $i = $off; $ok = false;
      while ($i < $len && $s <= 28) { $b = ord($buf[$i++]); $r |= ($b & 0x7F) << $s; if (!($b & 0x80)) { $ok = true; break; } $s += 7; }
      if (!$ok) break;
      if ($r < 1 || $r > PLAY_MAX_FRAME) { $this->fail("收到非法数据包长度 $r", $now); return; }
      if ($len - $i < $r) break;
      $frame = substr($buf, $i, $r);
      $off = $i + $r;
      $this->handleFrame($frame, $now);
      if ($this->state === 'down') return;
    }
    $this->rbuf = $off > 0 ? (string)substr($buf, $off) : $buf;
  }

  private function handleFrame(string $f, float $now): void {
    $id = 0; $s = 0; $i = 0; $n = strlen($f);
    while ($i < $n) { $b = ord($f[$i++]); $id |= ($b & 0x7F) << $s; if (!($b & 0x80)) break; $s += 7; }
    $body = (string)substr($f, $i);

    switch ($this->state) {
      case 'login':
        if ($id === PLAY_ID['login_success']) { $this->wbuf .= pl_frame(PLAY_ID['login_ack']); $this->setState('config', $now); }
        elseif ($id === PLAY_ID['login_disconnect']) $this->fail('服务器拒绝登录：' . substr(preg_replace('/[^\x20-\x7e]+/', ' ', $body), 0, 120), $now);
        elseif ($id === PLAY_ID['login_encryption']) $this->fail('服务器要求正版验证（online-mode），无法用于游戏内 ping', $now);
        elseif ($id === PLAY_ID['login_compression']) $this->fail('服务器启用了压缩，暂不支持', $now);
        break;
      case 'config':
        if ($id === PLAY_ID['cfg_known_packs_cb']) $this->wbuf .= pl_frame(PLAY_ID['cfg_known_packs_sb'], $body);
        elseif ($id === PLAY_ID['cfg_keepalive_cb']) $this->wbuf .= pl_frame(PLAY_ID['cfg_keepalive_sb'], $body);
        elseif ($id === PLAY_ID['cfg_finish_cb']) { $this->wbuf .= pl_frame(PLAY_ID['cfg_finish_sb']); $this->setState('play', $now); }
        elseif ($id === PLAY_ID['cfg_disconnect']) $this->fail('服务器在配置阶段断开了连接', $now);
        break;
      case 'play':
        if ($id === PLAY_ID['play_pong_cb'] && strlen($body) === 8) $this->onPong(unpack('Jseq', $body)['seq']);
        elseif ($id === PLAY_ID['play_keepalive_cb']) $this->wbuf .= pl_frame(PLAY_ID['play_keepalive_sb'], $body);
        elseif ($id === PLAY_ID['play_disconnect']) $this->fail('服务器在游戏中断开了连接', $now);
        break;
    }
    $this->flush($now);
  }

  /* ------------------------------------------------------------ ping 与样本 */

  /** 每个 50ms 的槽调用一次：发出 ping。连接不在游戏阶段时这个槽就是「无数据」 */
  public function tick(int $slot, float $now): void {
    if ($this->state !== 'play') return;
    // 刚进入游戏的头 2 秒服务器在灌区块等数据，ping 会排在后面，那不是网络延迟：不测（记为无数据）
    if ($now - $this->playSince < PLAY_WARMUP_S) { $this->vals[$slot] = RING_NONE; return; }
    $seq = ++$this->seq;
    $this->pending[$seq] = [$slot, hrtime(true)];
    $this->wbuf .= pl_frame(PLAY_ID['play_ping_sb'], pack('J', $seq));
    $this->flush($now);
  }

  private function onPong(int $seq): void {
    if (!isset($this->pending[$seq])) return;
    [$slot, $t0] = $this->pending[$seq];
    unset($this->pending[$seq]);
    $t1 = hrtime(true);
    $this->lastPongNs = $t1;
    $this->vals[$slot] = ring_encode(($t1 - $t0) / 1e6);
  }

  /** 超过 2 秒没回应的 ping 记为丢失 */
  public function expire(): void {
    if (!$this->pending) return;
    $limit = hrtime(true) - PLAY_PING_TIMEOUT_NS;
    foreach ($this->pending as $seq => [$slot, $t0]) {
      if ($t0 > $limit) break;                          // pending 按发出顺序排列，后面的更新
      $this->vals[$slot] = RING_LOST; unset($this->pending[$seq]);
    }
  }

  /**
   * 取出槽号 [$from, $to] 的最终结果并从内存中清除。没有记录的槽（没连接、没发 ping）为 RING_NONE。
   * @return int[] 按槽号顺序
   */
  public function drain(int $from, int $to, int $missing = RING_NONE): array {
    $out = [];
    for ($s = $from; $s <= $to; $s++) {
      $out[] = $this->vals[$s] ?? $missing;
      unset($this->vals[$s]);
    }
    return $out;
  }

  public function isPlaying(): bool { return $this->state === 'play'; }
}

/**
 * 同步地对一个目标做一次游戏内 ping 测试（给后台「测试连接」和命令行用）。
 * @return array{ok:bool,error:?string,samples:int,lost:int,min:?float,p50:?float,p99:?float,max:?float,avg:?float,connect_ms:?float}
 */
function play_probe_once(string $host, int $port, float $seconds = 3.0): array {
  $link = new PlayLink('probe', $host, $port);
  $res = ['ok' => false, 'error' => null, 'samples' => 0, 'lost' => 0, 'min' => null, 'p50' => null, 'p99' => null, 'max' => null, 'avg' => null, 'connect_ms' => null];
  $t0 = microtime(true); $deadline = $t0 + PLAY_CONNECT_TIMEOUT + $seconds;
  $slot = (int)floor($t0 * 1000 / RING_SLOT_MS); $first = null; $last = $slot;
  while (microtime(true) < $deadline) {
    $now = microtime(true);
    $link->maintain($now);
    if ($link->state === 'down' && $link->lastError !== null && $link->connects > 0) { $res['error'] = $link->lastError; break; }
    if ($link->isPlaying() && $first === null) { $first = $now; $res['connect_ms'] = round(($now - $t0) * 1000, 1); $last = (int)floor($now * 1000 / RING_SLOT_MS); }
    if ($first !== null && $now - $first >= $seconds + PLAY_WARMUP_S) break;
    $r = $link->wantsRead() ? [$link->fp] : []; $w = $link->wantsWrite() ? [$link->fp] : []; $e = null;
    if ($r || $w) {
      if (@stream_select($r, $w, $e, 0, 10000)) {
        if ($w) $link->onWritable(microtime(true));
        if ($r) $link->onReadable(microtime(true));
      }
    } else usleep(10000);
    $cur = (int)floor(microtime(true) * 1000 / RING_SLOT_MS);
    if ($first !== null && $cur > $last) { $link->tick($cur, microtime(true)); $last = $cur; }
    $link->expire();
  }
  if ($first !== null) {                                    // 等最后几个 pong 回来
    $until = microtime(true) + 0.6;
    while (microtime(true) < $until) { $r = [$link->fp]; $w = $e = null; if ($link->fp && @stream_select($r, $w, $e, 0, 20000)) $link->onReadable(microtime(true)); }
    $link->expire();
    $vals = $link->drain((int)floor($first * 1000 / RING_SLOT_MS), $last);
    $ok = []; $lost = 0;
    foreach ($vals as $v) { if ($v === RING_LOST) $lost++; elseif ($v !== RING_NONE) $ok[] = $v / 10; }
    sort($ok);
    $res['samples'] = count($ok); $res['lost'] = $lost;
    if ($ok) {
      $res['min'] = round($ok[0], 1); $res['max'] = round(end($ok), 1); $res['avg'] = round(array_sum($ok) / count($ok), 1);
      $res['p50'] = round(percentile($ok, .5), 1); $res['p99'] = round(percentile($ok, .99), 1); $res['ok'] = true;
    } else $res['error'] = $res['error'] ?? '没有收到任何 pong（服务器不支持游戏内 ping，需要 1.20.2+ 的服务端）';
  } elseif ($res['error'] === null) $res['error'] = $link->lastError ?? '未能进入游戏阶段';
  if ($link->fp) @fclose($link->fp);
  return $res;
}
