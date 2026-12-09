<?php
// api.php — 前台只读 JSON 接口
//   api.php?action=status                               所有可见目标的最新状态
//   api.php?action=series&target=ID&range=1d           图表数据（或 &start=..&end=..，epoch 秒）
//   api.php?action=fine&target=ID&range=1h             F3+3 精细数据（仅 play 模式目标，最长 1 天）
//   api.php?action=live&target=ID                      最近 240 个 ping（F3+3 实时图）
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/rrd.php';
require __DIR__ . '/lib/ring.php';
require_view(true);

$action = $_GET['action'] ?? 'status';

if ($action === 'status') {
  $list = [];
  $page = $_GET['page'] ?? '';
  foreach (visible_targets() as $t) {
    if ($page !== '' && (($t['mode'] === 'play') !== ($page === 'play'))) continue;
    $s = read_status($t['id']) ?? [];
    $list[] = [
      'id' => $t['id'], 'name' => $t['name'], 'host' => $t['host'], 'port' => $t['port'],
      'enabled' => $t['enabled'], 'mode' => $t['mode'],
      'stale' => !isset($s['ts']) || time() - $s['ts'] > 180,
    ] + array_intersect_key($s, array_flip(['connected', 'ts', 'online', 'p50', 'p0', 'p100', 'loss', 'version', 'players_online', 'players_max', 'motd']));
  }
  json_out(['ok' => true, 'now' => time(), 'targets' => $list]);
}

if ($action === 'series') {
  $t = find_target((string)($_GET['target'] ?? ''));
  if (!can_view_target($t)) json_out(['ok' => false, 'error' => '目标不存在'], 404);
  [$s, $e, $range, $custom] = resolve_time_window($_GET);
  if ($s === null) json_out(['ok' => false, 'error' => $range], 400);
  $rows = (int)($_GET['rows'] ?? 800);
  $data = rrd_series($t['id'], $s, $e, $rows);
  if (is_string($data)) json_out(['ok' => false, 'error' => $data], 500);
  json_out(['ok' => true, 'target' => $t['id'], 'name' => $t['name'], 'req_start' => $s, 'req_end' => $e, 'custom' => $custom] + $data);
}

if ($action === 'fine' || $action === 'live') {
  $t = find_target((string)($_GET['target'] ?? ''));
  if (!can_view_target($t)) json_out(['ok' => false, 'error' => '目标不存在'], 404);
  if ($t['mode'] !== 'play') json_out(['ok' => false, 'error' => '该目标不是游戏内 ping（F3+3）模式'], 400);
  if ($action === 'live') {
    $d = fine_live($t['id'], 240);
    if (is_string($d)) json_out(['ok' => false, 'error' => $d], 404);
    json_out(['ok' => true] + $d);
  }
  [$s, $e, $range, $custom] = resolve_time_window($_GET);
  if ($s === null) json_out(['ok' => false, 'error' => $range], 400);
  if ($e - $s > 86400 + 60) json_out(['ok' => false, 'error' => '精细数据只保留 24 小时'], 400);
  $data = fine_series($t['id'], $s, $e, (int)($_GET['rows'] ?? 800));
  if (is_string($data)) json_out(['ok' => false, 'error' => $data], 404);
  json_out(['ok' => true, 'target' => $t['id'], 'name' => $t['name'], 'req_start' => $s, 'req_end' => $e, 'custom' => $custom] + $data);
}

json_out(['ok' => false, 'error' => 'unknown action'], 400);
