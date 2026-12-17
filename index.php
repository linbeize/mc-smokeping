<?php
// index.php — 前台：所有目标状态总览 + 交互式延迟图
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/auth.php';
require_view();

$PAGE = $MC3_PAGE ?? 'status';   // status = 服务器列表 ping 页；play = 游戏内延迟页（play.php）
$all = visible_targets();
$list = array_values(array_filter($all, function ($t) use ($PAGE) { return ($t['mode'] === 'play') === ($PAGE === 'play'); }));
$otherCount = count($all) - count($list);
$ids = array_column($list, 'id');
$target = (string)($_GET['target'] ?? '');
if (!in_array($target, $ids, true)) $target = $ids[0] ?? '';

[$startTs, $endTs, $range, $custom] = resolve_time_window($_GET);
if ($startTs === null) { [$startTs, $endTs, $range, $custom] = resolve_time_window([]); }

$status = [];
foreach ($list as $t) {
  $s = read_status($t['id']) ?? [];
  $status[] = [
    'id' => $t['id'], 'name' => $t['name'], 'host' => $t['host'], 'port' => $t['port'], 'enabled' => $t['enabled'], 'mode' => $t['mode'],
    'stale' => !isset($s['ts']) || time() - $s['ts'] > 180,
  ] + array_intersect_key($s, array_flip(['connected', 'ts', 'online', 'p50', 'p0', 'p100', 'loss', 'version', 'players_online', 'players_max', 'motd']));
}

$boot = [
  'tz' => date_default_timezone_get(),
  'target' => $target,
  'range' => $range,
  'start' => $custom ? $startTs : null,
  'end' => $custom ? $endTs : null,
  'ranges' => array_map(function ($v) { return $v[0]; }, range_map()),
  'status' => $status,
  'now' => time(),
  'page' => $PAGE,
];
$title = (string)site('title') . ($PAGE === 'play' ? ' · 游戏内延迟' : '');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= MC3_VERSION ?>">
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <h1><?= h($title) ?></h1>
    <span class="sp"></span>
    <span class="muted small" id="updated"></span>
    <?php if (count($all) >= 2): ?><a class="btn sm" href="compare.php<?= $target !== '' ? '?a=' . h(urlencode($target)) : '' ?>">延迟对比</a><?php endif; ?>
    <?php if ($otherCount > 0): ?><a class="btn sm" href="<?= $PAGE === 'play' ? 'index.php' : 'play.php' ?>"><?= $PAGE === 'play' ? '← 服务器列表延迟' : '游戏内延迟 →' ?></a><?php endif; ?>
    <a class="btn sm" href="admin/">管理后台</a>
  </div>

  <?php if (trim((string)site('notice')) !== ''): ?>
    <div class="notice"><?= h(site('notice')) ?></div>
  <?php endif; ?>

  <?php if (!$list): ?>
    <div class="card">还没有<?= $PAGE === 'play' ? '游戏内延迟' : '' ?>监控目标。请到 <a href="admin/">管理后台</a> 添加<?= $PAGE === 'play' ? '（测量方式选「游戏内 ping」）' : '' ?>。</div>
  <?php else: ?>

  <div class="grid" id="cards"></div>

  <div class="card" id="liveCard" style="display:none">
    <div class="row" style="margin-bottom:8px">
      <h2 style="margin:0">实时延迟 <small class="muted" style="font-weight:400">游戏内 ping · 每 50ms 一次 · 最近 12 秒</small></h2>
      <span class="sp" style="flex:1"></span>
      <span class="muted small" id="liveState"></span>
    </div>
    <canvas id="liveCv" style="width:100%;height:110px;display:block"></canvas>
    <div class="stats" id="liveStats"></div>
  </div>

  <div class="card">
    <div class="row" style="margin-bottom:12px">
      <h2 style="margin:0" id="chartTitle"></h2>
      <span class="sp" style="flex:1"></span>
      <div class="seg" id="ranges"></div>
    </div>

    <div id="chart"></div>
    <noscript>
      <img src="graph.php?target=<?= h(urlencode($target)) ?>&range=<?= h($range) ?>" style="max-width:100%" alt="">
    </noscript>

    <div class="legend">
      <span><i style="background:var(--smoke1)"></i>最小~最大</span>
      <span><i style="background:var(--smoke2)"></i>P25~P75</span>
      <span><i style="background:#16a34a"></i>中位数（无丢包）</span>
      <span><i style="background:#2563eb"></i>≤20%</span>
      <span><i style="background:#7c3aed"></i>≤50%</span>
      <span><i style="background:#dc2626"></i>&gt;50% / 丢包背景</span>
      <span>· 在图上<b>拖选</b>可放大</span>
    </div>
    <div class="muted small" id="srcNote" style="margin-top:6px"></div>
    <div class="stats" id="stats"></div>
  </div>

  <div class="card">
    <form class="row" id="customForm" method="get" style="align-items:flex-end">
      <input type="hidden" name="target" value="<?= h($target) ?>">
      <div class="col"><span class="muted">开始时间</span><input type="datetime-local" name="start" id="inStart"></div>
      <div class="col"><span class="muted">结束时间</span><input type="datetime-local" name="end" id="inEnd"></div>
      <button class="btn primary" type="submit">查看该时间段</button>
      <button class="btn" type="button" id="btnReset" style="display:none">退出自定义</button>
      <span class="sp" style="flex:1"></span>
      <a class="btn" id="btnPng" target="_blank" rel="noopener">下载 PNG</a>
    </form>
    <div class="muted small" style="margin-top:8px">时间按 <?= h($boot['tz']) ?> 显示。普通目标每分钟采样一次；游戏内 ping 目标最近 1 天是逐个 ping 的精细数据（≤10 分钟 50ms 粒度，其余 1 秒粒度），更早的数据每分钟一条。RRD 自动降采样：1 天内 1 分钟粒度，7 天内 5 分钟，35 天内 15 分钟，更久 1 小时。</div>
  </div>
  <?php endif; ?>
</div>

<script src="assets/chart.js?v=<?= MC3_VERSION ?>"></script>
<script>
(() => {
  const B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  if (!B.target) return;
  const U = SmokeUtil, $ = id => document.getElementById(id);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const state = { target: B.target, range: B.range, start: B.start, end: B.end };
  let statusList = B.status, reqSeq = 0;

  const chart = new SmokeChart($('chart'), { tz: B.tz, onZoom: (a, b) => go({ start: a, end: b }) });

  // ---------- 状态卡片 ----------
  function renderCards() {
    $('cards').innerHTML = statusList.map(s => {
      let cls = 'bad', txt = '离线';
      if (!s.enabled) { cls = ''; txt = '已停用'; }
      else if (s.stale) { cls = 'warn'; txt = s.ts ? '数据过期' : '等待数据'; }
      else if (s.online) { cls = s.loss > 0 ? 'warn' : 'ok'; txt = s.loss > 0 ? '丢包 ' + U.fmtPct(s.loss) : '在线'; }
      const players = s.players_online != null ? `${s.players_online}${s.players_max ? ' / ' + s.players_max : ''} 人` : '';
      return `<a class="tcard ${s.id === state.target ? 'sel' : ''}" href="?target=${encodeURIComponent(s.id)}" data-id="${esc(s.id)}" title="${esc(s.motd || '')}">
        <div class="nm"><span class="dot ${cls}"></span>${esc(s.name)}</div>
        <div class="host">${esc(s.host)}${s.port != 25565 ? ':' + s.port : ''}</div>
        <div class="big">${s.online && !s.stale ? U.fmtMs(s.p50) : '—'} <small>${txt}</small></div>
        <div class="meta">${s.mode === 'play' ? '<span>游戏内 ping</span>' : ''}${players ? `<span>${esc(players)}</span>` : ''}${s.version ? `<span>${esc(s.version)}</span>` : ''}</div>
      </a>`;
    }).join('');
    const cur = statusList.find(s => s.id === state.target);
    $('chartTitle').textContent = cur ? cur.name : state.target;
  }
  $('cards').addEventListener('click', e => {
    const a = e.target.closest('a.tcard');
    if (!a || e.ctrlKey || e.metaKey) return;
    e.preventDefault();
    go({ target: a.dataset.id });
  });

  async function refreshStatus() {
    try {
      const r = await fetch('api.php?action=status&page=' + B.page, { cache: 'no-store' });
      const j = await r.json();
      if (j.ok) { statusList = j.targets; renderCards(); }
    } catch (e) {}
  }

  // ---------- 时间范围按钮 ----------
  const FINE_ONLY = { '5m': 1, '30m': 1 };
  $('ranges').innerHTML = Object.entries(B.ranges).map(([k, v]) => `<button type="button" class="btn sm" data-r="${k}" ${FINE_ONLY[k] ? 'data-fine="1"' : ''}>${k}</button>`).join('');
  const curMode = () => (statusList.find(x => x.id === state.target) || {}).mode || 'status';
  $('ranges').addEventListener('click', e => {
    const b = e.target.closest('button[data-r]');
    if (b) go({ range: b.dataset.r, start: null, end: null });
  });

  function syncUi() {
    const custom = state.start != null;
    const play = curMode() === 'play';
    document.querySelectorAll('#ranges button').forEach(b => { b.classList.toggle('active', !custom && b.dataset.r === state.range); b.style.display = (b.dataset.fine && !play) ? 'none' : ''; });
    $('liveCard').style.display = play ? '' : 'none';
    $('btnReset').style.display = custom ? '' : 'none';
    document.querySelector('#customForm [name=target]').value = state.target;
    const now = Math.floor(Date.now() / 1000);
    const span = { '5m': 300, '30m': 1800, '1h': 3600, '6h': 21600, '12h': 43200, '1d': 86400, '7d': 604800, '1m': 2592000, '1y': 31536000 }[state.range] || 3600;
    $('inStart').value = U.fmtTs(custom ? state.start : now - span, B.tz, 'input');
    $('inEnd').value = U.fmtTs(custom ? state.end : now, B.tz, 'input');
    $('btnPng').href = 'graph.php?' + qs({ w: 1200, h: 360, download: 1 });
  }

  function qs(extra) {
    const p = new URLSearchParams({ target: state.target });
    if (state.start != null) { p.set('start', state.start); p.set('end', state.end); }
    else p.set('range', state.range);
    for (const k in extra || {}) p.set(k, extra[k]);
    return p.toString();
  }

  async function loadChart() {
    const seq = ++reqSeq;
    const rows = Math.max(200, Math.min(1500, Math.round($('chart').clientWidth)));
    const now = Math.floor(Date.now() / 1000);
    const spanS = state.start != null ? state.end - state.start : ({ '5m': 300, '30m': 1800, '1h': 3600, '6h': 21600, '12h': 43200, '1d': 86400 }[state.range] || 1e9);
    const startS = state.start != null ? state.start : now - spanS;
    const fine = curMode() === 'play' && spanS <= 86400 + 60 && startS >= now - 86400 - 300;   // 24 小时内：逐 ping 的精细数据
    try {
      const r = await fetch('api.php?action=' + (fine ? 'fine' : 'series') + '&' + qs({ rows }), { cache: 'no-store' });
      const j = await r.json();
      if (seq !== reqSeq) return;               // 期间切换了视图，丢弃过期响应
      $('srcNote').textContent = curMode() !== 'play' ? '' : !j.ok ? '' : fine
        ? '数据：游戏内 ping（F3+3 同款，20 次/秒）· ' + (j.source === 'raw' ? '原始样本，每格约 ' + (j.step * 1000).toFixed(0) + 'ms' : '每秒摘要，每格 ' + j.step + ' 秒')
        : '数据：游戏内 ping · 每分钟一条（超过 1 天的精细数据已汇总）';
      if (!j.ok) { chart.data = null; chart.draw(); chart.message(j.error || '加载失败'); $('stats').innerHTML = ''; return; }
      chart.setData(j);
      renderStats();
    } catch (e) {
      if (seq === reqSeq) chart.message('加载失败：' + e.message);
    }
  }

  function renderStats() {
    const s = chart.stats(); if (!s) return;
    const items = [
      ['当前', U.fmtMs(s.last)], ['平均', U.fmtMs(s.avg)], ['最低', U.fmtMs(s.min)], ['最高', U.fmtMs(s.max)],
      ['抖动 (sd)', U.fmtMs(s.sd)], ['平均丢包', U.fmtPct(s.lossAvg)], ['最大丢包', U.fmtPct(s.lossMax)], ['可用率', U.fmtPct(s.uptime)],
    ];
    $('stats').innerHTML = items.map(([k, v]) => `<div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>`).join('');
  }

  function go(patch, push = true) {
    Object.assign(state, patch);
    if (push) history.pushState({ ...state }, '', '?' + qs());
    renderCards(); syncUi(); loadChart();
  }
  window.addEventListener('popstate', e => { if (e.state) go(e.state, false); });
  history.replaceState({ ...state }, '', '?' + qs());

  // 自定义区间：datetime-local 按站点时区换算为 epoch（旧版用 toISOString() 得到 UTC，与服务器时区差 8 小时）
  function inputToTs(v) {
    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(v); if (!m) return null;
    const guess = Date.UTC(+m[1], m[2] - 1, +m[3], +m[4], +m[5]) / 1000;
    return guess - U.tzOffset(guess - U.tzOffset(guess, B.tz), B.tz);
  }
  $('customForm').addEventListener('submit', e => {
    e.preventDefault();
    const a = inputToTs($('inStart').value), b = inputToTs($('inEnd').value);
    if (a == null || b == null || a >= b) { alert('请填写有效的开始/结束时间，且开始早于结束'); return; }
    go({ start: a, end: b });
  });
  $('btnReset').addEventListener('click', () => go({ start: null, end: null }));

  // ---------- 实时面板（F3+3 风格：240 个柱子，每秒刷新） ----------
  const LIVE_COL = v => v <= 150 ? '#16a34a' : v <= 300 ? '#ca8a04' : '#dc2626';   // 原版：绿 / 黄 / 红
  function drawLive(d) {
    const cv = $('liveCv'), dpr = window.devicePixelRatio || 1, W = cv.clientWidth, H = cv.clientHeight;
    if (cv.width !== Math.round(W * dpr)) { cv.width = Math.round(W * dpr); cv.height = Math.round(H * dpr); }
    const c = cv.getContext('2d'); c.setTransform(dpr, 0, 0, dpr, 0, 0); c.clearRect(0, 0, W, H);
    if (!d) return;
    const vals = d.samples.filter(v => v != null);
    const top = Math.max(60, Math.ceil(Math.min(Math.max(...vals, 0), Math.max((d.p99 || 0) * 1.3, 60)) / 20) * 20);
    const n = d.samples.length, bw = W / n, axis = getComputedStyle(document.documentElement).getPropertyValue('--axis').trim() || '#6b7280';
    c.strokeStyle = 'rgba(128,128,128,.25)'; c.fillStyle = axis; c.font = '10px system-ui,sans-serif'; c.textBaseline = 'top';
    for (const f of [0.5, 1]) { const y = H - H * f * (1 - 0.0); c.beginPath(); c.moveTo(0, Math.round(H - H * f) + .5); c.lineTo(W, Math.round(H - H * f) + .5); c.stroke(); c.fillText(Math.round(top * f) + ' ms', 3, Math.round(H - H * f) + 2); }
    for (let i = 0; i < n; i++) {
      const v = d.samples[i], x = i * bw;
      if (v == null) { c.fillStyle = 'rgba(220,38,38,.35)'; c.fillRect(x, 0, Math.max(1, bw - .2), H); continue; }
      const h = Math.max(1, Math.min(v, top) / top * H);
      c.fillStyle = LIVE_COL(v); c.fillRect(x, H - h, Math.max(1, bw - .2), h);
    }
  }
  async function refreshLive() {
    if (document.hidden || curMode() !== 'play') return;
    try {
      const r = await fetch('api.php?action=live&target=' + encodeURIComponent(state.target), { cache: 'no-store' });
      const j = await r.json();
      if (!j.ok) { drawLive(null); $('liveStats').innerHTML = ''; $('liveState').textContent = j.error || ''; return; }
      drawLive(j);
      const age = Math.max(0, j.now - j.head_ts);
      $('liveState').textContent = age > 10 ? '采集器 ' + Math.round(age) + ' 秒没有更新数据' : '';
      const items = [['最近', U.fmtMs(j.samples.filter(v => v != null).pop())], ['平均', U.fmtMs(j.avg)], ['最低', U.fmtMs(j.min)], ['最高', U.fmtMs(j.max)], ['P99', U.fmtMs(j.p99)], ['丢失', j.lost + ' / ' + j.n]];
      $('liveStats').innerHTML = items.map(([k, v]) => `<div class="stat"><div class="k">${k}</div><div class="v">${v}</div></div>`).join('');
    } catch (e) {}
  }
  setInterval(refreshLive, 1000);

  renderCards(); syncUi(); loadChart(); refreshLive();

  // 自动刷新：状态每分钟；非自定义区间时图表每分钟
  setInterval(() => { if (state.start == null && !document.hidden && curMode() === 'play' && ['5m', '30m'].includes(state.range)) loadChart(); }, 5000);
  setInterval(() => {
    if (document.hidden) return;
    refreshStatus();
    if (state.start == null && !(curMode() === 'play' && ['5m', '30m'].includes(state.range))) loadChart();
    $('updated').textContent = '更新于 ' + U.fmtTs(Date.now() / 1000, B.tz, 'time');
  }, 60000);
  $('updated').textContent = '更新于 ' + U.fmtTs(B.now, B.tz, 'time');
})();
</script>
</body>
</html>
