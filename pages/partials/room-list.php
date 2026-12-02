<?php
/**
 * S.P.O.T.-IT — Room Cameras: room list
 * Included by pages/room-monitor.php when no ?room= is given, then exits.
 * Also used by pages/camera-setup.php: set $rlMode = 'setup'
 * before including, and the cards open Camera Setup instead of the live feed.
 * Opening this list does NOT switch the detector to any room: that only
 * happens when a room is picked (room-monitor.php?room=X writes
 * data/detection_mode.json), exactly as before.
 *
 * Online   = in service and its detector is reporting in (heartbeat fresh)
 * Offline  = in service with the detector not running (switch it on from the card),
 *            then, below them, rooms out of service (rooms.is_enabled = 0: camera
 *            address released, detector cannot run) with "Put back in service"
 *            (toggle_room_enabled.php). The card says which.
 * Archived = soft-deleted rooms (rooms.is_active = 0); kept for their history
 *
 * The Detector switch starts/stops main.py for the room (both cameras in a
 * two-camera room): auth/detector_process.php, rules in auth/detector_launcher.php.
 */
require_once __DIR__ . '/../../auth/detector_launcher.php';
$all     = ms_rooms_for_list($monitorPdo);
$alerts  = ms_open_alert_counts_by_room($monitorPdo);
$groups  = ['online' => [], 'offline' => [], 'archived' => []];
$outOfService = [];
$status  = [];
foreach ($all as $r) {
    if (!$r['is_active'])  { $groups['archived'][] = $r; continue; }
    if (!$r['is_enabled']) { $outOfService[] = $r; continue; }
    $status[$r['room_id']] = detector_room_status($r['room_id'], (int)$r['camera_count'] === 2 ? 2 : 1);
    $groups[$status[$r['room_id']]['online'] ? 'online' : 'offline'][] = $r;
}
// Out-of-service rooms are listed in the Offline tab, after the rooms in service.
$groups['offline'] = array_merge($groups['offline'], $outOfService);
$view = $_GET['show'] ?? '';
if ($view === 'inactive') $view = 'offline';   // old "Out of service" tab links
if (!isset($groups[$view])) {
    // Default (and old ?show=active links): Online if anything is running, else Offline.
    $view = ($groups['online'] || !$groups['offline']) ? 'online' : 'offline';
}
$canLaunch = detector_can_launch();
$tabs = [
    'online'   => ['Online', 'fa-circle-dot', 'No room has its detector running.'],
    'offline'  => ['Offline', 'fa-circle-pause', 'Every room in service has its detector running.'],
    'archived' => ['Archived', 'fa-box-archive', 'No archived rooms.'],
];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// Which page the cards open (Room Cameras by default, Camera Setup when $rlMode = 'setup').
$rlSetup  = ($rlMode ?? '') === 'setup';
$rlTarget = $rlSetup ? 'camera-setup.php' : 'room-monitor.php';
$rlTitle  = $rlSetup ? 'Camera Setup' : 'Room Cameras';
$rlGo     = $rlSetup ? 'Set up cameras' : 'Open live feed';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title><?= $rlTitle ?> | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-list.css') ?>"/>
  
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title"><?= $rlTitle ?></span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rl-page">
      <?php if (!$rlSetup): ?>
      <div class="pg-bar">
        <p>Switch a room's detector on to start watching it. Rooms move between <b>Online</b> and <b>Offline</b> by themselves as their detector reports in.</p>
        <div class="pg-actions"><a href="room-setup.php" class="btn btn-sm"><i class="fa-solid fa-plus"></i> New room</a></div>
      </div>
      <?php endif; ?>

      <div class="seg-tabs rl-tabs" role="tablist">
        <?php foreach ($tabs as $k => [$lbl, $ic]): ?>
          <a class="seg-tab rl-tab-<?= $k ?><?= $view === $k ? ' active' : '' ?>" href="?show=<?= $k ?>"><i class="fa-solid <?= $ic ?>"></i> <?= $lbl ?> <span class="count"><?= count($groups[$k]) ?></span></a>
        <?php endforeach; ?>
      </div>

      <?php if (!$canLaunch && in_array($view, ['online', 'offline'], true)): ?>
        <p class="rl-note"><i class="fa-solid fa-circle-info"></i> On the hosted site the detector runs as a service on the lab PC, so it is switched on and off there.</p>
      <?php endif; ?>

      <?php if (!$groups[$view]): ?>
        <div class="empty-state rl-empty"><i class="fa-solid fa-door-closed"></i>
          <p><?= $tabs[$view][2] ?></p>
          <?php if ($view === 'online' && $groups['offline']): ?>
            <a class="rl-new" href="?show=offline"><i class="fa-solid fa-circle-pause"></i> See offline rooms</a>
          <?php elseif ($view === 'online' || $view === 'offline'): ?>
            <a class="rl-new" href="room-setup.php"><i class="fa-solid fa-plus"></i> Set up a room</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="rl-grid">
        <?php foreach ($groups[$view] as $r):
          $rid   = $r['room_id'];
          $two   = (int)$r['camera_count'] === 2;
          $inSvc = $view !== 'archived' && (int)$r['is_enabled'] === 1;
          $open  = (int)($alerts[$rid] ?? 0);
          $ds    = $status[$rid] ?? null;
          $conn  = $view === 'online' ? ms_room_connectivity_status($rid, $r['monitoring_status']) : null;
          if (!$inSvc)                 { $tone = 'muted'; $label = $view === 'archived' ? 'Archived' : 'Out of service'; }
          elseif ($view === 'offline') { $tone = 'muted'; $label = 'Inactive'; }
          elseif ($open)               { $tone = 'alert'; $label = $open . ' open alert' . ($open > 1 ? 's' : ''); }
          elseif ($conn && $conn['severity'] !== 'ok') { $tone = $conn['severity'] === 'alert' ? 'alert' : 'warn'; $label = $conn['label']; }
          else                         { $tone = 'ok'; $label = 'Watching'; }
          $camTxt = $two ? '2' : ($r['camera_ip'] ? '1' : 'None');
          $detTxt = '';
          if ($ds) {
              $up = count(array_filter($ds['cameras'], fn($c) => $c['state'] === 'online'));
              $detTxt = $ds['online'] ? ($up < count($ds['cameras']) ? $up . ' of ' . count($ds['cameras']) . ' online' : 'Online')
                                      : ($ds['running'] ? 'Starting…' : 'Off');
          } ?>
        <div class="rl-card tone-<?= $tone ?>" data-room="<?= $e($rid) ?>" data-cams="<?= $two ? 2 : 1 ?>">
          <div class="rl-card-top">
            <span class="rl-code"><?= $e($rid) ?></span>
            <span class="status-pill tone-<?= $tone ?>"><span class="dot"></span><?= $e($label) ?></span>
          </div>
          <?php if ($inSvc): ?>
            <a class="rl-name rl-name-link" href="<?= $rlTarget ?>?room=<?= urlencode($rid) ?>"><?= $e($r['room_name']) ?></a>
          <?php else: ?>
            <div class="rl-name"><?= $e($r['room_name']) ?></div>
          <?php endif; ?>
          <dl class="rl-facts">
            <div><dt>Floor</dt><dd title="<?= $e($r['floor'] ?: '') ?>"><?= $e(ms_parse_room_code($rid)['floor_short'] ?? ($r['floor'] ?: '—')) ?></dd></div>
            <div><dt>Items watched</dt><dd><?= (int)$r['baseline_count'] ?></dd></div>
            <div><dt>Cameras</dt><dd><?= $e($camTxt) ?></dd></div>
          </dl>
          <?php if ($inSvc && $ds): ?>
            <div class="rl-foot">
              <a class="rl-go" href="<?= $rlTarget ?>?room=<?= urlencode($rid) ?>"><?= $rlGo ?> <i class="fa-solid fa-arrow-right"></i></a>
              <label class="rl-switch rl-det<?= $canLaunch ? '' : ' is-locked' ?>" title="<?= $canLaunch ? 'Start or stop this room&#39;s detector' : 'Runs as a service on the lab PC' ?>">
                <span class="rl-switch-txt">Detector <b class="rl-det-state"><?= $detTxt ?></b></span>
                <input type="checkbox" role="switch" <?= $ds['running'] ? 'checked' : '' ?> <?= $canLaunch ? '' : 'disabled' ?>
                       onchange="setDetector('<?= $e($rid) ?>', this)" aria-label="Detector for <?= $e($rid) ?>"/>
                <span class="rl-track"><span class="rl-thumb"></span></span>
              </label>
            </div>
          <?php elseif ($view === 'offline'): ?>
            <button class="btn-claim is-primary" onclick="setEnabled('<?= $e($rid) ?>', 1)"><i class="fa-solid fa-power-off"></i> Put back in service</button>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>
<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const RL_VIEW = '<?= $view ?>';

async function setEnabled(roomId, enabled) {
  const fd = new FormData();
  fd.append('room_id', roomId); fd.append('enabled', enabled); fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/toggle_room_enabled.php', { method: 'POST', body: fd });
  if (r && r.success) { showToast('success', 'Room is back in service.'); setTimeout(() => location.href = '?show=offline', 700); }
  else showToast('error', (r && r.message) || 'Could not change the room.');
}

// Detector switch. Starting takes a few seconds (the server waits to make sure
// main.py did not stop on start-up), so the switch is locked meanwhile.
async function setDetector(roomId, box) {
  const card = box.closest('.rl-card');
  const want = box.checked;
  if (!want && !(await spotitConfirm('The room is not watched until it is switched on again.', { title: `Stop the detector for ${roomId}?`, ok: 'Stop detector', danger: true }))) { box.checked = true; return; }
  if (want) {
    const cams = card.dataset.cams === '2' ? 'Both cameras (LEFT + RIGHT)' : 'The camera';
    if (!(await spotitConfirm(`${cams} start${cams === 'Both cameras (LEFT + RIGHT)' ? '' : 's'} watching the room. The live video appears in about 10–30 seconds.`, { title: `Start the detector for ${roomId}?`, ok: 'Start detector' }))) { box.checked = false; return; }
  }
  box.disabled = true; card.classList.add('is-busy');
  card.querySelector('.rl-det-state').textContent = want ? 'Starting…' : 'Stopping…';
  const fd = new FormData();
  fd.append('room_id', roomId); fd.append('action', want ? 'start' : 'stop'); fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/detector_process.php', { method: 'POST', body: fd });
  card.classList.remove('is-busy'); box.disabled = false;
  if (r && r.success) showToast('success', r.message);
  else showToast('error', (r && r.message) || 'Could not change the detector.');
  if (r && r.status) paintStatus(card, r.status); else box.checked = !want;
}

function paintStatus(card, st) {
  const box = card.querySelector('.rl-switch input');
  if (box && !box.disabled) box.checked = st.running;
  const lbl = card.querySelector('.rl-det-state');
  if (lbl) {
    // A two-camera room with only one detector up says so, since the card shows no per-camera chips.
    const cams = st.cameras || [], up = cams.filter(c => c.state === 'online').length;
    lbl.textContent = st.online ? (up < cams.length ? `${up} of ${cams.length} online` : 'Online') : (st.running ? 'Starting…' : 'Off');
  }
  // A room that no longer belongs on this tab moves there on the next reload;
  // mark it so the tab does not look wrong meanwhile.
  const moving = (RL_VIEW === 'online' && !st.running) || (RL_VIEW === 'offline' && st.online);
  card.classList.toggle('is-moving', moving);
  const hint = card.querySelector('.rl-moving');
  if (moving && !hint) card.insertAdjacentHTML('beforeend', `<a class="rl-moving" href="?show=${st.online ? 'online' : 'offline'}">Now ${st.online ? 'online' : 'offline'} — refresh</a>`);
  if (!moving && hint) hint.remove();
}

// Keep the dots honest while the page is open: a detector can come up or stop on its own.
setInterval(async () => {
  if (document.hidden) return;
  for (const card of document.querySelectorAll('.rl-card[data-room]')) {
    if (!card.querySelector('.rl-switch') || card.classList.contains('is-busy')) continue;
    const r = await spotitFetch('../auth/detector_process.php?room_id=' + encodeURIComponent(card.dataset.room));
    if (r && r.status) paintStatus(card, r.status);
  }
}, 8000);
</script>
</body>
</html>
