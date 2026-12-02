<?php
/**
 * S.P.O.T.-IT — Analytics
 * pages/analytics.php · styles: assets/css/pages/records.css
 *
 * Live figures from monitoring (detections), Lost & Found (hand-ins, claims) and
 * posts (found-item posts, lost-item posts). Everything comes from
 * auth/records_data.php?view=analytics and refreshes every 10 s while the page is
 * open, so a new detection or claim shows without reloading. No SQL here.
 */
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();
$active_page = 'analytics';
$user_role   = $_SESSION['user_role'] ?? 'admin';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Analytics | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/records.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Analytics</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rc-page">
      <div class="pg-bar">
        <p>Figures from monitoring, Lost &amp; Found and posts. They update by themselves while this page is open.</p>
        <span class="rc-live pg-live" id="rcLive"><span class="dot"></span><span id="rcLiveTxt">Loading…</span></span>
      </div>
      <dl class="rc-strip" id="rcStrip">
        <div id="kOpen"><dt>Open alerts</dt><dd>–</dd><small>right now</small></div>
        <div id="kMonth"><dt>Detection events</dt><dd>–</dd><small>this month</small></div>
        <div id="kRecovered"><dt>Recovered</dt><dd>–</dd><small>this month</small></div>
        <div id="kDismissed"><dt>Dismissed</dt><dd>–</dd><small>this month</small></div>
        <div id="kClaimed"><dt>Items claimed</dt><dd>–</dd><small>this month</small></div>
        <div id="kWaiting"><dt>Dispensing Room</dt><dd>–</dd><small>waiting for owners</small></div>
      </dl>

      <section class="rc-panel">
        <h2>Detection events, last 14 days</h2>
        <p class="rc-sub">Each bar is one day. Colour shows where each event is now.</p>
        <div class="rc-chart" id="rcChart"></div>
        <div class="rc-days" id="rcDays"></div>
        <div class="rc-legend">
          <span><i style="background:var(--alert)"></i>Still missing</span>
          <span><i style="background:var(--ok)"></i>Recovered</span>
          <span><i style="background:var(--border-mid)"></i>Dismissed</span>
        </div>
      </section>

      <div class="rc-grid">
        <section class="rc-panel">
          <h2>Events by room</h2>
          <p class="rc-sub">Last 30 days.</p>
          <div class="rc-bars" id="rcRooms"></div>
          <dl class="rc-kv" id="rcCams" style="margin-top:12px"></dl>
        </section>
        <section class="rc-panel">
          <h2>Lost &amp; Found</h2>
          <p class="rc-sub">Hand-ins, claims and posts.</p>
          <dl class="rc-kv" id="rcLf"></dl>
        </section>
      </div>

      <section class="rc-panel">
        <h2>Test accuracy</h2>
        <p class="rc-sub">From the test trials recorded in the lab rooms: correct results out of all trials.</p>
        <div id="rcTrials" class="rc-empty">Loading…</div>
      </section>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const rcEl = (id) => document.getElementById(id);
const rcPrev = {};
function rcSet(id, value) {
  const box = rcEl(id), dd = box.querySelector('dd');
  if (rcPrev[id] !== undefined && rcPrev[id] !== value) { box.classList.remove('rc-flash'); void box.offsetWidth; box.classList.add('rc-flash'); }
  rcPrev[id] = value; dd.textContent = value;
}
const rcEsc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };

function rcRender(d) {
  const m = d.monitor, lf = d.lostfound, p = d.posts;
  rcSet('kOpen', m.now.open); rcEl('kOpen').classList.toggle('is-hot', m.now.open > 0);
  rcSet('kMonth', m.month.total); rcSet('kRecovered', m.month.recovered); rcSet('kDismissed', m.month.dismissed);
  rcSet('kClaimed', lf.claimed_month); rcSet('kWaiting', lf.waiting);

  // 14-day chart
  const days = Object.entries(m.by_day);
  const max = Math.max(1, ...days.map(([, v]) => v.open + v.recovered + v.dismissed));
  const today = new Date().toLocaleDateString('en-CA');
  rcEl('rcChart').innerHTML = days.map(([day, v]) => {
    const tot = v.open + v.recovered + v.dismissed, h = (n) => (n / max * 100).toFixed(1) + '%';
    return `<div class="rc-col" title="${day}: ${tot} event(s)">${tot ? `<span class="n">${tot}</span>` : ''}
      <div class="seg dismissed" style="height:${h(v.dismissed)}"></div><div class="seg recovered" style="height:${h(v.recovered)}"></div><div class="seg open" style="height:${h(v.open)}"></div></div>`;
  }).join('');
  rcEl('rcDays').innerHTML = days.map(([day]) => {
    const dt = new Date(day + 'T00:00:00+08:00');
    return `<span class="${day === today ? 'is-today' : ''}">${day === today ? 'Today' : dt.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })}</span>`;
  }).join('');

  // rooms + cameras
  const rmax = Math.max(1, ...m.by_room.map(r => r.n));
  rcEl('rcRooms').innerHTML = m.by_room.length ? m.by_room.map(r =>
    `<div class="rc-bar"><code>${rcEsc(r.room)}</code><div class="track"><div class="fill" style="width:${(r.n / rmax * 100).toFixed(1)}%"></div></div><span class="val">${r.n}</span></div>`).join('')
    : '<div class="rc-empty">No detection events in the last 30 days.</div>';
  rcEl('rcCams').innerHTML = `<div><dt>From camera 1 (LEFT)</dt><dd>${m.by_camera['1']}</dd></div><div><dt>From camera 2 (RIGHT)</dt><dd>${m.by_camera['2']}</dd></div>`;

  // lost & found
  const fp = p.found_posts;
  rcEl('rcLf').innerHTML = [
    ['Waiting at the Dispensing Room', lf.waiting], ['Hand-ins this month', lf.hand_ins_month],
    ['head', 'Claims'], ['Waiting for review', lf.claims.pending], ['Approved, owner not here yet', lf.claims.approved],
    ['Claimed (all time)', lf.claims.claimed], ['Rejected (all time)', lf.claims.rejected],
    ['head', 'Posts'], ['Found-item posts to review', fp.pending], ['Found-item posts published', fp.approved],
    ['Lost-item posts, last 30 days', p.lost_posts_30d], ['Social Feed posts, last 30 days', p.feed_posts_30d],
  ].map(([k, v]) => k === 'head' ? `<div class="rc-kv-head"><dt>${v}</dt><dd></dd></div>` : `<div><dt>${k}</dt><dd>${v}</dd></div>`).join('');

  // trials
  const t = m.trials;
  rcEl('rcTrials').className = t && t.total ? '' : 'rc-empty';
  rcEl('rcTrials').innerHTML = t && t.total
    ? `<dl class="rc-kv"><div><dt>Accuracy</dt><dd>${t.accuracy}%</dd></div><div><dt>Trials</dt><dd>${t.correct} correct of ${t.total}</dd></div></dl>`
    : 'No lab test trials recorded yet.';

  rcEl('rcLive').classList.remove('is-stale');
  rcEl('rcLiveTxt').textContent = 'Live · updated ' + spotitParseTs(d.at).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', second: '2-digit' });
}

async function rcLoad() {
  if (document.hidden) return;
  const r = await spotitFetch('../auth/records_data.php?view=analytics');
  if (r && r.success) rcRender(r);
  else { rcEl('rcLive').classList.add('is-stale'); rcEl('rcLiveTxt').textContent = 'Could not refresh. Retrying…'; }
}
rcLoad();
setInterval(rcLoad, 10000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) rcLoad(); });
</script>
</body>
</html>
