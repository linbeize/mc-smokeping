<?php
/**
 * rrd_collector.php — 游戏内 ping（F3+3 同款）常驻采集器，只能 CLI 运行
 *
 *   php rrd_collector.php            # 前台运行（systemd 用）
 *   php rrd_collector.php -v         # 同时打印日志
 *
 * 对 mode = play 的每个目标保持一条登录到游戏阶段的连接，每 50ms 发一个 ping（20 次/秒，与原版客户端一致）。
 *  - 原始样本和每秒摘要写入 data/raw/（最近 24 小时，见 lib/ring.php）
 *  - 每分钟用这一分钟的全部样本算出真实分位数写入 RRD（保留更久，页面上超过 1 天的范围用它）
 *  - 更新 status/<id>.json、触发离线通知、写 collector.json 心跳
 * 连接断开期间的每个槽记为丢失（采集器在运行，但目标不可达）；采集器没运行的时间是空白。
 */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/rrd.php';
require __DIR__ . '/lib/ring.php';
require __DIR__ . '/lib/play_session.php';
require __DIR__ . '/lib/notify.php';
cli_only();

$opts = getopt('v');
$verbose = isset($opts['v']);
function clog(string $m): void { global $verbose; app_log('[collector] ' . $m); if ($verbose) echo '[' . date('H:i:s') . '] ' . $m . PHP_EOL; }

if (!rrd_available()) { clog('ERROR php-rrd extension not loaded'); exit(1); }
ensure_data_dir();
$lock = fopen(data_dir() . '/collector.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { clog('another collector is already running'); exit(0); }
ring_dir();

const FLUSH_DELAY_S = 3;   // 样本最长 2 秒超时，再留 1 秒余量后才落盘
const SLOTS_PER_SEC = 1000 / RING_SLOT_MS;

/** 每个目标的运行状态 */
class Track {
  public PlayLink $link; public Ring $raw; public Ring $sec; public array $t;
  public int $nextSec;                 // 下一个要落盘的秒
  public int $startSec;                // 开始采集的秒
  public int $curMin = -1;             // 当前累计的分钟编号
  public array $okMs = []; public int $lost = 0; public int $total = 0;   // 当前分钟累计
  public int $lastStatus = 0;
}

/** @var Track[] $tracks */
$tracks = [];
$lastReload = 0.0;
$lastBeat = 0.0;
$maxLagMs = 0.0;

function sync_targets(array &$tracks, int $nowSec): void {
  $want = [];
  foreach (targets(true) as $t) if (($t['mode'] ?? 'status') === 'play') $want[$t['id']] = $t;
  foreach ($tracks as $id => $tr) {
    if (!isset($want[$id]) || $want[$id]['host'] !== $tr->t['host'] || (int)$want[$id]['port'] !== (int)$tr->t['port']) {
      if ($tr->link->fp) @fclose($tr->link->fp);
      unset($tracks[$id]); clog("target $id removed/changed");
    } else $tr->t = $want[$id];
  }
  foreach ($want as $id => $t) {
    if (isset($tracks[$id])) continue;
    if (!is_file(rrd_path($id))) { $err = null; if (!rrd_create_target($id, $err)) { clog("ERROR $id rrd create failed: $err"); continue; } }
    try {
      $tr = new Track();
      $tr->t = $t; $tr->link = new PlayLink($id, $t['host'], (int)$t['port']);
      $tr->raw = ring_open_raw($id); $tr->sec = ring_open_sec($id);
      $tr->nextSec = $nowSec; $tr->startSec = $nowSec;
      $tracks[$id] = $tr; clog("target $id started ({$t['host']}:{$t['port']})");
    } catch (Throwable $e) { clog("ERROR $id: " . $e->getMessage()); }
  }
}

/** 落盘一秒：原始环 + 摘要环 + 分钟累计；跨分钟时先结算上一分钟 */
function flush_second(Track $tr, int $sec): void {
  $m = intdiv($sec, 60);
  if ($tr->curMin !== -1 && $m !== $tr->curMin) close_minute($tr);
  $tr->curMin = $m;
  // 连接断开期间记为丢失；但刚启动、还没连上的头几秒不算（否则每次重启采集器都会凭空多出一段丢包）
  $fp = $tr->link->firstPlay;
  $grace = $fp === null ? $tr->startSec + 10 : (int)ceil($fp);
  $vals = $tr->link->drain($sec * SLOTS_PER_SEC, $sec * SLOTS_PER_SEC + SLOTS_PER_SEC - 1, $sec < $grace ? RING_NONE : RING_LOST);
  $tr->raw->write($sec * SLOTS_PER_SEC, pack('v*', ...$vals));
  $tr->sec->write($sec, ring_sec_row($vals));
  foreach ($vals as $v) {
    $tr->total++;
    if ($v === RING_LOST) $tr->lost++; elseif ($v !== RING_NONE) $tr->okMs[] = $v / 10;
  }
  if ($sec % 10 === 9 && $tr->okMs !== [] ) write_status($tr, false);
}

function write_status(Track $tr, bool $final): void {
  $id = $tr->t['id'];
  $ok = $tr->okMs; sort($ok);
  $prev = read_status($id) ?? [];
  $p = $ok ? [percentile($ok, 0), percentile($ok, .25), percentile($ok, .5), percentile($ok, .75), percentile($ok, 1)] : [null, null, null, null, null];
  $r2 = function ($v) { return $v === null ? null : round($v, 2); };
  $loss = $tr->total > 0 ? $tr->lost / $tr->total : 1.0;
  $online = (bool)$ok;
  write_json(status_path($id), array_merge($prev, [
    'id' => $id, 'mode' => 'play', 'ts' => time(), 'online' => $online,
    'p0' => $r2($p[0]), 'p25' => $r2($p[1]), 'p50' => $r2($p[2]), 'p75' => $r2($p[3]), 'p100' => $r2($p[4]),
    'loss' => round($loss, 4), 'samples' => count($ok) + $tr->lost,
    'error' => $online ? null : ($tr->link->lastError ?? '没有收到 pong'),
    'last_error' => $tr->link->lastError ?? ($prev['last_error'] ?? null),
    'last_online_ts' => $online ? time() : ($prev['last_online_ts'] ?? null),
    'connected' => $tr->link->isPlaying(),
  ]));
}

function close_minute(Track $tr): void {
  $minEnd = ($tr->curMin + 1) * 60;
  $id = $tr->t['id'];
  if ($tr->total > 0) {
    $ok = $tr->okMs; sort($ok);
    if ($ok) {
      $f = array_map(function ($q) use ($ok) { return sprintf('%.3f', percentile($ok, $q)); }, [0, .25, .5, .75, 1]);
    } else $f = ['U', 'U', 'U', 'U', 'U'];
    $loss = $tr->lost / $tr->total;
    $upd = $minEnd . ':' . implode(':', $f) . ':' . sprintf('%.6f', $loss);
    if (!@rrd_update(rrd_path($id), [$upd])) clog("WARN $id rrd_update: " . rrd_error());
    write_status($tr, true);
    try { process_alerts([$tr->t], $minEnd - 60); } catch (Throwable $e) { clog('ERROR notify: ' . $e->getMessage()); }
    clog(sprintf('%s minute p50=%s loss=%.1f%% n=%d', $id, $ok ? sprintf('%.1fms', percentile($ok, .5)) : 'U', $loss * 100, $tr->total));
  }
  $tr->okMs = []; $tr->lost = 0; $tr->total = 0;
}

clog('collector started pid=' . getmypid() . ' v' . MC3_VERSION);
$running = true;
if (function_exists('pcntl_async_signals')) {
  pcntl_async_signals(true);
  foreach ([SIGTERM, SIGINT] as $sig) pcntl_signal($sig, function () use (&$running) { $running = false; });
}

$lastSlot = (int)floor(microtime(true) * 1000 / RING_SLOT_MS);
while ($running) {
  $now = microtime(true);
  $loopStart = $now;

  if ($now - $lastReload >= 30) {
    settings(true);
    sync_targets($tracks, (int)floor($now));
    $lastReload = $now;
  }

  $slot = (int)floor($now * 1000 / RING_SLOT_MS);
  if ($slot > $lastSlot) {
    foreach ($tracks as $tr) { $tr->link->maintain($now); $tr->link->tick($slot, $now); $tr->link->expire(); }
    $lastSlot = $slot;
    // 落盘：所有早于 (当前秒 − 延迟) 的整秒
    $upTo = (int)floor($now) - FLUSH_DELAY_S;
    foreach ($tracks as $tr) {
      $n = 0;
      while ($tr->nextSec <= $upTo && $n++ < 120) { flush_second($tr, $tr->nextSec); $tr->nextSec++; }
    }
  }

  $r = $w = []; $map = [];
  foreach ($tracks as $tr) {
    $fp = $tr->link->fp;
    if (!$fp) continue;
    $map[(int)$fp] = $tr->link;
    if ($tr->link->wantsRead()) $r[] = $fp;
    if ($tr->link->wantsWrite()) $w[] = $fp;
  }
  if ($r || $w) {
    $e = null;
    // 最多等到下一个槽开始（对齐 50ms 节拍），读到数据立刻返回
    $wait = max(0, (int)((($lastSlot + 1) * RING_SLOT_MS / 1000 - microtime(true)) * 1e6));
    if (@stream_select($r, $w, $e, 0, min($wait, 20000))) {
      $t = microtime(true);
      foreach ($w as $fp) if (isset($map[(int)$fp])) $map[(int)$fp]->onWritable($t);
      foreach ($r as $fp) if (isset($map[(int)$fp])) $map[(int)$fp]->onReadable($t);
    }
  } else usleep($tracks ? 5000 : 500000);   // 没有游戏内目标时基本不占 CPU

  $lag = (microtime(true) - $loopStart) * 1000;
  if ($lag > $maxLagMs) $maxLagMs = $lag;
  if ($now - $lastBeat >= 5) {
    $lastBeat = $now;
    $info = [];
    foreach ($tracks as $id => $tr) $info[$id] = ['state' => $tr->link->state, 'connects' => $tr->link->connects, 'error' => $tr->link->lastError, 'up_since' => $tr->link->isPlaying() ? (int)$tr->link->playSince : null];
    write_json(data_dir() . '/collector.json', ['ts' => time(), 'pid' => getmypid(), 'php' => PHP_VERSION, 'version' => MC3_VERSION, 'targets' => $info, 'max_loop_ms' => round($maxLagMs, 1), 'mem_mb' => round(memory_get_usage(true) / 1048576, 1)]);
    $maxLagMs = 0.0;
  }
}
clog('collector stopped');
flock($lock, LOCK_UN);
