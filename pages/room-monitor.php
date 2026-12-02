<?php
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'rooms'; 
$user_role = $_SESSION['user_role'] ?? 'admin';

// with no ?room= the page opens on the room list (active /
// out of service / archived) instead of dropping straight into a feed.
if (trim($_GET['room'] ?? '') === '') {
    include __DIR__ . '/partials/room-list.php';
    exit();
}

// Fetch all active production rooms from DB (excluding system DESK room)
$activeRooms = ms_camera_setup_rooms($monitorPdo);   // services/monitoring/db.php (adds camera_count)
$room_ids = array_column($activeRooms, 'room_id');

// Read detection_mode.json state
$dm_file = __DIR__ . '/../data/detection_mode.json';
$dm = [];
if (file_exists($dm_file)) {
    $dm = json_decode(file_get_contents($dm_file), true) ?: [];
}

$default_room = !empty($room_ids) ? $room_ids[0] : 'ROOM_1';
$room_id = strtoupper(trim($_GET['room'] ?? ''));
if (!$room_id || !in_array($room_id, $room_ids, true)) {
    // Unknown or out-of-service room: back to the list rather than silently
    // switching the detector to some other room.
    header('Location: room-monitor.php'); exit();
}

// Two-camera rooms: both feeds side by side, LEFT = camera 1, RIGHT = camera 2.
$camCount = 1;
foreach ($activeRooms as $ar) { if ($ar['room_id'] === $room_id) { $camCount = (int)$ar['camera_count'] === 2 ? 2 : 1; } }

// Auto-sync selected room to detection_mode.json so main.py immediately switches to it
if (($dm['room_id'] ?? '') !== $room_id) {
    $dm['room_id'] = $room_id;
    $dm['reset_paused'] = true;
    $dm['reset_rois'] = true;
    require_once __DIR__ . '/../auth/detector_state.php';
    $dm = detector_tag_signal($dm, 'reset', $room_id);
    $dm['updated_at'] = date('Y-m-d H:i:s');
    @file_put_contents($dm_file, json_encode($dm, JSON_PRETTY_PRINT));
}

// Selected room details
$selectedRoom = null;
foreach ($activeRooms as $ar) {
    if ($ar['room_id'] === $room_id) {
        $selectedRoom = $ar;
        break;
    }
}

$room_name      = $selectedRoom ? $selectedRoom['room_name'] : $room_id;
$baseline_count = $selectedRoom ? (int)$selectedRoom['baseline_count'] : 0;
$floor_level    = $selectedRoom ? ($selectedRoom['floor'] ?? 'Ground Floor') : 'Ground Floor';

$is_production = ($dm['mode'] ?? 'testing') === 'production';
$timer_mode    = $dm['timer_mode'] ?? 'testing_speed';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Room Cameras | <?= htmlspecialchars($room_id) ?> | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-monitor.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-list.css') ?>"/>
  
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    
    <?php /* Topbar: same pattern as Alerts (title + section); the room itself is in the page header. */ ?>
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div>
        <span class="topbar-title">Room Cameras</span>
        <span class="topbar-sub">Live view</span>
      </div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body rm-page">
      <nav class="rm-crumbs" aria-label="Breadcrumb">
        <a href="room-monitor.php"><i class="fa-solid fa-arrow-left"></i> All rooms</a>
        <span>/</span><span aria-current="page"><?= htmlspecialchars($room_id) ?></span>
      </nav>

      <?php /* Room header: identity + live status on the left, everyday controls on the right. */ ?>
      <section class="rm-head">
        <div class="rm-head-id">
          <h1 class="rm-head-name"><?= htmlspecialchars($room_name) ?></h1>
          <div class="rm-head-meta">
            <span class="rm-head-code"><?= htmlspecialchars($room_id) ?></span>
            <span><?= htmlspecialchars($floor_level) ?></span><span class="sep">·</span><span><?= $camCount === 2 ? '2 cameras' : '1 camera' ?></span>
          </div>
          <div class="rm-head-chips">
            <?php /* Detector heartbeat (not a hardcoded label): a crashed detector otherwise looks like a quiet room. */ ?>
            <span class="rm-chip" id="detectorPill" title="Checking detector..."><span class="live-dot" id="detectorDot"></span><span id="detectorLabel">Checking…</span></span>
            <?php /* Administrative pause (rooms.monitoring_status): a separate axis from connectivity; hidden unless paused. */ ?>
            <span class="rm-chip is-paused" id="monitoringPausedPill" style="display:none;"><i class="fa-solid fa-pause"></i><span id="monitoringPausedLabel">Monitoring paused</span></span>
          </div>
        </div>

        <div class="rm-head-tools">
          <?php if ($camCount === 2): ?>
          <label class="rm-view" title="Show both cameras, or one of them">
            <i class="fa-solid fa-table-columns"></i>
            <select id="camViewSelect" onchange="setCamView(this.value)" aria-label="Camera view">
              <option value="both">Both cameras</option>
              <option value="l">LEFT · CAM01</option>
              <option value="r">RIGHT · CAM02</option>
            </select>
          </label>
          <?php endif; ?>
          <?php /* Detector on/off: starts/stops main.py for this room (both cameras in a two-camera room). auth/detector_process.php. */ ?>
          <label class="rl-switch rm-det-switch" title="Start or stop this room's detector">
            <input type="checkbox" role="switch" id="detSwitch" onchange="setRoomDetector(this)" aria-label="Detector for this room"/>
            <span class="rl-track"><span class="rl-thumb"></span></span>
            <span class="rl-switch-txt">Detector <b id="detSwitchState">…</b></span>
          </label>
          <?php if ($user_role === 'admin'): ?>
          <a href="camera-setup.php?room=<?= urlencode($room_id) ?>" class="btn btn-sm rm-primary"><i class="fa-solid fa-sliders"></i> Calibrate</a>
          <?php endif; ?>
          <details class="rm-more">
            <summary class="btn btn-sm"><i class="fa-solid fa-ellipsis"></i> More</summary>
            <div class="rm-more-menu">
              <div class="rm-more-label">Advanced settings</div>
              <?php /* Detection mode: each option runs a different presence algorithm in main.py (picked up from detection_mode.json within ~1 s, no restart). */ ?>
              <?php $curPipeline = in_array($dm['pipeline'] ?? '', ['classical', 'yolo'], true) ? $dm['pipeline'] : 'gatekeeper'; ?>
<?php $methodNames = ['classical' => 'OpenCV only', 'gatekeeper' => 'OpenCV + MobileNetV2', 'yolo' => 'YOLOX-S (experimental)']; ?>
              <?php /* The method is one setting for every room's detector, so it is changed in Settings, not per room. */ ?>
              <div class="rm-field"><span>Detection method</span>
                <div class="rm-method"><b><?= htmlspecialchars($methodNames[$curPipeline]) ?></b>
                  <a href="settings.php#detection">Change in Settings <i class="fa-solid fa-arrow-right"></i></a></div>
              </div>
              <?php /* Equipment category: DISPLAY ONLY. Hides other ROI boxes on the video; every registered ROI keeps being monitored. */ ?>
              <div class="rm-field"><span>Show on video</span>
                <div class="rm-field-row">
                  <select id="categorySelect" onchange="selectCategory(this.value)" class="rm-select"><option value="All">All equipment</option></select>
                  <?php if ($user_role === 'admin'): ?>
                  <button class="btn btn-sm" type="button" onclick="openCategoryEditor()" title="Manage this room's equipment categories" aria-label="Equipment categories"><i class="fa-solid fa-tags"></i></button>
                  <?php endif; ?>
                </div>
              </div>
              <?php /* Testing speed (3 s / 6 s) vs production speed (30 min / 1 h) escalation timers. */ ?>
              <button class="btn btn-sm" id="btnSpeedToggle" type="button" onclick="toggleSpeedMode()">
                <i class="fa-solid fa-gauge-high"></i> <span id="speedToggleLabel"><?= $timer_mode==='production_speed' ? 'Timers: production (30 min / 1 h)' : 'Timers: testing (3 s / 6 s)' ?></span>
              </button>
              <div class="rm-more-sep"></div>
              <button class="btn btn-sm" id="btnDismissRecal" onclick="dismissRecalibrationAlert()" title="Dismiss mass deviation / false alarm pause">
                <i class="fa-solid fa-circle-xmark"></i> Dismiss Recalibration Alert
              </button>
              <button class="btn btn-sm" id="btnDismissAlerts" onclick="dismissAlerts()" title="Dismiss all active alert detections for this room">
                <i class="fa-solid fa-bell-slash"></i> Dismiss Alerts
              </button>
            </div>
          </details>
        </div>
      </section>

      <div class="rm-grid">
        <div class="rm-main-col">
        <?php /* Video first. Two-camera rooms: LEFT = camera 1, RIGHT = camera 2, each its own detector and full-screen button. */ ?>
        <section class="rm-feed-card">
          <div class="rm-feed-head">
            <h2 class="rm-sec-title"><i class="fa-solid fa-video"></i> Live CCTV</h2>
            <span id="prodModeBadge" class="rm-mode-badge"><?= $is_production ? 'Production mode' : 'Testing mode' ?></span>
            <button class="btn btn-sm rm-fs-all" onclick="toggleCamFullScreen()" title="Full screen (what is shown now)"><i class="fa-solid fa-expand"></i> Full screen</button>
          </div>

          <div class="rm-feeds<?= $camCount === 2 ? ' is-dual view-both' : '' ?>" id="camDual">
            <div class="rm-feed" id="camVideoBox">
              <div class="rm-feed-tools">
                <span class="rm-det-chip" id="detChip1" title="Detector for this camera">…</span>
                <?php if ($camCount === 2): ?><span class="rm-side is-l">CAM01 · LEFT</span><?php endif; ?>
                <button class="rm-fs" onclick="fullScreenFeed('camVideoBox')" title="Full screen this camera" aria-label="Full screen camera 1"><i class="fa-solid fa-expand"></i></button>
              </div>
            </div>
            <?php if ($camCount === 2): ?>
            <div class="rm-feed" id="camVideoBox2">
              <div class="rm-feed-tools">
                <span class="rm-det-chip" id="detChip2" title="Detector for this camera">…</span>
                <span class="rm-side is-r">CAM02 · RIGHT</span>
                <button class="rm-fs" onclick="fullScreenFeed('camVideoBox2')" title="Full screen this camera" aria-label="Full screen camera 2"><i class="fa-solid fa-expand"></i></button>
              </div>
            </div>
            <?php endif; ?>
          </div>
        </section>
          <?php /* Latest five events of this room (both cameras); the full history is on the room's Alerts page. */ ?>
          <section class="rm-recent">
            <div class="rm-recent-head">
              <h2 class="rm-sec-title">Recent detection activity</h2>
              <a class="rm-log-more" href="alerts.php?room=<?= urlencode($room_id) ?>&amp;tab=history">View full event history <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <div id="roomEventLogContainer"><div class="rm-log-empty">Loading…</div></div>
          </section>
        </div>

        <aside class="rm-side-col">
          <?php /* Room status: the four live figures as one list (filled by pollRoomStatus). */ ?>
          <section class="rm-panel">
            <h2 class="rm-sec-title">Room status</h2>
            <dl class="rm-status">
              <div><dt>Live equipment</dt><dd id="statLiveCount"><?= $liveCount ?? 0 ?></dd></div>
              <div><dt>Baseline zones</dt><dd id="statBaseline"><?= $baseline_count ?></dd></div>
              <div><dt>Active deviations</dt><dd id="statDeviation">0</dd></div>
              <div><dt>Overall</dt><dd><span class="rm-status-pill" id="statStatusBadge">Normal</span></dd></div>
            </dl>
          </section>

          <?php /* Stage tracker: same steps and thresholds; collapsed until something needs it. */ ?>
          <details class="rm-panel rm-stage" id="stagePanel">
            <summary><span class="rm-sec-title">Detection stages</span><span class="rm-stage-sum" id="stageSummary">No active deviation</span></summary>
            <div class="rm-stage-steps">
              <div id="stageStep1" class="rm-stage-step" style="opacity:0.5;">
                <span class="rm-stage-dot" style="background:var(--text-dim);"></span>
                <div><b>First detected</b><small id="stageTs1">No active deviation</small></div>
              </div>
              <div id="stageStep2" class="rm-stage-step" style="opacity:0.5;">
                <span class="rm-stage-dot" style="background:var(--warn);"></span>
                <div><b>Stage 1: Potentially lost</b><small id="stageTs2">Threshold: <?= $timer_mode==='production_speed' ? '30 mins' : '3 secs' ?></small></div>
              </div>
              <div id="stageStep3" class="rm-stage-step" style="opacity:0.5;">
                <span class="rm-stage-dot" style="background:var(--alert);"></span>
                <div><b>Stage 2: Confirmed missing</b><small id="stageTs3">Threshold: <?= $timer_mode==='production_speed' ? '1 hour' : '6 secs' ?></small></div>
              </div>
            </div>
          </details>
        </aside>
      </div>

    </div>
  </div>
</div>

<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
let currentRoomId = "<?= htmlspecialchars($room_id) ?>";
let currentTimerMode = "<?= htmlspecialchars($timer_mode) ?>";

async function pollRoomStatus() {
  try {
    const res = await spotitFetch(`../auth/get_room_status.php?room_id=${currentRoomId}`);
    if (res && res.success) {
      document.getElementById('statLiveCount').innerText = res.live_count;
      document.getElementById('statBaseline').innerText = res.baseline_count;
      document.getElementById('statDeviation').innerText = res.missing_count;
      
      // Overall: Paused (administrative pause) > Attention required (open deviation) > Normal.
      const paused = res.monitoring_status && res.monitoring_status !== 'active';
      const stBadge = document.getElementById('statStatusBadge');
      if (stBadge) {
        const tone = paused ? 'warn' : (res.status === 'NORMAL' ? 'ok' : 'alert');
        stBadge.innerText = paused ? (res.monitoring_status === 'calibrating' ? 'Calibrating' : 'Paused')
                                   : (res.status === 'NORMAL' ? 'Normal' : 'Attention required');
        stBadge.className = 'rm-status-pill tone-' + tone;
      }
      const devEl = document.getElementById('statDeviation');
      if (devEl) devEl.className = +res.missing_count > 0 ? 'is-hot' : '';

      // Phase 1B: administrative pause, shown only when it applies — kept
      // separate from the detectorPill's camera/detector connectivity.
      const pausedPill = document.getElementById('monitoringPausedPill');
      if (pausedPill) {
        pausedPill.style.display = paused ? '' : 'none';
        if (paused) {
          document.getElementById('monitoringPausedLabel').textContent =
            res.monitoring_status === 'calibrating' ? 'Calibrating' : 'Monitoring paused';
        }
      }

      // Refresh camera image element
      const feedImg = document.getElementById('camFeedImg');
      if (feedImg) {
        feedImg.src = `../uploads/snapshots/clean_${res.room_id}.jpg?t=${Date.now()}`;
      }

      // Update Stage Tracker
      const s1 = document.getElementById('stageStep1');
      const s2 = document.getElementById('stageStep2');
      const s3 = document.getElementById('stageStep3');
      const ts1 = document.getElementById('stageTs1');
      const ts2 = document.getElementById('stageTs2');
      const ts3 = document.getElementById('stageTs3');

      // Stage tracker opens by itself when it has something to show (once, so a
      // user who closes it is not fought every 2 s).
      const stagePanel = document.getElementById('stagePanel');
      const stageSum = document.getElementById('stageSummary');
      const needsStages = !!res.active_deviation || paused;
      if (stagePanel && needsStages && !stagePanel.dataset.autoOpened) { stagePanel.open = true; stagePanel.dataset.autoOpened = '1'; }
      if (stagePanel && !needsStages) delete stagePanel.dataset.autoOpened;
      if (stageSum) stageSum.textContent = res.active_deviation
        ? ({ potential: 'Stage 1: potentially lost', confirmed_missing: 'Stage 2: confirmed missing' }[res.active_deviation.status] || 'Deviation detected')
        : (paused ? 'Monitoring paused' : 'No active deviation');

      if (res.active_deviation) {
        const d = res.active_deviation;
        if (s1) s1.style.opacity = '1';
        if (ts1) ts1.innerText = `Flagged at ${d.detected_at}`;

        if (d.status === 'potential') {
          if (s2) s2.style.opacity = '1';
          if (ts2) ts2.innerText = `Stage 1 active (${d.object_zone})`;
        } else if (d.status === 'confirmed_missing') {
          if (s2) s2.style.opacity = '1';
          if (s3) s3.style.opacity = '1';
          if (ts3) ts3.innerText = `Stage 2 Escalated (${d.object_zone})`;
        }
      } else {
        if (s1) s1.style.opacity = '0.4';
        if (s2) s2.style.opacity = '0.4';
        if (s3) s3.style.opacity = '0.4';
        if (ts1) ts1.innerText = 'No active deviation';
        if (ts2) ts2.innerText = `Threshold: ${res.timer_mode === 'production_speed' ? '30 mins' : '3 secs'}`;
        if (ts3) ts3.innerText = `Threshold: ${res.timer_mode === 'production_speed' ? '1 hour' : '6 secs'}`;
      }

      // Event log (rendered from the same poll)
      if (Array.isArray(res.logs)) { roomLogs = res.logs; renderEventLog(); }
    }
  } catch (err) {
    console.warn("Polling room error:", err);
  }
}

async function switchRoom(newRoomId) {
  try {
    const res = await spotitFetch('../auth/toggle_detection_mode.php', {
      method: 'POST',
      body: new URLSearchParams({ room_id: newRoomId })
    });
    if (res && res.success) {
      window.location.href = `room-monitor.php?room=${newRoomId}`;
    }
  } catch (err) {
    showToast('error', 'Failed to switch room');
  }
}

async function toggleSpeedMode() {
  const newSpeed = (currentTimerMode === 'production_speed') ? 'testing_speed' : 'production_speed';
  try {
    const res = await spotitFetch('../auth/toggle_detection_mode.php', {
      method: 'POST',
      body: new URLSearchParams({ timer_mode: newSpeed })
    });
    if (res && res.success) {
      showToast('success', `Timers set to ${newSpeed === 'production_speed' ? 'production (30 min / 1 h)' : 'testing (3 s / 6 s)'}`);
      setTimeout(() => location.reload(), 600);
    }
  } catch (err) {
    showToast('error', 'Failed to toggle speed mode');
  }
}

async function captureBaseline() {
  try {
    const res = await spotitFetch('../auth/capture_frame.php', {
      method: 'POST',
      body: new URLSearchParams({ room_id: currentRoomId })
    });
    if (res && res.success) {
      showToast('success', 'Fresh baseline snapshot captured!');
      setTimeout(() => location.reload(), 800);
    } else {
      showToast('error', res?.message || 'Failed to capture baseline');
    }
  } catch (err) {
    showToast('error', 'Network error capturing baseline');
  }
}

async function dismissRecalibrationAlert() {
  if (!(await spotitConfirm(`Monitoring of ${currentRoomId} resumes with the current baseline.`, { title: 'Dismiss the mass-deviation alert?', ok: 'Dismiss and resume' }))) return;
  const btn = document.getElementById('btnDismissRecal');
  const restore = () => { if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-circle-xmark"></i> Dismiss Recalibration Alert'; } };
  if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Unpausing...'; }
  let reloading = false;
  try {
    const fd = new FormData();
    fd.append('room_id', currentRoomId);
    const res = await spotitFetch('../auth/reset_recalibration.php', { method: 'POST', body: fd });
    if (res && res.success) {
      reloading = true;
      safeToast('success', res.message || 'Recalibration alert dismissed!');
      setTimeout(() => location.reload(), 800);
    } else {
      safeToast('error', (res && res.message) || 'Failed to dismiss.');
    }
  } catch (e) {
    safeToast('error', 'Network error.');
  } finally {
    if (!reloading) restore();
  }
}

// Never let a missing helper leave a button spinning forever: toast failures must
// not escape, and the button is restored in finally so it resets on every path.
// (If showToast is missing it would throw inside a catch block and skip the restore line.)
function safeToast(type, msg) {
  try { showToast(type, msg); } catch (_) { console.warn('[toast]', type, msg); }
}

async function dismissAlerts() {
  if (!(await spotitConfirm(`Every open alert in ${currentRoomId} is marked as recovered.`, { title: 'Dismiss all active alerts?', ok: 'Dismiss alerts', danger: true }))) return;
  const btn = document.getElementById('btnDismissAlerts');
  const restore = () => { if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-bell-slash"></i> Dismiss Alerts'; } };
  if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Clearing...'; }
  let reloading = false;
  try {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    const res = await spotitFetch('../auth/dismiss_alerts.php', {
      method: 'POST',
      body: new URLSearchParams({ room_id: currentRoomId }),
      signal: controller.signal
    });
    clearTimeout(timeout);
    if (res && res.success) {
      reloading = true;
      safeToast('success', res.message || 'Alerts dismissed!');
      setTimeout(() => location.reload(), 800);
    } else {
      safeToast('error', (res && res.message) || 'Failed to dismiss alerts.');
    }
  } catch (e) {
    safeToast('error', e.name === 'AbortError' ? 'Request timed out after 8s.' : 'Network error.');
  } finally {
    if (!reloading) restore();
  }
}

async function switchRoom(newRoomId) {
  try {
    const fd = new FormData();
    fd.append('room_id', newRoomId);
    await spotitFetch('../auth/toggle_detection_mode.php', { method: 'POST', body: fd });
    window.location.href = `room-monitor.php?room=${newRoomId}`;
  } catch (err) {
    window.location.href = `room-monitor.php?room=${newRoomId}`;
  }
}

function toggleCamFullScreen() {
  const box = document.getElementById('camDual');
  if (!box) return;
  if (!document.fullscreenElement) box.requestFullscreen(); else document.exitFullscreen();
}

// One camera tile on its own, full screen.
function fullScreenFeed(id) {
  const box = document.getElementById(id);
  if (!box) return;
  if (document.fullscreenElement === box) document.exitFullscreen(); else box.requestFullscreen();
}

// Two-camera rooms: both side by side, or one of them large. Display only —
// both detectors keep running whatever is shown. Remembered per room.
function setCamView(v) {
  const wrap = document.getElementById('camDual');
  if (!wrap || !wrap.classList.contains('is-dual')) return;
  if (!['both', 'l', 'r'].includes(v)) v = 'both';
  wrap.classList.remove('view-both', 'view-l', 'view-r');
  wrap.classList.add('view-' + v);
  const sel = document.getElementById('camViewSelect');
  if (sel) sel.value = v;
  try { localStorage.setItem('spotit_camview_' + currentRoomId, v); } catch (e) {}
}
</script>
<script src="<?= spotit_asset('js/stream-viewer.js') ?>"></script>
<script>
// ── Detector health ─────────────────────────────────────────────────────────
// main.py posts a heartbeat every 10s; the server calls it offline after 30s.
// Shows FPS as well as up/down, because a detector crawling at 2 fps is a real
// fault that a binary badge would hide.
// ── Detection mode selector ─────────────────────────────────────────────────
// Writes `pipeline` to detection_mode.json via the existing endpoint; main.py
// switches algorithms on its next poll and resets its confirmation timers, so a
// verdict from one mode never confirms an event under another.
// ── Room-specific equipment categories (display only) ────────────────────────
let roomCategories = [];

async function loadRoomCategories() {
  const sel = document.getElementById('categorySelect');
  let d = null;
  try { d = await (await fetch(`../auth/room_categories.php?room_id=${encodeURIComponent(currentRoomId)}`, { cache: 'no-store' })).json(); } catch (e) {}
  if (!d || !d.success) { sel.title = 'Categories unavailable'; return; }
  roomCategories = d.categories;
  sel.innerHTML = `<option value="All">Show: All equipment (${d.roi_total})</option>`
    + d.categories.map(c => `<option value="${c.name.replace(/"/g, '&quot;')}">Show: ${c.name} (${c.roi_count})</option>`).join('');
  sel.value = d.categories.some(c => c.name === d.selected) ? d.selected : 'All';
  sel.title = (d.uncategorised.length ? `Not in any category: ${d.uncategorised.join(', ')}. ` : '')
    + 'Display only — every registered item is still monitored.';
}

async function selectCategory(name) {
  let res = null;
  try {
    const r = await fetch('../auth/room_categories.php', {
      method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ action: 'select', room_id: currentRoomId, name }),
    });
    res = await r.json().catch(() => null);
  } catch (e) {}
  if (res && res.success) {
    showToast('success', name === 'All' ? 'Showing all equipment.'
      : `Showing ${name} only — all other equipment is still being monitored.`);
  } else {
    showToast('error', (res && res.message) || 'Could not change the category filter.');
    loadRoomCategories();
  }
}

// Category editor (admin): a modal listing this room's SAVED ROIs with a category
// picker each, plus the category names/keywords. Assignments are stored in
// room_categories.json — the ROI/calibration files are never written here.
let catEditorRois = [];
let catEditorCats = [];

async function openCategoryEditor() {
  let d = null;
  try { d = await (await fetch(`../auth/room_categories.php?room_id=${encodeURIComponent(currentRoomId)}`, { cache: 'no-store' })).json(); } catch (e) {}
  if (!d || !d.success) { showToast('error', "Could not load this room's categories."); return; }
  catEditorCats = d.categories.map(c => ({ name: c.name, keywords: c.keywords.slice() }));
  catEditorRois = d.rois.map(r => ({ label: r.label, category: r.category, via: r.via }));
  document.getElementById('catEditorRoom').textContent = currentRoomId;
  renderCategoryEditor();
  openModal('categoryModal');
}

function renderCategoryEditor() {
  const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  const catList = document.getElementById('catEditorCats');
  catList.innerHTML = catEditorCats.map((c, i) => `
    <div class="cat-row" data-i="${i}" style="display:grid;grid-template-columns:1fr 1.4fr auto;gap:8px;align-items:center;margin-bottom:8px;">
      <input class="form-control cat-name" value="${esc(c.name)}" placeholder="Category name" maxlength="40" oninput="catEditorCats[${i}].name=this.value;renderCategoryRois()">
      <input class="form-control cat-kw" value="${esc(c.keywords.join(', '))}" placeholder="label keywords, comma-separated" oninput="catEditorCats[${i}].keywords=this.value.split(',').map(k=>k.trim()).filter(Boolean);renderCategoryRois()">
      <button class="btn btn-sm" type="button" title="Remove category" onclick="catEditorCats.splice(${i},1);renderCategoryEditor()"><i class="fa-solid fa-xmark"></i></button>
    </div>`).join('') || '<div style="font-size:.78rem;color:var(--text-dim);">No categories yet — add one below.</div>';
  renderCategoryRois();
}

function renderCategoryRois() {
  const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  const names = catEditorCats.map(c => c.name.trim()).filter(Boolean);
  const kwMatch = label => { const low = label.toLowerCase(); const c = catEditorCats.find(c => c.keywords.some(k => k && low.includes(k.toLowerCase()))); return c ? c.name : null; };
  const body = document.getElementById('catEditorRois');
  if (!catEditorRois.length) {
    body.innerHTML = '<tr><td colspan="3" style="color:var(--text-dim);font-size:.78rem;padding:10px;">This room has no saved ROIs yet. Register items in Camera Setup first.</td></tr>';
    return;
  }
  body.innerHTML = catEditorRois.map((r, i) => {
    const auto = kwMatch(r.label);
    const assigned = r.via === 'assigned' && names.includes(r.category) ? r.category : '';
    const opts = ['<option value="">' + (auto ? `Auto: ${esc(auto)} (by keyword)` : '— none —') + '</option>']
      .concat(names.map(n => `<option value="${esc(n)}" ${assigned === n ? 'selected' : ''}>${esc(n)}</option>`)).join('');
    return `<tr>
      <td style="font-family:var(--font-mono);font-size:.8rem;padding:6px 8px;">${esc(r.label)}</td>
      <td style="padding:6px 8px;"><select class="form-control roi-cat" data-label="${esc(r.label)}" onchange="catEditorRois[${i}].category=this.value||null;catEditorRois[${i}].via=this.value?'assigned':null;renderCategoryRois()" style="padding:5px 8px;font-size:.78rem;">${opts}</select></td>
      <td style="padding:6px 8px;font-size:.72rem;color:var(--text-dim);">${assigned ? 'assigned' : (auto ? 'keyword' : '<span style="color:var(--warn);">not in any category</span>')}</td>
    </tr>`;
  }).join('');
}

function addCategoryRow() {
  catEditorCats.push({ name: '', keywords: [] });
  renderCategoryEditor();
  const inputs = document.querySelectorAll('#catEditorCats .cat-name');
  if (inputs.length) inputs[inputs.length - 1].focus();
}

async function saveCategoryEditor() {
  const cats = catEditorCats.map(c => ({ name: c.name.trim(), keywords: c.keywords })).filter(c => c.name);
  if (cats.length > 12) { showToast('error', 'At most 12 categories per room.'); return; }
  const names = cats.map(c => c.name.toLowerCase());
  if (new Set(names).size !== names.length) { showToast('error', 'Category names must be unique.'); return; }
  const assignments = {};
  document.querySelectorAll('#catEditorRois .roi-cat').forEach(sel => { if (sel.value) assignments[sel.dataset.label] = sel.value; });
  const btn = document.getElementById('catEditorSave'); btn.disabled = true;
  let res = null;
  try {
    const r = await fetch('../auth/room_categories.php', {
      method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ action: 'save', room_id: currentRoomId, categories: JSON.stringify(cats), assignments: JSON.stringify(assignments) }),
    });
    res = await r.json().catch(() => null);
  } catch (e) {}
  btn.disabled = false;
  if (res && res.success) {
    showToast('success', `Saved ${res.categories.length} categories and ${Object.keys(res.assignments).length} assignments for ${currentRoomId}.`);
    closeModal('categoryModal');
    loadRoomCategories();
  } else {
    showToast('error', (res && res.message) || 'Could not save categories.');
  }
}


// ── Room Event Log (both cameras, one history) ───────────────────────────────
const CAM_COUNT = <?= (int)$camCount ?>;
// Escapes text before it is put into the event list's HTML.
function escapeHtml(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
let roomLogs = [];
const STATUS_TXT = { pending: 'Missing', potential: 'Potentially lost', confirmed_missing: 'Confirmed missing',
                     recovered: 'Recovered', dismissed: 'Dismissed' };
function renderEventLog() {
  const box = document.getElementById('roomEventLogContainer');
  if (!box) return;
  const rows = roomLogs.slice(0, 5);
  if (!rows.length) { box.innerHTML = '<div class="rm-log-empty">No events recorded for this room yet.</div>'; return; }
  box.innerHTML = '<ul class="rm-recent-list">' + rows.map(l => {
    const tone = l.status === 'confirmed_missing' || l.status === 'pending' ? 'alert' : l.status === 'potential' ? 'warn' : l.status === 'recovered' ? 'ok' : 'muted';
    const cam = CAM_COUNT === 2
      ? `<span class="rm-log-cam is-${+l.camera_no === 2 ? 'r' : 'l'}">${+l.camera_no === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT'}</span>`
      : '<span class="rm-log-cam">CAM01</span>';
    return `<li>${cam}<code>${escapeHtml(l.object_zone || l.object_type || '—')}</code>
        <span class="rm-log-state tone-${tone}"><span class="dot"></span>${escapeHtml(STATUS_TXT[l.status] || l.status)}</span>
        <time>${escapeHtml(l.detected_at)}</time></li>`;
  }).join('') + '</ul>';
}

// ── Detector switch ─────────────────────────────────────────────────────────
let detBusy = false;
function paintDetSwitch(st) {
  const box = document.getElementById('detSwitch'), lbl = document.getElementById('detSwitchState');
  if (!box || !st) return;
  if (!detBusy) box.checked = st.running;
  box.disabled = detBusy || !st.can_launch;
  box.closest('label').title = st.can_launch ? "Start or stop this room's detector" : 'Runs as a service on the lab PC';
  const outside = (st.cameras || []).some(c => c.outside);
  lbl.textContent = st.online ? (st.all_online ? 'Online' : 'Partly online') : (st.running ? 'Starting…' : 'Off');
  if (outside) lbl.textContent += ' (outside)';
  // One chip per camera tile: each camera runs its own detector.
  (st.cameras || []).forEach(c => {
    const chip = document.getElementById('detChip' + c.camera);
    if (!chip) return;
    const txt = { online: 'Detector on', starting: 'Starting…', offline: 'Detector off' }[c.state] || c.state;
    chip.className = 'rm-det-chip is-' + c.state;
    chip.textContent = txt + (c.state === 'online' && c.fps ? ' · ' + Number(c.fps).toFixed(1) + ' fps' : '');
    chip.title = (c.outside ? 'Started outside the website. ' : '') + 'Detector for ' + (c.camera === 2 ? 'camera 2 (RIGHT)' : 'camera 1' + (CAM_COUNT === 2 ? ' (LEFT)' : ''));
  });
}
async function refreshDetSwitch() {
  const r = await spotitFetch('../auth/detector_process.php?room_id=' + encodeURIComponent(currentRoomId));
  if (r && r.status) paintDetSwitch(r.status);
}
async function setRoomDetector(box) {
  const want = box.checked;
  if (!want && !(await spotitConfirm('The room is not watched until it is switched on again.', { title: `Stop the detector for ${currentRoomId}?`, ok: 'Stop detector', danger: true }))) { box.checked = true; return; }
  if (want) {
    const cams = <?= $camCount === 2 ? "'Both cameras (LEFT + RIGHT)'" : "'The camera'" ?>;
    if (!(await spotitConfirm(`${cams} start${cams === 'Both cameras (LEFT + RIGHT)' ? '' : 's'} watching the room. The live video appears in about 10–30 seconds.`, { title: `Start the detector for ${currentRoomId}?`, ok: 'Start detector' }))) { box.checked = false; return; }
  }
  detBusy = true; box.disabled = true;
  document.getElementById('detSwitchState').textContent = want ? 'Starting…' : 'Stopping…';
  const fd = new FormData();
  fd.append('room_id', currentRoomId); fd.append('action', want ? 'start' : 'stop'); fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/detector_process.php', { method: 'POST', body: fd });
  detBusy = false;
  if (r && r.success) showToast('success', r.message); else showToast('error', (r && r.message) || 'Could not change the detector.');
  if (r && r.status) paintDetSwitch(r.status); else { box.checked = !want; box.disabled = false; }
  pollDetectorHealth();
}

async function pollDetectorHealth() {
  const pill  = document.getElementById('detectorPill');
  const dot   = document.getElementById('detectorDot');
  const label = document.getElementById('detectorLabel');
  if (!pill) return;
  try {
    const res = await fetch(
      `../auth/detector_heartbeat.php?room_id=${encodeURIComponent(currentRoomId)}`,
      { cache: 'no-store' }
    );
    const data = await res.json();
    // Phase 1B: spotitConnectivityLabel() (assets/js/spotit.js) is the one
    // shared reading of this health object — every page's badge agrees.
    const l = spotitConnectivityLabel(data && data.health);
    dot.style.background = l.color;
    label.textContent = l.text ? l.text.charAt(0) + l.text.slice(1).toLowerCase() : '';
    pill.style.opacity = '1';
    pill.title = l.title;
  } catch (e) {
    // Leave the badge as-is: a failed poll means OUR connection is unhappy,
    // which says nothing about whether the detector is running.
  }
}

document.addEventListener('DOMContentLoaded', () => {
  pollRoomStatus();
  setInterval(pollRoomStatus, 2000);
  pollDetectorHealth();
  setInterval(pollDetectorHealth, 5000);
  refreshDetSwitch();
  setInterval(() => { if (!document.hidden && !detBusy) refreshDetSwitch(); }, 8000);
  loadRoomCategories();
  try { setCamView(localStorage.getItem('spotit_camview_' + currentRoomId) || 'both'); } catch (e) {}
  initLiveFrameStream('camVideoBox', currentRoomId);
  // Camera 2 runs its own detector, keyed "<ROOM>_CAM02" (same viewer, same states).
  if (document.getElementById('camVideoBox2')) initLiveFrameStream('camVideoBox2', currentRoomId + '_CAM02');
});

// Stop polling while the tab is hidden. With a 2s interval and several staff
// leaving dashboards open all day, background tabs are a meaningful share of
// total requests against shared hosting.
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) { pollRoomStatus(); pollDetectorHealth(); }
});
</script>
<?php /* Equipment category editor (admin). Display-only categories; ROI files untouched. */ ?>
<div class="modal-overlay" id="categoryModal" onclick="if(event.target===this)closeModal('categoryModal')">
  <div class="modal-box" style="max-width:720px;">
    <div class="modal-head">
      <div class="modal-title"><i class="fa-solid fa-tags"></i> Equipment categories — <span id="catEditorRoom"></span></div>
      <div class="modal-close" onclick="closeModal('categoryModal')"><i class="fa-solid fa-xmark"></i></div>
    </div>
    <div class="modal-body" style="max-height:70vh;overflow:auto;">
      <p style="font-size:.78rem;color:var(--text-muted);margin:0 0 12px;">
        Categories only change what the <b>Show:</b> dropdown hides on the video. Every registered item stays monitored.
        An ROI without an assignment follows the keywords (e.g. <code>pc, cpu, tower</code> matches <code>pc_unit3</code>).
      </p>
      <div style="font-family:var(--font-display);font-size:.72rem;font-weight:700;letter-spacing: .03em;text-transform:uppercase;color:var(--text-dim);margin-bottom:6px;">Categories</div>
      <div id="catEditorCats"></div>
      <button class="btn btn-sm" type="button" onclick="addCategoryRow()" style="margin:2px 0 16px;"><i class="fa-solid fa-plus"></i> Add category</button>
      <div style="font-family:var(--font-display);font-size:.72rem;font-weight:700;letter-spacing: .03em;text-transform:uppercase;color:var(--text-dim);margin-bottom:6px;">Saved ROIs in this room</div>
      <table style="width:100%;border-collapse:collapse;">
        <thead><tr style="font-size:.7rem;color:var(--text-dim);text-align:left;"><th style="padding:4px 8px;">ROI label</th><th style="padding:4px 8px;">Category</th><th style="padding:4px 8px;">Source</th></tr></thead>
        <tbody id="catEditorRois"></tbody>
      </table>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px;">
        <button class="btn btn-sm" type="button" onclick="closeModal('categoryModal')">Cancel</button>
        <button class="btn btn-primary btn-sm" type="button" id="catEditorSave" onclick="saveCategoryEditor()"><i class="fa-solid fa-floppy-disk"></i> Save categories</button>
      </div>
    </div>
  </div>
</div>
</body>
</html>
