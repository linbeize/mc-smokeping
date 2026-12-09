<?php
// 离线单元测试：php tests/ring_test.php
// 不需要 php-rrd、不需要网络。用临时目录做数据目录。
$tmp = sys_get_temp_dir() . '/mc3t_' . getmypid();
@mkdir($tmp, 0775, true);
putenv("MC3_DATA_DIR=$tmp");
require __DIR__ . '/../lib/bootstrap.php';
if (!function_exists('rrd_update')) { function rrd_update() { return true; } function rrd_error() { return ''; } }
require __DIR__ . '/../lib/rrd.php';
require __DIR__ . '/../lib/ring.php';
require __DIR__ . '/../lib/play_session.php';

$fail = 0;
function ok($c, string $m) { global $fail; if (!$c) { $fail++; echo "FAIL: $m\n"; } else echo "ok   $m\n"; }

/* ---- Ring：写入、读取、空洞、回绕 ---- */
$r = new Ring("$tmp/t.ring", 100, 2, 50, pack('v', RING_NONE));
$r->write(10, pack('v*', 1, 2, 3));
$v = array_values(unpack('v*', $r->read(9, 14)));
ok($v === [RING_NONE, 1, 2, 3, RING_NONE, RING_NONE], 'ring read with None padding');
$r->write(20, pack('v*', 7));                       // 空洞 13..19
$v = array_values(unpack('v*', $r->read(12, 21)));
ok($v === [3, RING_NONE, RING_NONE, RING_NONE, RING_NONE, RING_NONE, RING_NONE, RING_NONE, 7, RING_NONE], 'gap is filled with None');
$r->write(150, pack('v*', 5, 6));                   // 超过 100 槽：回绕，旧数据被覆盖
$v = array_values(unpack('v*', $r->read(10, 12)));
ok($v === [RING_NONE, RING_NONE, RING_NONE], 'old slots overwritten after wrap return None');
ok(array_values(unpack('v*', $r->read(150, 151))) === [5, 6], 'wrapped data readable');
$r2 = new Ring("$tmp/t.ring", 100, 2, 50, pack('v', RING_NONE));
ok($r2->head() === 151, 'head persisted in header');
ok(array_values(unpack('v*', $r2->read(150, 151))) === [5, 6], 'reopen keeps data');

/* ---- 每秒摘要行 ---- */
$row = unpack('v5/Clost/Cok', ring_sec_row([100, 200, 300, 400, 500, RING_LOST, RING_NONE]));
ok($row[1] === 100 && $row[3] === 300 && $row[5] === 500 && $row['lost'] === 1 && $row['ok'] === 5, 'sec row percentiles/lost/ok');
$row = unpack('v5/Clost/Cok', ring_sec_row([RING_LOST, RING_LOST]));
ok($row[1] === 0xFFFF && $row['lost'] === 2 && $row['ok'] === 0, 'sec row with all lost');

/* ---- fine_series：原始层与摘要层 ---- */
$raw = ring_open_raw('x'); $sec = ring_open_sec('x');
$t0 = 1800000000;                                    // 整秒
for ($s = 0; $s < 120; $s++) {
  $vals = [];
  for ($i = 0; $i < 20; $i++) $vals[] = ($s === 60 && $i < 10) ? RING_LOST : 250 + ($i % 5) * 10;   // 第 60 秒前一半丢失
  $raw->write(($t0 + $s) * 20, pack('v*', ...$vals));
  $sec->write($t0 + $s, ring_sec_row($vals));
}
$a = fine_series('x', $t0, $t0 + 10, 50);
ok($a['source'] === 'raw' && min($a['p0']) == 25 && max($a['p100']) == 29 && count($a['ts']) > 40, 'raw layer values (ms)');
$a = fine_series('x', $t0 + 60, $t0 + 61, 50);
ok($a['source'] === 'raw' && max($a['loss']) > 0.9, 'raw layer shows loss');
$b = fine_series('x', $t0, $t0 + 119 + 700, 100);    // > 600s → 摘要层
ok($b['source'] === 'sec' && count($b['ts']) <= 110, 'sec layer selected for long window');
$loss = array_sum(array_map(function ($x) { return $x ?? 0; }, $b['loss']));
ok($loss > 0, 'sec layer carries loss');
ok(is_string(fine_series('nope', 0, 10)), 'missing ring returns error string');
$lv = fine_live('x', 240);
ok(is_array($lv) && $lv['n'] === 240 && $lv['lost'] === 0 && $lv['min'] == 25, 'fine_live summary');

function tk(PlayLink $l): string { fseek($l->fp, 0); $o = (string)stream_get_contents($l->fp); ftruncate($l->fp, 0); fseek($l->fp, 0); return $o; }

/* ---- PlayLink 协议（喂入服务器字节） ---- */
$now = microtime(true);
$l = new PlayLink('t1', 'localhost', 25565);
$l->state = 'login'; $l->fp = fopen('php://memory', 'r+');
$l->feed(pl_frame(2, str_repeat("\0", 20)), $now);
ok($l->state === 'config' && tk($l) === pl_frame(3), 'login success → login ack, config state');
$l->feed(pl_frame(14, "\x01abc") . pl_frame(4, pack('J', 5)), $now);
ok(tk($l) === pl_frame(7, "\x01abc") . pl_frame(4, pack('J', 5)), 'known packs and config keepalive echoed');
$l->feed(pl_frame(3), $now);
ok($l->state === 'play' && tk($l) === pl_frame(3), 'finish config → play');
$l->tick(1000, $now);   // 进入游戏后的头 2 秒不测
ok($l->drain(1000, 1000)[0] === RING_NONE && tk($l) === '', 'warmup slot is None and sends no ping');
$now += 3;
$l->tick(1000, $now); $l->tick(1001, $now);
$out = tk($l);
ok($out === pl_frame(36, pack('J', 1)) . pl_frame(36, pack('J', 2)), 'two pings with sequence numbers');
usleep(3000);
$l->feed(pl_frame(56, pack('J', 2)), $now);          // 只回第二个
$v = $l->drain(1000, 1001);
ok($v[0] === RING_NONE && $v[1] >= 30 && $v[1] < 500, 'pong gives RTT in 0.1ms units (got ' . $v[1] . ')');
// 分片到达（TCP 粘包/拆包）
$frame = pl_frame(56, pack('J', 1));
$l->feed(substr($frame, 0, 3), $now); $l->feed(substr($frame, 3), $now);
$v = $l->drain(1000, 1000);
ok($v[0] >= 0 && $v[0] < 0xFFFE, 'split frame reassembled');
$l->feed(pl_frame(39, pack('J', 9)), $now);
ok(tk($l) === pl_frame(26, pack('J', 9)), 'play keepalive echoed');
// 非法长度不能让解析卡死
$l->feed("\xff\xff\xff\xff\x0f", $now);
ok($l->state === 'down', 'invalid frame length → link failed and buffer reset');
// 在线验证服务器
$e = new PlayLink('t2', 'localhost', 25565); $e->state = 'login'; $e->fp = fopen('php://memory', 'r+');
$e->feed(pl_frame(1, 'x'), $now);
ok($e->state === 'down' && strpos($e->lastError, 'online-mode') !== false, 'encryption request reported clearly');
// 丢失：超时的 ping
$p = new PlayLink('t3', 'localhost', 25565); $p->state = 'play'; $p->fp = fopen('php://memory', 'r+');
$p->tick(5, $now); $p->fail('x', $now);
ok($p->drain(5, 5)[0] === RING_LOST, 'pending ping becomes LOST on disconnect');
ok(strlen(pl_offline_uuid('Notch')) === 16 && bin2hex(pl_offline_uuid('Notch'))[12] === '3', 'offline uuid is v3');

// 清理
foreach (glob("$tmp/raw/*") ?: [] as $f) @unlink($f);
@rmdir("$tmp/raw"); foreach (glob("$tmp/*") ?: [] as $f) @unlink($f); foreach (glob("$tmp/.*") ?: [] as $f) if (is_file($f)) @unlink($f);
@rmdir("$tmp/status"); @rmdir("$tmp/cache"); @rmdir("$tmp/trash"); @rmdir($tmp);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
