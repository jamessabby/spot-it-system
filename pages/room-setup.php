<?php
/**
 * S.P.O.T.-IT — Room Setup
 * pages/room-setup.php · styles: assets/css/pages/room-setup.css
 *
 * Every room (in service first, then out of service): code + name, floor, its
 * cameras with each camera's own detector state, baseline + zones per camera,
 * last calibration. Add / edit a room (camera addresses and accounts), take it
 * out of service (releases its camera addresses), archive it.
 *   add_room.php · edit_room.php · toggle_room_enabled.php · delete_room.php (archives)
 * Each action is written to monitoring_logs (System Logs).
 * Baseline and zones are set per camera in Camera Setup.
 * No SQL here: services/monitoring/db.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/detector_launcher.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'setup';
$user_role   = $_SESSION['user_role'] ?? 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$rooms = [];
foreach (ms_setup_rooms($monitorPdo) as $r) {
    $two     = (int)$r['camera_count'] === 2;
    $enabled = (int)($r['is_enabled'] ?? 1) === 1;
    $zones   = ms_zone_counts($monitorPdo, $r['room_id']);
    $cams    = [];
    foreach ($two ? [1, 2] : [1] as $n) {
        $ip   = $n === 2 ? $r['camera2_ip'] : $r['camera_ip'];
        $st   = detector_camera_status($r['room_id'], $n);
        $cond = $enabled ? detector_camera_condition($st, $ip) : ['key' => 'out', 'label' => 'Out of service', 'tone' => 'muted'];
        $cams[] = [
            'n' => $n, 'tag' => $two ? ($n === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : 'CAM01', 'ip' => $ip,
            'cond' => $cond, 'zones' => $zones[$n],
            'baseline' => is_file(detector_ref_image_file(detector_key($r['room_id'], $n))),
        ];
    }
    $r['cams'] = $cams; $r['two'] = $two; $r['enabled'] = $enabled;
    // monitoring_status 'inactive' means either "no zones yet" (a new room) or "paused by
    // the detector after a mass deviation" (zones exist): say which.
    $r['flag'] = !$enabled ? null
        : (array_sum($zones) === 0 ? ['Needs zones', 'is-info', 'Register its zones in Camera Setup']
        : ($r['monitoring_status'] === 'calibrating' ? ['Calibrating', 'is-warn', 'Calibration in progress']
        : ($r['monitoring_status'] !== 'active' ? ['Paused', 'is-warn', 'Paused after many items went missing at once: capture a new baseline and check the zones'] : null)));
    $rooms[] = $r;
}
$inService = count(array_filter($rooms, fn($r) => $r['enabled']));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Room Setup | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-setup.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Room Setup</span><span class="topbar-sub">Rooms and their cameras</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rs-page">
      <div class="pg-bar">
        <p><?= count($rooms) ?> room<?= count($rooms) === 1 ? '' : 's' ?> · <?= $inService ?> in service. Set each camera's baseline and zones in <a href="camera-setup.php">Camera Setup</a>.</p>
        <div class="pg-actions"><button class="btn btn-primary btn-sm" onclick="openRoomModal()"><i class="fa-solid fa-plus"></i> Add room</button></div>
      </div>

      <div class="rs-table-wrap">
        <?php if (!$rooms): ?>
          <p class="rs-empty"><i class="fa-solid fa-door-closed"></i> No rooms yet. <a href="#" onclick="openRoomModal();return false;">Add the first room</a>.</p>
        <?php else: ?>
        <table class="rs-table">
          <thead><tr><th>Room</th><th>Floor</th><th>Cameras</th><th>Baseline · zones</th><th>Last calibrated</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($rooms as $r):
            $rid = $r['room_id'];
            $edit = ['room_id' => $rid, 'room_name' => $r['room_name'], 'camera_count' => (int)$r['camera_count'],
                     'camera_ip' => $r['camera_ip'], 'camera_user' => $r['camera_user'], 'has_pass' => (bool)$r['has_pass'],
                     'camera2_ip' => $r['camera2_ip'], 'camera2_user' => $r['camera2_user'], 'has_pass2' => (bool)$r['has_pass2']]; ?>
            <tr class="<?= $r['enabled'] ? '' : 'is-out' ?>">
              <td class="rs-room">
                <code><?= $e($rid) ?></code><b><?= $e($r['room_name']) ?></b>
                <?php if (!$r['enabled']): ?><span class="rs-flag">Out of service</span><?php elseif ($r['flag']): ?><span class="rs-flag <?= $r['flag'][1] ?>" title="<?= $e($r['flag'][2]) ?>"><?= $e($r['flag'][0]) ?></span><?php endif; ?>
              </td>
              <td class="rs-floor" title="<?= $e($r['floor'] ?: '') ?>"><?= $e(ms_parse_room_code($rid)['floor_short'] ?? ($r['floor'] ?: '—')) ?></td>
              <td>
                <ul class="rs-cams">
                  <?php foreach ($r['cams'] as $c): ?>
                  <li>
                    <span class="rs-cam"><?= $e($c['tag']) ?></span>
                    <span class="rs-ip"><?= $c['ip'] ? ($r['enabled'] ? $e($c['ip']) : '<s title="Released: free for another room">' . $e($c['ip']) . '</s>') : '<em>No address</em>' ?></span>
                    <?php if ($r['enabled'] && $c['ip']): ?><span class="rs-cond tone-<?= $e($c['cond']['tone']) ?>"><span class="dot"></span><?= $e($c['cond']['label']) ?></span><?php endif; ?>
                  </li>
                  <?php endforeach; ?>
                </ul>
              </td>
              <td>
                <ul class="rs-cams is-setup">
                  <?php foreach ($r['cams'] as $c): ?>
                  <li><span class="rs-base<?= $c['baseline'] ? ' is-ok' : '' ?>"><i class="fa-solid fa-image"></i> <?= $c['baseline'] ? 'Baseline' : 'No baseline' ?></span>
                      <span class="rs-zones"><?= (int)$c['zones'] ?> zone<?= $c['zones'] === 1 ? '' : 's' ?></span></li>
                  <?php endforeach; ?>
                </ul>
              </td>
              <td class="rs-when"><?php if ($r['last_calibrated']): $lc = strtotime($r['last_calibrated']); ?><?= $e(date('M j, Y', $lc)) ?><small><?= $e(date('g:i A', $lc)) ?></small><?php else: ?>—<?php endif; ?></td>
              <td class="rs-acts">
                <?php if ($r['enabled']): ?>
                  <a class="btn btn-sm" href="camera-setup.php?room=<?= urlencode($rid) ?>" title="Baseline and zones in Camera Setup"><i class="fa-solid fa-crosshairs"></i> Zones</a>
                <?php endif; ?>
                <details class="rs-menu">
                  <summary class="btn btn-sm" title="More"><i class="fa-solid fa-ellipsis"></i><span class="visually-hidden">More for <?= $e($rid) ?></span></summary>
                  <div class="rs-menu-list">
                    <button type="button" data-room="<?= $e(json_encode($edit)) ?>" onclick="openRoomModal(this)"><i class="fa-solid fa-pen"></i> Edit room</button>
                    <button type="button" onclick="toggleRoomEnabled('<?= $e($rid) ?>', <?= $r['enabled'] ? 0 : 1 ?>)"><i class="fa-solid <?= $r['enabled'] ? 'fa-circle-pause' : 'fa-circle-play' ?>"></i> <?= $r['enabled'] ? 'Take out of service' : 'Put back in service' ?></button>
                    <button type="button" class="is-danger" onclick="archiveRoom('<?= $e($rid) ?>')"><i class="fa-solid fa-box-archive"></i> Archive room</button>
                  </div>
                </details>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php /* Room form (add + edit share one pop-up) */ ?>
<div class="modal-overlay" id="roomModal" onclick="if(event.target===this)closeModal('roomModal')">
  <div class="modal-box" style="max-width:560px;">
    <div class="modal-head">
      <div class="modal-title" id="roomModalTitle">Add room</div>
      <div class="modal-close" onclick="closeModal('roomModal')"><i class="fa-solid fa-xmark"></i></div>
    </div>
    <div class="modal-body">
      <div class="rs-grid">
        <div class="form-group">
          <label class="form-label" for="rfCode">Room code *</label>
          <input type="text" class="form-control rs-code" id="rfCode" placeholder="e.g. MLH301" maxlength="10" autocomplete="off"/>
          <div class="rs-floorhint" id="rfFloor"><i class="fa-solid fa-circle-info"></i> H = above ground, B = basement · first digit = floor · last two = room no.</div>
        </div>
        <div class="form-group">
          <label class="form-label" for="rfName">Room name *</label>
          <input type="text" class="form-control" id="rfName" placeholder="e.g. Computer Laboratory" maxlength="100"/>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Cameras in this room</label>
        <div class="seg-tabs rs-count" role="radiogroup">
          <button type="button" class="seg-tab active" data-count="1" onclick="setCamCount(1)">1 camera</button>
          <button type="button" class="seg-tab" data-count="2" onclick="setCamCount(2)">2 cameras</button>
        </div>
      </div>

      <?php foreach ([1 => '', 2 => '2'] as $n => $sfx): ?>
      <fieldset class="rs-camset" id="rfCam<?= $n ?>"<?= $n === 2 ? ' hidden' : '' ?>>
        <legend>Camera <?= $n ?> <span><?= $n === 1 ? 'LEFT side' : 'RIGHT side' ?> · Tapo TC65</span></legend>
        <div class="form-group">
          <label class="form-label" for="rfIp<?= $sfx ?>">Local IP address</label>
          <input type="text" class="form-control font-monospace" id="rfIp<?= $sfx ?>" placeholder="e.g. 192.168.1.<?= 100 + $n ?>"/>
        </div>
        <div class="rs-grid">
          <div class="form-group">
            <label class="form-label" for="rfUser<?= $sfx ?>">Camera account</label>
            <input type="text" class="form-control" id="rfUser<?= $sfx ?>" autocomplete="off"/>
          </div>
          <div class="form-group">
            <label class="form-label" for="rfPass<?= $sfx ?>">Password</label>
            <input type="password" class="form-control" id="rfPass<?= $sfx ?>" autocomplete="new-password"/>
          </div>
        </div>
      </fieldset>
      <?php endforeach; ?>
      <p class="rs-note"><i class="fa-solid fa-circle-info"></i> Each camera runs its own detector. The address can be added later; the room is watched once it has one.</p>

      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('roomModal')">Go back</button>
        <button class="modal-btn recover" id="rfSave" onclick="saveRoom()"><i class="fa-solid fa-check"></i> Save room</button>
      </div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
/* Room form: mirrors ms_parse_room_code() for the preview; the server derives the floor itself. */
let rfMode = 'add', rfCount = 1;
function parseRoomCode(code) {
  const m = /^([A-Z]{1,4})([HB])([1-9])(\d{2})$/.exec((code || '').trim().toUpperCase());
  if (!m) return null;
  const n = +m[3], ord = n + (['th', 'st', 'nd', 'rd'][n % 10] || 'th');
  return (m[2] === 'H' ? ord + ' floor' : 'Basement ' + n) + ' · room ' + m[4] + ' · building ' + m[1];
}
function previewFloor() {
  const el = document.getElementById('rfFloor');
  const code = document.getElementById('rfCode').value;
  const f = parseRoomCode(code);
  el.classList.toggle('is-ok', !!f);
  el.classList.toggle('is-bad', !f && code.trim().length >= 4 && rfMode === 'add');
  el.innerHTML = f ? '<i class="fa-solid fa-location-dot"></i> ' + f
    : (rfMode === 'edit' ? '<i class="fa-solid fa-circle-info"></i> Older room code: the stored floor is kept.'
       : '<i class="fa-solid fa-circle-info"></i> H = above ground, B = basement · first digit = floor · last two = room no.');
}
function setCamCount(n) {
  rfCount = n;
  document.querySelectorAll('.rs-count .seg-tab').forEach((b) => b.classList.toggle('active', +b.dataset.count === n));
  document.getElementById('rfCam2').hidden = n !== 2;
}
function openRoomModal(btn) {
  document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false);
  const r = btn ? JSON.parse(btn.dataset.room) : null;
  rfMode = r ? 'edit' : 'add';
  document.getElementById('roomModalTitle').textContent = r ? 'Edit room ' + r.room_id : 'Add room';
  const code = document.getElementById('rfCode');
  code.value = r ? r.room_id : ''; code.disabled = !!r;
  document.getElementById('rfName').value = r ? (r.room_name || '') : '';
  ['', '2'].forEach((s) => {
    document.getElementById('rfIp' + s).value = r ? (r['camera' + s + '_ip'] || '') : '';
    document.getElementById('rfUser' + s).value = r ? (r['camera' + s + '_user'] || '') : '';
    const p = document.getElementById('rfPass' + s);
    p.value = '';
    p.placeholder = r && r['has_pass' + s] ? 'Saved: leave blank to keep' : 'Leave blank if none';
  });
  setCamCount(r && +r.camera_count === 2 ? 2 : 1);
  previewFloor();
  openModal('roomModal');
  setTimeout(() => (r ? document.getElementById('rfName') : code).focus(), 50);
}
async function saveRoom() {
  const v = (id) => document.getElementById(id).value.trim();
  if (rfMode === 'add' && !parseRoomCode(v('rfCode'))) { showToast('error', 'Room code must look like MLH301 or MLB205.'); return; }
  if (!v('rfName')) { showToast('error', 'Enter the room name.'); return; }
  const fd = new FormData();
  fd.append('room_id', v('rfCode').toUpperCase());
  fd.append('room_name', v('rfName'));
  fd.append('camera_count', rfCount);
  ['', '2'].forEach((s) => {
    fd.append('camera' + s + '_ip', v('rfIp' + s));
    fd.append('camera' + s + '_user', v('rfUser' + s));
    fd.append('camera' + s + '_pass', document.getElementById('rfPass' + s).value);
  });
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const btn = document.getElementById('rfSave'); btn.disabled = true;
  const r = await spotitFetch(rfMode === 'add' ? '../auth/add_room.php' : '../auth/edit_room.php', { method: 'POST', body: fd });
  btn.disabled = false;
  if (r && r.success) { showToast('success', r.message); closeModal('roomModal'); setTimeout(() => location.reload(), 900); }
  else showToast('error', (r && r.message) || 'Could not save the room.');
}
document.addEventListener('DOMContentLoaded', () => {
  const c = document.getElementById('rfCode');
  if (c) c.addEventListener('input', () => { c.value = c.value.toUpperCase(); previewFloor(); });
});

async function roomPost(url, data) {
  const fd = new FormData();
  Object.entries(data).forEach(([k, v]) => fd.append(k, v));
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  return spotitFetch(url, { method: 'POST', body: fd });
}

async function toggleRoomEnabled(roomId, enable) {
  document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false);
  const ok = enable
    ? await spotitConfirm('It can be watched again once its detector is switched on.', { title: `Put ${roomId} back in service?`, ok: 'Put back in service', cancel: 'Go back' })
    : await spotitConfirm('Monitoring stops and its camera addresses are freed for another room. Its baseline, zones and history are kept.', { title: `Take ${roomId} out of service?`, ok: 'Take out of service', cancel: 'Go back' });
  if (!ok) return;
  const r = await roomPost('../auth/toggle_room_enabled.php', { room_id: roomId, enabled: enable });
  if (r && r.success) { showToast('success', r.message || 'Room updated.'); setTimeout(() => location.reload(), 900); }
  else showToast('error', (r && r.message) || 'Could not update the room.');
}

async function archiveRoom(roomId) {
  document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false);
  const ok = await spotitConfirm('It leaves Room Setup and is no longer watched. Its detection history, zones and logs are kept, and adding a room with the same code brings it back.',
    { title: `Archive ${roomId}?`, ok: 'Archive room', cancel: 'Go back', danger: true });
  if (!ok) return;
  const r = await roomPost('../auth/delete_room.php', { room_id: roomId });
  if (r && r.success) { showToast('success', r.message); setTimeout(() => location.reload(), 900); }
  else showToast('error', (r && r.message) || 'Could not archive the room.');
}

// Menus: one open at a time, closed by a click elsewhere or Escape.
// The list is fixed to the window so the table's scroll box cannot clip it; it opens upward near the bottom.
document.querySelectorAll('details.rs-menu').forEach(d => d.addEventListener('toggle', () => {
  if (!d.open) return;
  document.querySelectorAll('details.rs-menu[open]').forEach(o => { if (o !== d) o.open = false; });
  const r = d.querySelector('summary').getBoundingClientRect(), list = d.querySelector('.rs-menu-list');
  list.style.right = Math.max(8, innerWidth - r.right) + 'px';
  const h = list.offsetHeight;
  list.style.top = (innerHeight - r.bottom - 6 >= h + 8 ? r.bottom + 6 : Math.max(8, r.top - 6 - h)) + 'px';
}));
window.addEventListener('scroll', () => document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false), true);
window.addEventListener('resize', () => document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false));
document.addEventListener('click', (e) => document.querySelectorAll('details.rs-menu[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; }));
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.querySelectorAll('details.rs-menu[open]').forEach(d => d.open = false); });
</script>
</body>
</html>
