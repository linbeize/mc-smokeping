<?php
// admin/notify.php — 离线通知设置：规则 / Webhook / 邮件 / 通知记录
require __DIR__ . '/_inc.php';
require dirname(__DIR__) . '/lib/notify.php';
require_admin();

$errors = [];
$s = settings();
$n = $s['notify'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  require_post_csrf();
  $n = notify_from_post($s['notify'], $errors);
  if (!$errors) {
    $s['notify'] = $n;
    if (save_settings($s)) {
      $warn = $n['enabled'] && !$n['webhook']['enabled'] && !$n['email']['enabled'];
      flash($warn ? '已保存，但还没有启用任何通知渠道' : '通知设置已保存', $warn ? 'warn' : 'ok');
      header('Location: notify.php');
      exit;
    }
    $errors[] = '保存失败：' . settings_path() . ' 不可写';
  }
}

$w = $n['webhook'];
$e = $n['email'];
$alerts = read_json(alerts_path(), []);
$log = array_reverse(array_filter(array_map(function ($l) { return json_decode($l, true); }, tail_lines(notify_log_path(), 50))));
$optOut = array_filter(targets(true), function ($t) { return !$t['notify']; });

admin_header('通知设置', 'notify');
?>
<?php if ($errors): ?><div class="alert err"><?= implode('<br>', array_map('h', $errors)) ?></div><?php endif; ?>

<form method="post" id="nform">
<?= csrf_field() ?>

<div class="card">
  <h2>通知规则</h2>
  <div class="form-grid">
    <div class="field full"><label class="chk"><input type="checkbox" name="enabled" value="1" <?= $n['enabled'] ? 'checked' : '' ?>> <b>启用离线通知</b></label></div>
    <div class="field">
      <label>连续失败多少分钟判定离线</label>
      <input type="number" name="threshold" min="1" max="60" value="<?= (int)$n['threshold'] ?>">
      <div class="hint">每分钟采集一轮，一轮内全部探测失败才计 1 次。建议 2~5，避免网络抖动误报</div>
    </div>
    <div class="field">
      <label>持续离线时每隔多少分钟再提醒</label>
      <input type="number" name="repeat_minutes" min="0" max="10080" value="<?= (int)$n['repeat_minutes'] ?>">
      <div class="hint">0 = 只提醒一次</div>
    </div>
    <div class="field">
      <label>站点地址（用于通知里的链接）</label>
      <input name="site_url" value="<?= h($n['site_url']) ?>" placeholder="https://mc.example.com/">
    </div>
    <div class="field full"><label class="chk"><input type="checkbox" name="on_recover" value="1" <?= $n['on_recover'] ? 'checked' : '' ?>> 恢复在线时也发送通知</label></div>
  </div>
  <?php if ($optOut): ?>
    <div class="muted small" style="margin-top:8px">以下目标关闭了离线通知（在目标编辑页开启）：<?= h(implode('、', array_column($optOut, 'name'))) ?></div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="row" style="margin-bottom:12px"><h2 style="margin:0">Webhook</h2><span style="flex:1"></span>
    <label class="chk"><input type="checkbox" name="wh_enabled" value="1" <?= $w['enabled'] ? 'checked' : '' ?>> 启用</label></div>
  <div class="form-grid">
    <div class="field">
      <label>类型</label>
      <select name="wh_type" id="whType">
        <?php foreach (NOTIFY_WEBHOOK_TYPES as $k => $label): ?><option value="<?= $k ?>" <?= $k === $w['type'] ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="grid-column:span 2">
      <label id="whUrlLabel">Webhook 地址</label>
      <input name="wh_url" id="whUrl" value="<?= h($w['url']) ?>" autocomplete="off">
      <div class="hint" id="whHint"></div>
    </div>
    <div class="field" id="whSecretBox">
      <label>加签密钥（可选）</label>
      <input name="wh_secret" type="password" autocomplete="new-password" placeholder="<?= $w['secret'] !== '' ? '已设置，留空不修改' : '机器人安全设置里的「加签」' ?>">
      <?php if ($w['secret'] !== ''): ?><label class="chk small" style="margin-top:4px"><input type="checkbox" name="wh_secret_clear" value="1"> 清除已保存的密钥</label><?php endif; ?>
    </div>
    <div class="field" id="whChatBox">
      <label>Chat ID</label>
      <input name="wh_chat_id" value="<?= h($w['chat_id']) ?>" placeholder="例如 123456789 或 -100xxxx">
    </div>
  </div>
  <div class="row" style="margin-top:12px">
    <button class="btn" type="button" data-test="webhook">📨 发送测试消息</button>
    <span class="small" id="testWebhook"></span>
  </div>
</div>

<div class="card">
  <div class="row" style="margin-bottom:12px"><h2 style="margin:0">邮件（SMTP）</h2><span style="flex:1"></span>
    <label class="chk"><input type="checkbox" name="em_enabled" value="1" <?= $e['enabled'] ? 'checked' : '' ?>> 启用</label></div>
  <div class="form-grid">
    <div class="field"><label>SMTP 服务器</label><input name="em_host" value="<?= h($e['smtp_host']) ?>" placeholder="smtp.qq.com"></div>
    <div class="field"><label>端口</label><input name="em_port" type="number" min="1" max="65535" value="<?= (int)$e['smtp_port'] ?>"></div>
    <div class="field">
      <label>加密方式</label>
      <select name="em_secure">
        <?php foreach (['ssl' => 'SSL/TLS（一般是 465）', 'starttls' => 'STARTTLS（一般是 587）', 'none' => '不加密（25，不推荐）'] as $k => $label): ?>
          <option value="<?= $k ?>" <?= $k === $e['smtp_secure'] ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field"><label>用户名</label><input name="em_user" value="<?= h($e['smtp_user']) ?>" autocomplete="off" placeholder="通常是完整邮箱地址"></div>
    <div class="field">
      <label>密码 / 授权码</label>
      <input name="em_pass" type="password" autocomplete="new-password" placeholder="<?= $e['smtp_pass'] !== '' ? '已设置，留空不修改' : 'QQ/163 邮箱请填授权码' ?>">
    </div>
    <div class="field"><label>发件人地址</label><input name="em_from" value="<?= h($e['from']) ?>" placeholder="留空 = 使用用户名"></div>
    <div class="field full"><label>收件人</label><input name="em_to" value="<?= h($e['to']) ?>" placeholder="a@example.com, b@example.com"><div class="hint">多个收件人用逗号分隔</div></div>
  </div>
  <div class="muted small" style="margin-top:8px">
    常用配置：QQ 邮箱 <code>smtp.qq.com:465 SSL</code>（在邮箱设置中开启 SMTP 并生成授权码）· 163 邮箱 <code>smtp.163.com:465 SSL</code> · Gmail <code>smtp.gmail.com:587 STARTTLS</code>（需要应用专用密码）
  </div>
  <div class="row" style="margin-top:12px">
    <button class="btn" type="button" data-test="email">📧 发送测试邮件</button>
    <span class="small" id="testEmail"></span>
  </div>
</div>

<div class="row" style="margin-bottom:16px"><button class="btn primary" type="submit">保存通知设置</button><span class="muted small">测试按钮使用当前表单里的值，不需要先保存</span></div>
</form>

<div class="card">
  <h2>当前状态</h2>
  <div class="tbl-wrap"><table class="tbl">
    <tr><th>目标</th><th>状态</th><th>连续失败</th><th>离线开始</th><th>上次通知</th></tr>
    <?php foreach (targets(true) as $t): $a = $alerts[$t['id']] ?? null; ?>
      <tr>
        <td><?= h($t['name']) ?><?= $t['notify'] ? '' : ' <span class="tag">不通知</span>' ?></td>
        <td><?= !$a ? '<span class="tag">等待采集</span>' : ($a['state'] === 'down' ? '<span class="tag bad">离线</span>' : ($a['streak'] > 0 ? '<span class="tag warn">失败中</span>' : '<span class="tag ok">正常</span>')) ?></td>
        <td><?= (int)($a['streak'] ?? 0) ?> / <?= (int)$n['threshold'] ?></td>
        <td class="small"><?= !empty($a['down_since']) ? date('m-d H:i', $a['down_since']) . '（' . human_ago($a['down_since']) . '）' : '—' ?></td>
        <td class="small"><?= !empty($a['last_alert']) ? human_ago($a['last_alert']) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>

<div class="card">
  <h2>通知记录（最近 50 条）</h2>
  <?php if (!$log): ?>
    <div class="muted">还没有发送过通知。</div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl">
    <tr><th>时间</th><th>渠道</th><th>内容</th><th>结果</th></tr>
    <?php foreach ($log as $l): ?>
      <tr>
        <td class="small" style="white-space:nowrap"><?= date('m-d H:i:s', (int)$l['ts']) ?></td>
        <td><?= $l['channel'] === 'email' ? '邮件' : 'Webhook' ?></td>
        <td class="small"><?= h($l['title']) ?></td>
        <td class="small"><?= $l['ok'] ? '<span class="tag ok">成功</span>' : '<span class="tag bad">失败</span> ' . h($l['error']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>

<script>
(() => {
  const f = document.getElementById('nform');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const hints = {
    generic: ['Webhook 地址', '收到 POST JSON：{event, title, text, lines, target, status, time}。event 为 down / still_down / up / test'],
    wecom: ['Webhook 地址', '群设置 → 群机器人 → 添加，复制 https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=…'],
    dingtalk: ['Webhook 地址', '群设置 → 机器人 → 自定义，复制 https://oapi.dingtalk.com/robot/send?access_token=…；安全设置选「加签」就把密钥填到右侧，选「关键词」请加关键词「离线」「恢复」「测试」'],
    feishu: ['Webhook 地址', '群设置 → 群机器人 → 自定义机器人，复制 https://open.feishu.cn/open-apis/bot/v2/hook/…；开启签名校验时把密钥填到右侧'],
    discord: ['Webhook 地址', '频道设置 → 整合 → Webhook，复制 https://discord.com/api/webhooks/…'],
    telegram: ['Bot Token', '找 @BotFather 创建机器人得到 Token；Chat ID 可以先给机器人发条消息，再访问 api.telegram.org/bot<Token>/getUpdates 查看'],
  };
  const sync = () => {
    const t = f.wh_type.value;
    document.getElementById('whUrlLabel').textContent = hints[t][0];
    document.getElementById('whHint').textContent = hints[t][1];
    document.getElementById('whSecretBox').style.display = (t === 'dingtalk' || t === 'feishu') ? '' : 'none';
    document.getElementById('whChatBox').style.display = t === 'telegram' ? '' : 'none';
  };
  f.wh_type.addEventListener('change', sync); sync();

  document.querySelectorAll('[data-test]').forEach(btn => btn.addEventListener('click', async () => {
    const ch = btn.dataset.test, out = document.getElementById(ch === 'email' ? 'testEmail' : 'testWebhook');
    const data = Object.fromEntries(new FormData(f).entries());
    delete data.csrf;
    btn.disabled = true; out.innerHTML = '<span class="muted">发送中…</span>';
    const j = await postJSON('api.php?action=test_notify&channel=' + ch, data);
    btn.disabled = false;
    out.innerHTML = j.ok ? '<span style="color:var(--ok)">✔ 已发送，请检查是否收到</span>' : '<span style="color:var(--bad)">✘ ' + esc(j.error) + '</span>';
  }));
})();
</script>
<?php admin_footer();
