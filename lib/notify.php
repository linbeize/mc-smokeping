<?php
// lib/notify.php — 离线/恢复通知：Webhook（通用 JSON / 企业微信 / 钉钉 / 飞书 / Discord / Telegram）+ SMTP 邮件
//
// 判定规则（在 rrd_probe.php 父进程里每轮执行一次）：
//   - 一轮中 N 次探测全部失败 = 这一轮失败
//   - 连续失败轮数 ≥ threshold → 发送「离线」通知
//   - 离线期间按 repeat_minutes 重复提醒（0 = 不重复）
//   - 重新有成功探测 → 发送「恢复」通知（只有之前发过离线通知才发）
// 状态保存在 data/alerts.json，通知记录写在 data/notify.log（JSON Lines）

function notify_cfg(): array { return settings()['notify']; }
function alerts_path(): string { return data_dir() . '/alerts.json'; }
function notify_log_path(): string { return data_dir() . '/notify.log'; }

const NOTIFY_WEBHOOK_TYPES = [
  'generic'  => '通用 JSON（POST）',
  'wecom'    => '企业微信群机器人',
  'dingtalk' => '钉钉群机器人',
  'feishu'   => '飞书群机器人',
  'discord'  => 'Discord',
  'telegram' => 'Telegram Bot',
];

/* ============================ 状态机 ============================ */

/**
 * 每轮采集结束后调用。只处理本轮确实写入了状态的目标（子进程被杀等情况跳过，不计入失败）。
 * @param array[] $targets   本轮参与采集的目标
 * @param int     $roundStart 本轮开始时间
 */
function process_alerts(array $targets, int $roundStart): void {
  $cfg = notify_cfg();
  $old = read_json(alerts_path(), []);
  $new = [];
  $threshold = max(1, (int)$cfg['threshold']);
  $repeat = max(0, (int)$cfg['repeat_minutes']) * 60;
  $active = !empty($cfg['enabled']) && (!empty($cfg['webhook']['enabled']) || !empty($cfg['email']['enabled']));

  foreach ($targets as $t) {
    $id = $t['id'];
    $a = $old[$id] ?? ['state' => 'up', 'streak' => 0, 'down_since' => null, 'last_alert' => null];
    $s = read_status($id);
    if (!$s || (int)($s['ts'] ?? 0) < $roundStart) { $new[$id] = $a; continue; }
    $send = $active && !empty($t['notify']);

    if (!empty($s['online'])) {
      if ($a['state'] === 'down' && $a['last_alert'] && $send && !empty($cfg['on_recover'])) {
        notify_event('up', $t, $s, $a);
      }
      $a = ['state' => 'up', 'streak' => 0, 'down_since' => null, 'last_alert' => null];
    } else {
      $a['streak']++;
      if ($a['streak'] === 1) $a['down_since'] = (int)$s['ts'];
      if ($a['state'] === 'up' && $a['streak'] >= $threshold) {
        $a['state'] = 'down';
        if ($send) { notify_event('down', $t, $s, $a); $a['last_alert'] = time(); }
      } elseif ($a['state'] === 'down' && $send && (!$a['last_alert'] || ($repeat > 0 && time() - $a['last_alert'] >= $repeat))) {
        // 离线期间才开启通知时 last_alert 为空：补发一次
        notify_event($a['last_alert'] ? 'still_down' : 'down', $t, $s, $a);
        $a['last_alert'] = time();
      }
    }
    $new[$id] = $a;
  }
  // 保留不在本次列表里、但仍存在的目标（status 探测与 play 采集器各管各的，共用这个文件）；已删除的目标被清掉
  $passed = array_column($targets, 'id');
  foreach (targets() as $t) if (!in_array($t['id'], $passed, true) && isset($old[$t['id']])) $new[$t['id']] = $old[$t['id']];
  write_json(alerts_path(), $new);
}

/* ============================ 后台表单 ============================ */

/** 从表单读取通知配置；密码/密钥留空表示不修改 */
function notify_from_post(array $old, array &$errors, ?string $only = null): array {
  $n = $old;
  $n['enabled'] = !empty($_POST['enabled']);
  $n['on_recover'] = !empty($_POST['on_recover']);
  $n['threshold'] = max(1, min(60, (int)($_POST['threshold'] ?? 3)));
  $n['repeat_minutes'] = max(0, min(10080, (int)($_POST['repeat_minutes'] ?? 0)));
  $n['site_url'] = trim((string)($_POST['site_url'] ?? ''));
  if ($n['site_url'] !== '' && !preg_match('#^https?://#i', $n['site_url'])) $errors[] = '站点地址需以 http:// 或 https:// 开头';

  $w = $old['webhook'];
  $w['enabled'] = $only === 'webhook' || ($only === null && !empty($_POST['wh_enabled']));
  $w['type'] = isset(NOTIFY_WEBHOOK_TYPES[$_POST['wh_type'] ?? '']) ? $_POST['wh_type'] : 'generic';
  $w['url'] = trim((string)($_POST['wh_url'] ?? ''));
  $w['chat_id'] = trim((string)($_POST['wh_chat_id'] ?? ''));
  if (($_POST['wh_secret'] ?? '') !== '') $w['secret'] = trim((string)$_POST['wh_secret']);
  if (!empty($_POST['wh_secret_clear'])) $w['secret'] = '';
  if ($w['enabled']) {
    if ($w['url'] === '') $errors[] = 'Webhook 地址不能为空';
    elseif ($w['type'] !== 'telegram' && !preg_match('#^https?://#i', $w['url'])) $errors[] = 'Webhook 地址需以 http:// 或 https:// 开头';
    if ($w['type'] === 'telegram' && $w['chat_id'] === '') $errors[] = 'Telegram 需要填写 Chat ID';
  }
  $n['webhook'] = $w;

  $e = $old['email'];
  $e['enabled'] = $only === 'email' || ($only === null && !empty($_POST['em_enabled']));
  $e['smtp_host'] = trim((string)($_POST['em_host'] ?? ''));
  $e['smtp_port'] = (int)($_POST['em_port'] ?? 465);
  $e['smtp_secure'] = in_array($_POST['em_secure'] ?? '', ['ssl', 'starttls', 'none'], true) ? $_POST['em_secure'] : 'ssl';
  $e['smtp_user'] = trim((string)($_POST['em_user'] ?? ''));
  if (($_POST['em_pass'] ?? '') !== '') $e['smtp_pass'] = (string)$_POST['em_pass'];
  $e['from'] = trim((string)($_POST['em_from'] ?? ''));
  $e['to'] = trim((string)($_POST['em_to'] ?? ''));
  if ($e['enabled']) {
    if ($e['smtp_host'] === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $e['smtp_host'])) $errors[] = 'SMTP 服务器地址无效';
    if ($e['smtp_port'] < 1 || $e['smtp_port'] > 65535) $errors[] = 'SMTP 端口无效';
    $from = $e['from'] ?: $e['smtp_user'];
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $errors[] = '发件人地址无效（留空则使用 SMTP 用户名，此时用户名必须是邮箱）';
    if (!parse_recipients($e['to'])) $errors[] = '至少填写一个有效的收件人邮箱';
  }
  $n['email'] = $e;
  return $n;
}

/* ============================ 消息 ============================ */

function fmt_duration(int $sec): string {
  if ($sec < 60) return $sec . ' 秒';
  if ($sec < 3600) return floor($sec / 60) . ' 分钟';
  if ($sec < 86400) return floor($sec / 3600) . ' 小时 ' . floor($sec % 3600 / 60) . ' 分钟';
  return floor($sec / 86400) . ' 天 ' . floor($sec % 86400 / 3600) . ' 小时';
}

/** @return array{title:string,lines:string[],event:string} */
function build_message(string $event, ?array $t, ?array $s, ?array $a): array {
  $site = (string)site('title');
  if ($event === 'test') {
    return ['event' => 'test', 'title' => "✅ [{$site}] 测试通知", 'lines' => [
      '这是一条测试消息，收到说明通知配置正确。',
      '时间：' . date('Y-m-d H:i:s'),
    ]];
  }
  $addr = $t['host'] . ($t['port'] != 25565 ? ':' . $t['port'] : '');
  $now = time();
  $since = (int)($a['down_since'] ?? $now);
  $lines = ['服务器：' . $addr];
  if ($event === 'up') {
    $title = "🟢 [恢复] {$t['name']}";
    $lines[] = '恢复时间：' . date('Y-m-d H:i:s', $now);
    $lines[] = '离线时长：约 ' . fmt_duration(max(60, $now - $since));
    if (isset($s['p50'])) $lines[] = sprintf('当前延迟：%.1f ms', $s['p50']);
  } else {
    $title = ($event === 'still_down' ? '🔴 [仍离线] ' : '🔴 [离线] ') . $t['name'];
    $lines[] = '开始时间：' . date('Y-m-d H:i:s', $since);
    $lines[] = '已持续：约 ' . fmt_duration(max(60, $now - $since)) . '（连续 ' . (int)$a['streak'] . ' 轮探测全部失败）';
    if (!empty($s['error'])) $lines[] = '错误：' . u_sub((string)$s['error'], 200);
  }
  $url = trim((string)notify_cfg()['site_url']);
  if ($url !== '') $lines[] = '查看：' . rtrim($url, '/') . '/?target=' . rawurlencode($t['id']) . '&range=6h';
  return ['event' => $event, 'title' => "{$title}（{$site}）", 'lines' => $lines, 'target' => $t ? ['id' => $t['id'], 'name' => $t['name'], 'host' => $t['host'], 'port' => $t['port']] : null];
}

/** 发送到所有已启用的渠道并记录 */
function notify_event(string $event, ?array $t, ?array $s, ?array $a): void {
  $cfg = notify_cfg();
  $msg = build_message($event, $t, $s, $a);
  if (!empty($cfg['webhook']['enabled'])) notify_record($msg, 'webhook', send_webhook($cfg['webhook'], $msg, $s));
  if (!empty($cfg['email']['enabled']))   notify_record($msg, 'email', send_email($cfg['email'], $msg));
}

function notify_record(array $msg, string $channel, ?string $err): void {
  $line = json_encode([
    'ts' => time(), 'event' => $msg['event'], 'target' => $msg['target']['id'] ?? null,
    'title' => $msg['title'], 'channel' => $channel, 'ok' => $err === null, 'error' => $err,
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $p = notify_log_path();
  if (@filesize($p) > 512 * 1024) @rename($p, $p . '.1');
  @file_put_contents($p, $line . "\n", FILE_APPEND | LOCK_EX);
  if (function_exists('app_log')) app_log("notify $channel {$msg['event']} " . ($msg['target']['id'] ?? '-') . ($err === null ? ' ok' : " FAILED: $err"));
}

/* ============================ Webhook ============================ */

/** @return string|null 失败原因；null 表示成功 */
function send_webhook(array $c, array $msg, ?array $status = null): ?string {
  $url = trim((string)$c['url']);
  $type = (string)$c['type'];
  $text = $msg['title'] . "\n" . implode("\n", $msg['lines']);

  switch ($type) {
    case 'wecom':
      $body = ['msgtype' => 'markdown', 'markdown' => ['content' => '**' . $msg['title'] . "**\n" . implode("\n", array_map(function ($l) { return '> ' . $l; }, $msg['lines']))]];
      break;
    case 'dingtalk':
      $body = ['msgtype' => 'markdown', 'markdown' => ['title' => $msg['title'], 'text' => '### ' . $msg['title'] . "\n\n" . implode("\n\n", $msg['lines'])]];
      if (trim((string)$c['secret']) !== '') {
        $ts = (string)round(microtime(true) * 1000);
        $sign = base64_encode(hash_hmac('sha256', $ts . "\n" . $c['secret'], $c['secret'], true));
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'timestamp=' . $ts . '&sign=' . rawurlencode($sign);
      }
      break;
    case 'feishu':
      $body = ['msg_type' => 'text', 'content' => ['text' => $text]];
      if (trim((string)$c['secret']) !== '') {
        $ts = (string)time();
        $body['timestamp'] = $ts;
        $body['sign'] = base64_encode(hash_hmac('sha256', '', $ts . "\n" . $c['secret'], true));
      }
      break;
    case 'discord':
      $body = ['content' => u_sub('**' . $msg['title'] . "**\n" . implode("\n", $msg['lines']), 1900)];
      break;
    case 'telegram':
      // url 填 Bot Token 或完整的 https://api.telegram.org/bot<TOKEN>/sendMessage
      if (strpos($url, '://') === false) $url = 'https://api.telegram.org/bot' . $url . '/sendMessage';
      $body = ['chat_id' => (string)$c['chat_id'], 'text' => $text, 'disable_web_page_preview' => true];
      break;
    default:
      $body = [
        'event' => $msg['event'], 'title' => $msg['title'], 'text' => $text, 'lines' => $msg['lines'],
        'target' => $msg['target'] ?? null, 'time' => date('c'), 'ts' => time(),
        'status' => $status ? array_intersect_key($status, array_flip(['online', 'p50', 'loss', 'error', 'ts'])) : null,
      ];
  }

  [$code, $resp, $err] = http_post_json($url, $body);
  if ($err !== null) return $err;
  if ($code < 200 || $code >= 300) return "HTTP $code " . u_sub(trim((string)$resp), 200);
  // 这些平台 HTTP 200 也可能是业务失败
  $j = json_decode((string)$resp, true);
  if (is_array($j)) {
    if (in_array($type, ['wecom', 'dingtalk'], true) && ($j['errcode'] ?? 0) != 0) return "errcode={$j['errcode']} " . ($j['errmsg'] ?? '');
    if ($type === 'feishu' && (($j['code'] ?? ($j['StatusCode'] ?? 0)) != 0)) return 'code=' . ($j['code'] ?? $j['StatusCode']) . ' ' . ($j['msg'] ?? ($j['StatusMessage'] ?? ''));
    if ($type === 'telegram' && empty($j['ok'])) return $j['description'] ?? 'Telegram 返回失败';
  }
  return null;
}

/** @return array{0:int,1:string,2:?string} [HTTP 状态码, 响应体, 错误] */
function http_post_json(string $url, array $data, int $timeout = 8): array {
  if (!preg_match('#^https?://#i', $url)) return [0, '', 'URL 必须以 http:// 或 https:// 开头'];
  $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $headers = ['Content-Type: application/json; charset=utf-8', 'User-Agent: mc-smokeping/' . MC3_VERSION];

  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $headers,
      CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $resp === false ? curl_error($ch) : null;
    curl_close($ch);
    return [$code, (string)$resp, $err];
  }
  if (!ini_get('allow_url_fopen')) return [0, '', '需要 php-curl 扩展或开启 allow_url_fopen'];
  $ctx = stream_context_create([
    'http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $json,
               'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0],
  ]);
  $resp = @file_get_contents($url, false, $ctx);
  $hdr = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
  $code = 0;
  if (is_array($hdr) && isset($hdr[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr[0], $m)) $code = (int)$m[1];
  if ($resp === false && !$code) { $e = error_get_last(); return [0, '', $e['message'] ?? '请求失败']; }
  return [$code, (string)$resp, null];
}

/* ============================ 邮件（SMTP） ============================ */

function parse_recipients(string $to): array {
  $out = [];
  foreach (preg_split('/[\s,;，；]+/u', $to) as $r) if ($r !== '' && filter_var($r, FILTER_VALIDATE_EMAIL)) $out[] = $r;
  return array_values(array_unique($out));
}

/** @return string|null 失败原因；null 表示成功 */
function send_email(array $c, array $msg): ?string {
  $to = parse_recipients((string)$c['to']);
  if (!$to) return '没有有效的收件人';
  return smtp_send($c, $to, $msg['title'], implode("\n", $msg['lines']) . "\n\n— " . site('title') . "\n");
}

function mime_header(string $s): string {
  $s = str_replace(["\r", "\n"], ' ', $s);
  return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

/**
 * 极简 SMTP 客户端：支持 SSL(465) / STARTTLS(587) / 明文(25)，AUTH LOGIN
 * @return string|null 失败原因；null 表示成功
 */
function smtp_send(array $c, array $to, string $subject, string $text): ?string {
  $host = trim((string)$c['smtp_host']);
  $port = (int)$c['smtp_port'];
  $sec = (string)$c['smtp_secure'];
  $user = (string)$c['smtp_user'];
  $from = trim((string)$c['from']) ?: $user;
  if ($host === '' || $port < 1) return '未填写 SMTP 服务器';
  if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return '发件人地址无效';

  $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
  $errno = 0; $errstr = '';
  $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
  if (!$fp) return "连接 {$host}:{$port} 失败：" . ($errstr ?: '超时') . ($sec === 'ssl' ? '（端口 465 用 SSL，587 用 STARTTLS）' : '');
  stream_set_timeout($fp, 10);

  $read = function () use ($fp): string {
    $data = '';
    while (($line = fgets($fp, 2048)) !== false) {
      $data .= $line;
      if (strlen($line) < 4 || $line[3] === ' ') break;   // 多行响应以 "250-" 继续，"250 " 结束
    }
    if ($data === '') throw new RuntimeException('SMTP 服务器无响应（超时）');
    return $data;
  };
  $cmd = function (?string $line, array $expect, ?string $label = null) use ($fp, $read): string {
    if ($line !== null) fwrite($fp, $line . "\r\n");
    $r = $read();
    if (!in_array((int)substr($r, 0, 3), $expect, true)) {
      throw new RuntimeException(($label ?? ($line ?? '连接')) . ' → ' . trim(preg_replace('/\s+/', ' ', $r)));
    }
    return $r;
  };

  try {
    $cmd(null, [220]);
    $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string)gethostname()) ?: 'localhost');
    $cmd($ehlo, [250]);
    if ($sec === 'starttls') {
      $cmd('STARTTLS', [220]);
      $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
      if (!@stream_socket_enable_crypto($fp, true, $method)) throw new RuntimeException('STARTTLS 握手失败');
      $cmd($ehlo, [250]);
    }
    if ($user !== '') {
      $cmd('AUTH LOGIN', [334]);
      $cmd(base64_encode($user), [334], '用户名');
      $cmd(base64_encode((string)$c['smtp_pass']), [235], '认证失败（QQ/163 等邮箱要用「授权码」而不是登录密码）');
    }
    $cmd("MAIL FROM:<$from>", [250]);
    foreach ($to as $r) $cmd("RCPT TO:<$r>", [250, 251]);
    $cmd('DATA', [354]);
    $domain = substr(strrchr($from, '@'), 1);
    $headers = [
      'Date: ' . date('r'),
      'From: ' . mime_header((string)site('title')) . " <$from>",
      'To: ' . implode(', ', $to),
      'Subject: ' . mime_header($subject),
      'Message-ID: <' . bin2hex(random_bytes(8)) . '.' . time() . "@$domain>",
      'MIME-Version: 1.0',
      'Content-Type: text/plain; charset=UTF-8',
      'Content-Transfer-Encoding: base64',
      'X-Mailer: mc-smokeping/' . MC3_VERSION,
    ];
    // base64 正文每行最长 76 字符、不会以 "." 开头，无需 dot-stuffing
    fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n") . ".\r\n");
    $cmd(null, [250], '发送正文');
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return null;
  } catch (Throwable $e) {
    @fclose($fp);
    return $e->getMessage();
  }
}
