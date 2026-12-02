<?php
/**
 * S.P.O.T.-IT — System Logs
 * pages/system-logs.php · styles: assets/css/pages/records.css
 *
 * Everything written to monitoring_logs: detections, escalations, alert reviews,
 * Lost & Found actions, room and camera setup, accounts. Filter by group, room or
 * text; new entries appear on their own (auth/records_data.php?view=logs, polled
 * every 5 s with since=<newest id>). Year-end CSV exports live here
 * (auth/export_records.php, auth/export_inventory_log.php). No SQL here.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();
$active_page = 'logs';
$user_role   = $_SESSION['user_role'] ?? 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$rooms = array_values(array_filter(ms_rooms_for_list($monitorPdo), fn($r) => $r['room_id'] !== 'DESK'));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>System Logs | S.P.O.T.-IT</title>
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
      <div><span class="topbar-title">System Logs</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rc-page">
      <div class="pg-bar">
        <p>Everything the system recorded: detections, reviews, Lost &amp; Found, rooms and cameras, accounts.</p>
        <span class="rc-live pg-live" id="rcLive"><span class="dot"></span><span id="rcLiveTxt">Loading…</span></span>
      </div>
      <section class="rc-panel" style="margin-bottom:14px">
        <h2>Export records</h2>
        <p class="rc-sub">CSV files that open in Excel, with a title block saying what is in them and who exported it.</p>
        <div class="rc-exports">
          <a class="btn btn-sm" href="../auth/export_records.php?dataset=claimants"><i class="fa-solid fa-file-csv"></i> Claimed items</a>
          <a class="btn btn-sm" href="../auth/export_records.php?dataset=unclaimed"><i class="fa-solid fa-file-csv"></i> Unclaimed items</a>
          <a class="btn btn-sm" href="../auth/export_inventory_log.php?period=all"><i class="fa-solid fa-file-csv"></i> Detection log</a>
        </div>
      </section>

      <div class="rc-bar-filters">
        <div class="rc-chips" id="rcGroups">
          <button type="button" class="rc-chip active" data-g="">All</button>
          <?php foreach (MS_LOG_GROUPS as $k => $l): ?><button type="button" class="rc-chip" data-g="<?= $k ?>"><?= $e($l) ?></button><?php endforeach; ?>
        </div>
        <select id="rcRoom" aria-label="Room"><option value="">All rooms</option>
          <?php foreach ($rooms as $r): ?><option value="<?= $e($r['room_id']) ?>"><?= $e($r['room_id']) ?></option><?php endforeach; ?></select>
        <label class="rc-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="rcQ" placeholder="Search the log" aria-label="Search the log"/></label>
      </div>

      <div class="rc-table-wrap">
        <table class="rc-table">
          <thead><tr><th>When</th><th>What happened</th><th>Group</th><th>Room</th><th>By</th></tr></thead>
          <tbody id="rcBody"><tr><td colspan="5" class="rc-empty">Loading…</td></tr></tbody>
        </table>
      </div>
      <p class="rc-more">Newest 200 entries for the chosen filters. New entries appear at the top as they happen.</p>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const rcEl = (id) => document.getElementById(id);
const rcEsc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };
const RC_GROUPS = <?= json_encode(MS_LOG_GROUPS) ?>;
let rcFilter = { group: '', room: '', q: '' }, rcMaxId = 0, rcRows = [];

function rcRow(r, fresh) {
  const t = spotitParseTs(r.at);
  return `<tr class="${fresh ? 'is-new' : ''}">
    <td class="rc-when">${t.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })}<small>${t.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', second: '2-digit' })}</small></td>
    <td class="rc-what"><b>${rcEsc(r.label)}</b>${r.message ? `<small>${rcEsc(r.message)}</small>` : ''}</td>
    <td><span class="rc-tag g-${r.group}">${rcEsc(RC_GROUPS[r.group] || r.group)}</span></td>
    <td class="rc-room">${rcEsc(r.room || '–')}</td>
    <td class="rc-by ${r.by_id ? '' : 'is-system'}">${rcEsc(r.by)}</td></tr>`;
}
function rcPaint(freshIds = new Set()) {
  rcEl('rcBody').innerHTML = rcRows.length ? rcRows.map(r => rcRow(r, freshIds.has(r.id))).join('')
    : '<tr><td colspan="5" class="rc-empty">Nothing logged for these filters yet.</td></tr>';
}
function rcQs(since) {
  const p = new URLSearchParams({ view: 'logs', ...rcFilter });
  if (since) p.set('since', since);
  return '../auth/records_data.php?' + p.toString();
}
function rcStamp(at, ok = true) {
  rcEl('rcLive').classList.toggle('is-stale', !ok);
  rcEl('rcLiveTxt').textContent = ok ? 'Live · updated ' + spotitParseTs(at).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', second: '2-digit' }) : 'Could not refresh. Retrying…';
}
async function rcReload() {
  const r = await spotitFetch(rcQs(0));
  if (!r || !r.success) { rcStamp(null, false); return; }
  rcRows = r.rows; rcMaxId = rcRows.length ? rcRows[0].id : 0; rcPaint(); rcStamp(r.at);
}
async function rcPoll() {
  if (document.hidden) return;
  const r = await spotitFetch(rcQs(rcMaxId));
  if (!r || !r.success) { rcStamp(null, false); return; }
  if (r.rows.length) {
    rcRows = [...r.rows, ...rcRows].slice(0, 200); rcMaxId = rcRows[0].id;
    rcPaint(new Set(r.rows.map(x => x.id)));
  }
  rcStamp(r.at);
}
rcEl('rcGroups').addEventListener('click', (e) => {
  const b = e.target.closest('.rc-chip'); if (!b) return;
  rcEl('rcGroups').querySelectorAll('.rc-chip').forEach(c => c.classList.toggle('active', c === b));
  rcFilter.group = b.dataset.g; rcReload();
});
rcEl('rcRoom').addEventListener('change', (e) => { rcFilter.room = e.target.value; rcReload(); });
let rcT; rcEl('rcQ').addEventListener('input', (e) => { clearTimeout(rcT); rcT = setTimeout(() => { rcFilter.q = e.target.value.trim(); rcReload(); }, 300); });
rcReload();
setInterval(rcPoll, 5000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) rcPoll(); });
</script>
</body>
</html>
