<?php
// compare.php — 两个节点的延迟对比：同一张图里叠加两条曲线，并给出差值图和对比统计
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/auth.php';
require_view();

$list = visible_targets();
$byId = [];
foreach ($list as $t) $byId[$t['id']] = $t;
$ids = array_keys($byId);

$a = (string)($_GET['a'] ?? '');
$b = (string)($_GET['b'] ?? '');
// 默认：优先选同一种测量方式的前两个，这样可以用同样粒度对比
if (!isset($byId[$a])) $a = $ids[0] ?? '';
if (!isset($byId[$b]) || $b === $a) {
  $b = '';
  foreach ($list as $t) if ($t['id'] !== $a && $t['mode'] === ($byId[$a]['mode'] ?? '')) { $b = $t['id']; break; }
  if ($b === '') foreach ($list as $t) if ($t['id'] !== $a) { $b = $t['id']; break; }
}

[$startTs, $endTs, $range, $custom] = resolve_time_window($_GET);
if ($startTs === null) { [$startTs, $endTs, $range, $custom] = resolve_time_window([]); }

$boot = [
  'tz' => date_default_timezone_get(),
  'a' => $a, 'b' => $b,
  'range' => $range,
  'start' => $custom ? $startTs : null,
  'end' => $custom ? $endTs : null,
  'ranges' => array_map(function ($v) { return $v[0]; }, range_map()),
  'targets' => array_map(function ($t) { return ['id' => $t['id'], 'name' => $t['name'], 'mode' => $t['mode'], 'host' => $t['host'], 'port' => $t['port']]; }, $list),
  'now' => time(),
];
$title = (string)site('title') . ' · 延迟对比';
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= MC3_VERSION ?>">
<style>
  .pick{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
  .pick .col{display:flex;flex-direction:column;gap:4px;min-width:200px;flex:1}
  .pick select{width:100%}
  .dot2{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:-1px}
  table.cmp{width:100%;border-collapse:collapse;margin-top:6px}
  table.cmp th,table.cmp td{padding:7px 10px;text-align:right;border-bottom:1px solid var(--border)}
  table.cmp th:first-child,table.cmp td:first-child{text-align:left;color:var(--muted)}
  table.cmp td.win{font-weight:700}
  .verdict{margin:12px 0 4px;padding:10px 12px;border-radius:8px;background:var(--smoke1);line-height:1.7}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <h1><?= h($title) ?></h1>
    <span class="sp"></span>
    <a class="btn sm" href="index.php">← 服务器列表延迟</a>
    <a class="btn sm" href="play.php">游戏内延迟</a>
    <a class="btn sm" href="admin/">管理后台</a>
  </div>

  <?php if (count($list) < 2): ?>
    <div class="card">对比至少需要两个监控目标。请到 <a href="admin/">管理后台</a> 添加。</div>
  <?php else: ?>

  <div class="card">
    <div class="pick">
      <div class="col"><span class="muted"><span class="dot2" style="background:#2563eb"></span>节点 A</span><select id="selA"></select></div>
      <button class="btn" type="button" id="btnSwap" title="交换 A / B">⇄</button>
      <div class="col"><span class="muted"><span class="dot2" style="background:#ea580c"></span>节点 B</span><select id="selB"></select></div>
    </div>
  </div>

  <div class="card">
    <div class="row" style="margin-bottom:12px">
      <h2 style="margin:0" id="title">延迟对比</h2>
      <span class="sp" style="flex:1"></span>
      <label class="chk muted small" style="margin-right:10px"><input type="checkbox" id="chkFit" checked> Y 轴贴近数据</label>
      <div class="seg" id="ranges"></div>
    </div>
    <div id="chart"></div>
    <div class="legend">
      <span><i style="background:#2563eb"></i><b id="nameA">A</b> 中位数 / P25~P75</span>
      <span><i style="background:#ea580c"></i><b id="nameB">B</b> 中位数 / P25~P75</span>
      <span>· 下图是逐点差值（橙色柱 = B 更慢，蓝色柱 = A 更慢）</span>
      <span>· 底部彩色小刻度 = 丢包</span>
      <span>· 在图上<b>拖选</b>可放大</span>
    </div>
    <div class="muted small" id="srcNote" style="margin-top:6px"></div>
    <div class="verdict" id="verdict" style="display:none"></div>
    <div style="overflow-x:auto"><table class="cmp" id="cmpTable"></table></div>
    <div class="row" style="margin-top:10px">
      <button class="btn" id="btnReset" style="display:none">退出放大</button>
    </div>
  </div>
  <?php endif; ?>
</div>

<script src="assets/chart.js?v=<?= MC3_VERSION ?>"></script>
<script>
(() => {
  const B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  if (!B.a || !B.b) return;
  const U = SmokeUtil, $ = id => document.getElementById(id);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const state = { a: B.a, b: B.b, range: B.range, start: B.start, end: B.end };
  const tg = id => B.targets.find(t => t.id === id) || { id, name: id, mode: 'status' };
  const opts = sel => B.targets.map(t => `<option value="${esc(t.id)}" ${t.id === sel ? 'selected' : ''}>${esc(t.name)}（${esc(t.host)}${t.port != 25565 ? ':' + t.port : ''}）${t.mode === 'play' ? ' · 游戏内' : ''}</option>`).join('');
  const chart = new CompareChart($('chart'), { tz: B.tz, onZoom: (a, b) => go({ start: a, end: b }) });
  let reqSeq = 0;

  $('ranges').innerHTML = Object.entries(B.ranges).map(([k]) => `<button type="button" class="btn sm" data-r="${k}">${k}</button>`).join('');
  $('ranges').addEventListener('click', e => { const b = e.target.closest('button[data-r]'); if (b) go({ range: b.dataset.r, start: null, end: null }); });
  $('selA').addEventListener('change', () => go({ a: $('selA').value }));
  $('selB').addEventListener('change', () => go({ b: $('selB').value }));
  $('btnSwap').addEventListener('click', () => go({ a: state.b, b: state.a }));
  $('chkFit').addEventListener('change', e => chart.setFit(e.target.checked));
  $('btnReset').addEventListener('click', () => go({ start: null, end: null }));

  function qs(extra) {
    const p = new URLSearchParams({ a: state.a, b: state.b });
    if (state.start != null) { p.set('start', state.start); p.set('end', state.end); } else p.set('range', state.range);
    for (const k in extra || {}) p.set(k, extra[k]);
    return p.toString();
  }
  function syncUi() {
    const custom = state.start != null, A = tg(state.a), Bt = tg(state.b);
    $('selA').innerHTML = opts(state.a); $('selB').innerHTML = opts(state.b);
    document.querySelectorAll('#ranges button').forEach(b => {
      b.classList.toggle('active', !custom && b.dataset.r === state.range);
      // 5m / 30m 只有游戏内 ping 才有意义（普通目标每分钟一个点）
      b.style.display = (['5m', '30m'].includes(b.dataset.r) && !(A.mode === 'play' && Bt.mode === 'play')) ? 'none' : '';
    });
    $('btnReset').style.display = custom ? '' : 'none';
    $('nameA').textContent = A.name; $('nameB').textContent = Bt.name;
    $('title').textContent = `${A.name}  vs  ${Bt.name}`;
  }
  function go(patch, push = true) {
    if (patch.a && patch.a === (patch.b || state.b)) patch.b = B.targets.find(t => t.id !== patch.a).id;
    if (patch.b && patch.b === (patch.a || state.a)) patch.a = B.targets.find(t => t.id !== patch.b).id;
    Object.assign(state, patch);
    if (push) history.pushState({ ...state }, '', '?' + qs());
    syncUi(); load();
  }
  window.addEventListener('popstate', e => { if (e.state) go(e.state, false); });
  history.replaceState({ ...state }, '', '?' + qs());

  async function fetchSeries(id, action, rows) {
    const p = new URLSearchParams({ action, target: id, rows });
    if (state.start != null) { p.set('start', state.start); p.set('end', state.end); } else p.set('range', state.range);
    const r = await fetch('api.php?' + p, { cache: 'no-store' });
    return r.json();
  }

  async function load() {
    const seq = ++reqSeq;
    const rows = Math.max(200, Math.min(1500, Math.round($('chart').clientWidth)));
    const now = Math.floor(Date.now() / 1000);
    const spanS = state.start != null ? state.end - state.start : ({ '5m': 300, '30m': 1800, '1h': 3600, '6h': 21600, '12h': 43200, '1d': 86400 }[state.range] || 1e9);
    const startS = state.start != null ? state.start : now - spanS;
    // 两个节点都是游戏内 ping 且在 24 小时内：用逐 ping 的精细数据；否则两边都用 RRD（保证两条曲线是同样的粒度）
    const fine = tg(state.a).mode === 'play' && tg(state.b).mode === 'play' && spanS <= 86400 + 60 && startS >= now - 86400 - 300;
    try {
      const [ja, jb] = await Promise.all([fetchSeries(state.a, fine ? 'fine' : 'series', rows), fetchSeries(state.b, fine ? 'fine' : 'series', rows)]);
      if (seq !== reqSeq) return;
      if (!ja.ok || !jb.ok) {
        chart.data = null; chart.draw(); chart.message(`加载失败：${!ja.ok ? tg(state.a).name + '：' + ja.error : tg(state.b).name + '：' + jb.error}`);
        $('cmpTable').innerHTML = ''; $('verdict').style.display = 'none'; return;
      }
      $('srcNote').textContent = fine
        ? `数据：游戏内 ping（F3+3 同款）· ${ja.source === 'raw' ? '原始样本，每格约 ' + (ja.step * 1000).toFixed(0) + 'ms' : '每秒摘要，每格 ' + ja.step + ' 秒'}`
        : '数据：' + (tg(state.a).mode === 'play' || tg(state.b).mode === 'play' ? 'RRD（每分钟一条；两个节点测量方式不同时，延迟含义不完全相同）' : 'RRD（每分钟一条）');
      chart.setData(ja, jb, [tg(state.a).name, tg(state.b).name]);
      render();
    } catch (e) { if (seq === reqSeq) chart.message('加载失败：' + e.message); }
  }

  function render() {
    const s = chart.stats(); if (!s) return;
    const A = s.A, Bs = s.B, fm = U.fmtMs, fp = U.fmtPct;
    const rows = [
      ['平均延迟（中位数的平均）', 'avg', fm, true], ['中位数', 'median', fm, true], ['P95', 'p95', fm, true],
      ['最低', 'min', fm, true], ['最高', 'max', fm, true], ['抖动（相邻点平均变化）', 'jitter', fm, true], ['标准差', 'sd', fm, true],
      ['平均丢包', 'lossAvg', fp, true], ['可用率', 'uptime', fp, false],
    ];
    const d = (x, y, f) => (x == null || y == null) ? '—' : (f === fp ? ((y - x) * 100 >= 0 ? '+' : '') + ((y - x) * 100).toFixed(1) + '%' : (y - x >= 0 ? '+' : '') + (y - x).toFixed(1) + ' ms');
    $('cmpTable').innerHTML = `<tr><th></th><th><span class="dot2" style="background:#2563eb"></span>${esc(tg(state.a).name)}</th><th><span class="dot2" style="background:#ea580c"></span>${esc(tg(state.b).name)}</th><th>差值（B − A）</th></tr>` +
      rows.map(([label, k, f, lowerBetter]) => {
        const x = A[k], y = Bs[k]; let wa = '', wb = '';
        if (x != null && y != null && Math.abs(x - y) > (f === fp ? 0.0005 : 0.05)) { const aBetter = lowerBetter ? x < y : x > y; if (aBetter) wa = 'win'; else wb = 'win'; }
        return `<tr><td>${label}</td><td class="${wa}">${f(x)}</td><td class="${wb}">${f(y)}</td><td>${d(x, y, f)}</td></tr>`;
      }).join('');
    const v = $('verdict');
    if (s.pairs > 0 && s.diffAvg != null && A.avg != null && Bs.avg != null) {
      const nameA = esc(tg(state.a).name), nameB = esc(tg(state.b).name), diff = s.diffAvg, rel = Math.abs(diff) / Math.max(A.avg, Bs.avg) * 100;
      const winner = Math.abs(diff) < 0.5 ? null : diff > 0 ? nameA : nameB, loser = diff > 0 ? nameB : nameA;
      v.style.display = '';
      v.innerHTML = winner
        ? `<b>${winner}</b> 更快：平均比 ${loser} 低 <b>${Math.abs(diff).toFixed(1)} ms</b>（比对方的平均延迟低 ${rel.toFixed(1)}%），逐点差值的中位数 ${s.diffMedian >= 0 ? '+' : ''}${s.diffMedian.toFixed(1)} ms；`
          + `在 <b>${(100 * (diff > 0 ? s.aFaster : s.bFaster)).toFixed(0)}%</b> 的时间里 ${winner} 更快，<b>${(100 * (diff > 0 ? s.bFaster : s.aFaster)).toFixed(0)}%</b> 的时间里 ${loser} 更快（共 ${s.pairs} 个可比较的点）。`
        : `两个节点的平均延迟基本一样（相差不到 0.5 ms），共 ${s.pairs} 个可比较的点。`;
      const lossDiff = (Bs.lossAvg ?? 0) - (A.lossAvg ?? 0);
      if (Math.abs(lossDiff) >= 0.005) v.innerHTML += `<br>丢包：${lossDiff > 0 ? nameB : nameA} 更高（${fp(Math.max(A.lossAvg ?? 0, Bs.lossAvg ?? 0))} vs ${fp(Math.min(A.lossAvg ?? 0, Bs.lossAvg ?? 0))}）。`;
    } else v.style.display = 'none';
  }

  syncUi(); load();
  setInterval(() => { if (!document.hidden && state.start == null) load(); }, 60000);
})();
</script>
</body>
</html>
