<?php
/**
 * S.P.O.T.-IT — Audit Log
 * pages/admin-audit.php · styles: assets/css/pages/records.css (.rc-*, .au-*)
 *
 * Who did what: only actions taken by people (alert reviews and status changes,
 * hand-ins, claims, post reviews, room and camera setup, account changes).
 * Summary strip, one card per person (last 30 days, with the kind of work they did),
 * and a day-by-day timeline. Automatic events (detections, timer escalations) and
 * sign-ins are in System Logs. Live: auth/records_data.php?view=audit, polled every
 * 5 s while the page is open. No SQL here.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();
$active_page = 'audit';
$user_role   = $_SESSION['user_role'] ?? 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$groups = array_diff_key(MS_LOG_GROUPS, ['detection' => 1, 'other' => 1]);
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Audit Log | S.P.O.T.-IT</title>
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
      <div><span class="topbar-title">Audit Log</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rc-page au-page">
      <div class="pg-bar">
        <p>Actions taken by people. Detections, timer escalations and sign-ins are in <a href="system-logs.php">System Logs</a>.</p>
        <span class="rc-live pg-live" id="rcLive"><span class="dot"></span><span id="rcLiveTxt">Loading…</span></span>
      </div>
      <dl class="rc-strip au-strip">
        <div id="sToday"><dt>Actions today</dt><dd>–</dd><small>by people</small></div>
        <div id="sWeek"><dt>This week</dt><dd>–</dd><small>last 7 days</small></div>
        <div id="sMonth"><dt>Last 30 days</dt><dd>–</dd><small>all actions</small></div>
        <div id="sPeople"><dt>People</dt><dd>–</dd><small>who acted, 30 days</small></div>
        <div id="sTop"><dt>Busiest area</dt><dd class="au-top">–</dd><small id="sTopN">30 days</small></div>
      </dl>

      <div class="au-layout">
        <aside class="au-side">
          <section class="rc-panel au-people-panel">
            <div class="au-panel-head"><h2>People</h2><button type="button" class="au-clear" id="auAll" hidden>Show everyone</button></div>
            <p class="rc-sub">Last 30 days. Click a person to see only their actions.</p>
            <div class="au-people" id="auPeople"><div class="rc-empty">Loading…</div></div>
          </section>
          <section class="rc-panel au-key">
            <h2>Areas</h2>
            <ul class="au-legend">
              <li><i class="g-review"></i><b>Alert reviews</b><span>Dismiss, recovered, confirm missing, review</span></li>
              <li><i class="g-lostfound"></i><b>Lost &amp; Found</b><span>Hand-ins, claims, found-item posts, exports</span></li>
              <li><i class="g-setup"></i><b>Rooms &amp; cameras</b><span>Rooms, zones, baselines, detectors</span></li>
              <li><i class="g-accounts"></i><b>Accounts</b><span>Sign-ups, passwords, User Management</span></li>
            </ul>
          </section>
        </aside>

        <section class="rc-panel au-feed-panel">
          <div class="au-panel-head">
            <h2 id="auFeedTitle">Activity</h2>
            <label class="rc-search au-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="auQ" placeholder="Search actions" aria-label="Search actions"/></label>
          </div>
          <div class="rc-chips au-chips" id="rcGroups">
            <button type="button" class="rc-chip active" data-g="">All areas</button>
            <?php foreach ($groups as $k => $l): ?><button type="button" class="rc-chip" data-g="<?= $k ?>"><i class="au-dot g-<?= $k ?>"></i><?= $e($l) ?></button><?php endforeach; ?>
          </div>
          <div class="au-feed" id="auFeed"><div class="rc-empty">Loading…</div></div>
          <p class="rc-more">Newest 200 actions for the chosen filters. New actions appear at the top as they happen.</p>
        </section>
      </div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const auEl = (id) => document.getElementById(id);
const auEsc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };
const AU_ICON = { review: 'fa-bell', lostfound: 'fa-box-open', setup: 'fa-video', accounts: 'fa-user', other: 'fa-circle', detection: 'fa-eye' };
let auFilter = { group: '', user: '', q: '' }, auMaxId = 0, auRows = [], auGroups = {}, auPeopleList = [];
const auTime = (at) => spotitParseTs(at).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
function auDay(at) {
  const k = spotitDayKey(spotitParseTs(at)), today = spotitDayKey(new Date()), y = spotitDayKey(new Date(Date.now() - 864e5));
  return k === today ? 'Today' : k === y ? 'Yesterday' : spotitParseTs(at).toLocaleDateString('en-PH', { weekday: 'long', month: 'short', day: 'numeric' });
}
function auAgo(at) {
  const s = Math.max(0, (Date.now() - spotitParseTs(at).getTime()) / 1000);
  if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago';
  if (s < 86400) return Math.floor(s / 3600) + ' h ago'; return Math.floor(s / 86400) + ' d ago';
}
function auSet(id, v) { const dd = auEl(id).querySelector('dd'); if (dd.textContent !== String(v)) { dd.textContent = v; } }

function auSummary(sm) {
  auSet('sToday', sm.today); auSet('sWeek', sm.week); auSet('sMonth', sm.month); auSet('sPeople', sm.people);
  const top = Object.entries(sm.groups)[0];
  auSet('sTop', top ? (auGroups[top[0]] || top[0]) : '–');
  auEl('sTopN').textContent = top ? `${top[1]} action${top[1] === 1 ? '' : 's'}, 30 days` : 'no actions yet';
}

function auPeople(list) {
  auPeopleList = list;
  const box = auEl('auPeople');
  auEl('auAll').hidden = !auFilter.user;
  if (!list.length) { box.innerHTML = '<div class="rc-empty">No one has taken an action in the last 30 days.</div>'; return; }
  box.innerHTML = list.map(p => {
    const bar = Object.entries(p.groups).map(([g, n]) => `<i class="g-${g}" style="flex:${n}" title="${auEsc(auGroups[g] || g)}: ${n}"></i>`).join('');
    const ini = (p.name || '?').split(/\s+/).map(w => w[0]).slice(0, 2).join('').toUpperCase();
    return `<button type="button" class="au-person ${String(p.id) === auFilter.user ? 'active' : ''}" data-u="${p.id}">
      <span class="au-av">${p.photo ? `<img src="${auEsc(p.photo)}" alt="" onerror="this.remove()">` : ''}<span>${auEsc(ini)}</span></span>
      <span class="au-pmain"><b>${auEsc(p.name)}</b><small><em class="au-role">${auEsc(p.role)}</em> · last ${auEsc(auAgo(p.last))}</small>
        <span class="au-mix" aria-hidden="true">${bar}</span></span>
      <span class="au-pn"><b>${p.n}</b><small>action${p.n === 1 ? '' : 's'}</small></span></button>`;
  }).join('');
}

function auFeed(fresh = new Set()) {
  const box = auEl('auFeed');
  const who = auFilter.user && auPeopleList.find(p => String(p.id) === auFilter.user);
  auEl('auFeedTitle').textContent = who ? `Activity · ${who.name}` : 'Activity';
  if (!auRows.length) { box.innerHTML = `<div class="au-empty"><i class="fa-regular fa-clipboard"></i><p>No actions for these filters yet.</p></div>`; return; }
  let html = '', day = '';
  // Newest first by time (ties by id), so days and times always read top-down.
  const rows = [...auRows].sort((a, b) => (spotitParseTs(b.at) - spotitParseTs(a.at)) || (b.id - a.id));
  for (const r of rows) {
    const d = auDay(r.at);
    if (d !== day) { if (day) html += '</ol>'; html += `<h3 class="au-day">${auEsc(d)}</h3><ol class="au-list">`; day = d; }
    html += `<li class="au-item g-${r.group} ${fresh.has(r.id) ? 'is-new' : ''}">
      <span class="au-ic"><i class="fa-solid ${AU_ICON[r.group] || 'fa-circle'}"></i></span>
      <div class="au-body">
        <div class="au-line"><b>${auEsc(r.by)}</b> <span>${auEsc(r.label.charAt(0).toLowerCase() + r.label.slice(1))}</span>${r.room ? `<code>${auEsc(r.room)}</code>` : ''}</div>
        ${r.message ? `<p>${auEsc(r.message)}</p>` : ''}
      </div>
      <time datetime="${auEsc(r.at)}">${auEsc(auTime(r.at))}</time></li>`;
  }
  box.innerHTML = html + '</ol>';
}

function auQs(since) {
  const p = new URLSearchParams({ view: 'audit', group: auFilter.group, user: auFilter.user, q: auFilter.q });
  if (since) p.set('since', since);
  return '../auth/records_data.php?' + p.toString();
}
function auStamp(at, ok = true) {
  auEl('rcLive').classList.toggle('is-stale', !ok);
  auEl('rcLiveTxt').textContent = ok ? 'Live · updated ' + spotitParseTs(at).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', second: '2-digit' }) : 'Could not refresh. Retrying…';
}
function auApply(r) { auGroups = r.groups || auGroups; auSummary(r.summary); auPeople(r.people); }
async function auReload() {
  const r = await spotitFetch(auQs(0));
  if (!r || !r.success) { auStamp(null, false); return; }
  auApply(r); auRows = r.rows; auMaxId = auRows.length ? auRows[0].id : 0; auFeed(); auStamp(r.at);
}
async function auPoll() {
  if (document.hidden) return;
  const r = await spotitFetch(auQs(auMaxId));
  if (!r || !r.success) { auStamp(null, false); return; }
  auApply(r);
  if (r.rows.length) { auRows = [...r.rows, ...auRows].slice(0, 200); auMaxId = auRows[0].id; auFeed(new Set(r.rows.map(x => x.id))); }
  auStamp(r.at);
}
auEl('rcGroups').addEventListener('click', (e) => {
  const b = e.target.closest('.rc-chip'); if (!b) return;
  auEl('rcGroups').querySelectorAll('.rc-chip').forEach(c => c.classList.toggle('active', c === b));
  auFilter.group = b.dataset.g; auReload();
});
auEl('auPeople').addEventListener('click', (e) => {
  const b = e.target.closest('.au-person'); if (!b) return;
  auFilter.user = auFilter.user === b.dataset.u ? '' : b.dataset.u; auReload();
});
auEl('auAll').addEventListener('click', () => { auFilter.user = ''; auReload(); });
let auT; auEl('auQ').addEventListener('input', (e) => { clearTimeout(auT); auT = setTimeout(() => { auFilter.q = e.target.value.trim(); auReload(); }, 300); });
auReload();
setInterval(auPoll, 5000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) auPoll(); });
</script>
</body>
</html>
