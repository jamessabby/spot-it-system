<?php
/**
 * S.P.O.T.-IT — Surrender Log (hand-ins at the Dispensing Room)
 * pages/surrender-log.php · styles: assets/css/pages/surrender-log.css
 *
 * Someone walks up and hands in an item they found: staff record it here from
 * the paper slip. Saving creates the Lost & Found item at once (claimable), and
 * a surrender_logs row saying who handed it in and who received it.
 * The one hand-in form of the site: the Claiming Station links here (?new=1
 * opens the form). Reads auth/get_surrender_logs.php, writes
 * auth/record_surrender.php. No SQL here.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'surrender';
$user_role   = $_SESSION['user_role'] ?? 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$rooms = array_values(array_filter(ms_rooms_for_list($monitorPdo), fn($r) => $r['is_active']));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Surrender Log | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/surrender-log.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Surrender Log</span><span class="topbar-sub">Items handed in at the Dispensing Room</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body sl-page">
      <div class="sl-bar">
        <label class="sl-search"><i class="fa-solid fa-magnifying-glass"></i>
          <input type="search" id="slSearch" placeholder="Search item, person, room…" aria-label="Search the surrender log" oninput="slFilter()"/></label>
        <span class="sl-count" id="slCount"></span>
        <button class="btn btn-primary btn-sm" onclick="openSurrender()"><i class="fa-solid fa-plus"></i> Record a hand-in</button>
      </div>

      <div class="sl-table-wrap">
        <table class="sl-table">
          <thead><tr><th>Received</th><th>Item</th><th>Handed in by</th><th>Where it was found</th><th>Condition</th><th>Received by</th><th>Now</th></tr></thead>
          <tbody id="slBody">
            <tr><td colspan="7" class="sl-empty">Loading…</td></tr>
          </tbody>
        </table>
      </div>
      <p class="sl-note"><i class="fa-solid fa-circle-info"></i> Saving a hand-in lists the item in Lost &amp; Found right away, so its owner can claim it at the Claiming Station.</p>
    </div>
  </div>
</div>

<?php /* Record a hand-in: the same details as the paper slip. */ ?>
<div class="modal-overlay" id="surrenderModal" onclick="if(event.target===this)closeModal('surrenderModal')">
  <div class="modal-box sl-modal">
    <div class="modal-head"><div class="modal-title">Record a hand-in</div><div class="modal-close" onclick="closeModal('surrenderModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <form class="modal-body sl-form" id="surrenderForm" onsubmit="submitSurrender(event)" novalidate>
      <div class="sl-sec">The item</div>
      <div class="sl-grid">
        <label><span>Item *</span><input name="item_name" required maxlength="100" placeholder="e.g. Umbrella"/></label>
        <label><span>Condition</span><select name="condition"><option>Good</option><option>Damaged</option><option>Incomplete</option></select></label>
      </div>
      <label><span>Description *</span><textarea name="item_description" required rows="3" maxlength="1000" placeholder="Colour, brand, markings, what's inside…"></textarea></label>
      <div class="sl-grid">
        <label><span>Room</span><select name="room_id"><option value="">Not a monitored room</option>
          <?php foreach ($rooms as $r): ?><option value="<?= $e($r['room_id']) ?>"><?= $e($r['room_id']) ?></option><?php endforeach; ?></select></label>
        <label><span>Exact spot *</span><input name="found_location" required maxlength="200" placeholder="e.g. back row, under desk 12"/></label>
      </div>

      <div class="sl-sec">Handed in by</div>
      <div class="sl-grid">
        <label><span>Name</span><input name="surrendered_by" maxlength="200" placeholder="Blank if they'd rather not say"/></label>
        <label><span>Student number</span><input name="surrenderer_id" maxlength="9" inputmode="numeric" placeholder="9 digits"/></label>
      </div>
      <div class="sl-role"><span>They are</span>
        <label><input type="radio" name="source" value="student" checked/> Student</label>
        <label><input type="radio" name="source" value="staff"/> Staff</label>
        <label><input type="radio" name="source" value="faculty"/> Faculty</label>
      </div>

      <div class="modal-actions">
        <button type="button" class="modal-btn dismiss" onclick="closeModal('surrenderModal')">Go back</button>
        <button type="submit" class="modal-btn recover" id="slSave"><i class="fa-solid fa-floppy-disk"></i> Save hand-in</button>
      </div>
    </form>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const SL_STATUS = {
  recovered:          ['Waiting for owner', 'ok'],
  pending_claim:      ['Claim in progress', 'warn'],
  claimed:            ['Claimed', 'muted'],
  unclaimed_archived: ['Archived', 'muted'],
};
const SL_ROLE = { student: 'Student', staff: 'Staff', faculty: 'Faculty' };
const slEsc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };
let slRows = [];

async function loadSurrenderLog() {
  const res = await spotitFetch('../auth/get_surrender_logs.php?limit=200');
  const body = document.getElementById('slBody');
  if (!res || !res.success) { body.innerHTML = '<tr><td colspan="7" class="sl-empty is-error">Could not load the surrender log.</td></tr>'; return; }
  slRows = res.items.map(it => {
    const at = spotitParseTs(it.surrendered_at);
    const [stTxt, stTone] = SL_STATUS[it.status] || ['—', 'muted'];
    const who = it.surrendered_by && it.surrendered_by !== 'Anonymous' ? it.surrendered_by : '';
    const html = `<tr>
      <td class="sl-when"><b>${at.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })}</b><small>${at.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })}</small></td>
      <td class="sl-item"><b>${slEsc(it.item_name || it.item_description)}</b>${it.item_name && it.item_name !== it.item_description ? `<small>${slEsc(it.item_description)}</small>` : ''}</td>
      <td class="sl-who">${who ? `<b>${slEsc(who)}</b>` : '<span class="muted">Not given</span>'}<small>${slEsc(SL_ROLE[it.source] || '')}${it.surrenderer_id ? ' · <code>' + slEsc(it.surrenderer_id) + '</code>' : ''}</small></td>
      <td>${it.room_id ? `<code class="sl-room">${slEsc(it.room_id)}</code> ` : ''}${slEsc(it.found_location || '—')}</td>
      <td>${slEsc(it.condition)}</td>
      <td>${slEsc(it.processed_by)}</td>
      <td><span class="sl-pill tone-${stTone}"><span class="dot"></span>${stTxt}</span></td>
    </tr>`;
    const text = [it.item_name, it.item_description, who, it.surrenderer_id, it.room_id, it.found_location, it.processed_by, stTxt].join(' ').toLowerCase();
    return { html, text };
  });
  slFilter();
}

function slFilter() {
  const q = document.getElementById('slSearch').value.trim().toLowerCase();
  const shown = slRows.filter(r => !q || r.text.includes(q));
  const body = document.getElementById('slBody');
  body.innerHTML = shown.length ? shown.map(r => r.html).join('')
    : `<tr><td colspan="7" class="sl-empty">${slRows.length ? 'Nothing matches your search.' : 'No hand-ins recorded yet.'}</td></tr>`;
  document.getElementById('slCount').textContent = slRows.length ? `${shown.length} of ${slRows.length}` : '';
}

function openSurrender() {
  openModal('surrenderModal');
  setTimeout(() => document.querySelector('#surrenderForm [name=item_name]').focus(), 60);
}

async function submitSurrender(ev) {
  ev.preventDefault();
  const f = ev.target;
  for (const n of ['item_name', 'item_description', 'found_location']) {
    if (!f[n].value.trim()) { showToast('error', 'Fill in the item, its description and the exact spot.'); f[n].focus(); return; }
  }
  const sid = f.surrenderer_id.value.replace(/\D/g, '');
  if (sid && sid.length !== 9) { showToast('error', 'A student number has 9 digits.'); f.surrenderer_id.focus(); return; }
  const btn = document.getElementById('slSave'); btn.disabled = true;
  const fd = new FormData(f);
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/record_surrender.php', { method: 'POST', body: fd });
  btn.disabled = false;
  if (r && r.success) {
    showToast('success', 'Saved. The item is now in Lost & Found.');
    f.reset(); closeModal('surrenderModal'); loadSurrenderLog();
  } else {
    // Nothing is saved on failure; the form stays open with what was typed.
    showToast('error', (r && r.message) || 'Not saved. Try again.');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  loadSurrenderLog();
  if (new URLSearchParams(location.search).get('new') === '1') openSurrender();
});
</script>
</body>
</html>
