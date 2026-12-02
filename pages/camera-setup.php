<?php
/**
 * S.P.O.T.-IT — Camera Setup
 * pages/camera-setup.php · styles: assets/css/pages/camera-setup.css
 *
 * Per camera: capture the baseline photo and register the zones the detector
 * watches (auto-detect or draw). No ?room= -> the room list (partials/room-list.php).
 * Two-camera rooms: camera 1 = LEFT (yellow boxes, labels L_), camera 2 = RIGHT
 * (red boxes, labels R_); every action below works on the chosen camera only.
 *   capture_frame.php (baseline) · save_rois.php (zones) · reset_room_state.php
 *   (clear this camera's zones, history kept) · suggest_rois.php (auto-detect)
 * Each action is logged to monitoring_logs. No SQL here.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();   // students get the "authorized personnel only" page

$active_page = 'camerasetup';
$user_role   = 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$prodRooms = ms_camera_setup_rooms($monitorPdo);

// No ?room= -> the room list first, same as Room Cameras (opening it writes nothing).
$selectedRoomId = strtoupper(trim($_GET['room'] ?? ''));
if ($selectedRoomId === '') {
    $rlMode = 'setup';
    include __DIR__ . '/partials/room-list.php';
    exit();
}
$selectedRoom = null;
foreach ($prodRooms as $r) if ($r['room_id'] === $selectedRoomId) $selectedRoom = $r;

require_once __DIR__ . '/../auth/detector_state.php';
$camCount  = (int)($selectedRoom['camera_count'] ?? 1) === 2 ? 2 : 1;
$cameraNo  = ($camCount === 2 && (int)($_GET['camera'] ?? 1) === 2) ? 2 : 1;
$cameraKey = detector_key($selectedRoomId, $cameraNo);
$side      = $camCount === 2 ? ($cameraNo === 2 ? 'RIGHT' : 'LEFT') : '';

// Both cameras at a glance (two-camera rooms): detector, baseline, zones.
$zoneCounts = ms_zone_counts($monitorPdo, $selectedRoomId);
$camInfo = [];
foreach ($camCount === 2 ? [1, 2] : [1] as $cn) {
    $k = detector_key($selectedRoomId, $cn);
    $camInfo[$cn] = ['key' => $k, 'online' => detector_health($k)['online'],
                     'baseline' => is_file(detector_ref_image_file($k)), 'zones' => $zoneCounts[$cn]];
}

// Opening a room points the detector config at it (unchanged behaviour: main.py follows).
$dm_file = __DIR__ . '/../data/detection_mode.json';
if ($selectedRoom && file_exists($dm_file)) {
    $dm = json_decode(file_get_contents($dm_file), true) ?: [];
    if (($dm['room_id'] ?? '') !== $selectedRoomId) {
        $dm['room_id'] = $selectedRoomId;
        $dm['reset_paused'] = true;
        $dm['reset_rois'] = true;
        $dm = detector_tag_signal($dm, 'reset', $selectedRoomId);
        $dm['updated_at'] = date('Y-m-d H:i:s');
        @file_put_contents($dm_file, json_encode($dm, JSON_PRETTY_PRINT));
    }
}

// This camera's zones only (the overlay is drawn on this camera's video).
$roisList = $selectedRoom ? ms_room_zones($monitorPdo, $selectedRoomId, $cameraNo) : [];

// The editor draws on this camera's stored baseline, which is also what main.py
// compares every frame with. An old one means the lighting has moved on.
$baselineFile   = detector_baseline_copy_file($cameraKey);
$baselineAt     = is_file($baselineFile) ? filemtime($baselineFile) : null;
$baselineAgeMin = $baselineAt ? (int)round((time() - $baselineAt) / 60) : null;
$here           = $camInfo[$cameraNo];
// Detection method: one value for every detector (Settings -> System).
$pipeline = is_file($dm_file) ? ((json_decode((string)file_get_contents($dm_file), true) ?: [])['pipeline'] ?? 'gatekeeper') : 'gatekeeper';
$methodTxt = ['classical' => 'OpenCV only', 'gatekeeper' => 'OpenCV + MobileNetV2', 'yolo' => 'YOLOX-S'][$pipeline] ?? 'OpenCV + MobileNetV2';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Camera Setup | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/camera-setup.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-list.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>

  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Camera Setup</span><span class="topbar-sub">Baseline and zones</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body cs-page">
      <div class="csx-head">
        <a href="camera-setup.php" class="rm-back" title="All rooms"><i class="fa-solid fa-arrow-left"></i> Rooms</a>
        <?php if ($selectedRoom): ?>
          <div class="csx-room"><code><?= $e($selectedRoomId) ?></code><b><?= $e($selectedRoom['room_name']) ?></b>
            <span><?= $e(ms_parse_room_code($selectedRoomId)['floor_short'] ?? ($selectedRoom['floor'] ?: '')) ?> · <?= $camCount ?> camera<?= $camCount === 2 ? 's' : '' ?></span></div>
          <a class="btn btn-sm csx-edit" href="room-setup.php" title="Camera addresses and accounts are set in Room Setup"><i class="fa-solid fa-door-open"></i> Room Setup</a>
        <?php endif; ?>
      </div>

      <?php if (!$selectedRoom): ?>
        <div class="csx-empty">Room <?= $e($selectedRoomId) ?> is not in service or does not exist. <a href="camera-setup.php">Choose another room</a>.</div>
      <?php else: ?>

      <?php if ($camCount === 2): ?>
      <div class="cs-cam-switch" role="tablist" aria-label="Camera">
        <?php foreach ([1 => ['l', 'LEFT', 'Yellow boxes · labels L_'], 2 => ['r', 'RIGHT', 'Red boxes · labels R_']] as $cn => [$cls, $sd, $hint]): $ci = $camInfo[$cn]; ?>
        <a class="cs-cam is-<?= $cls ?><?= $cameraNo === $cn ? ' active' : '' ?>" href="?room=<?= urlencode($selectedRoomId) ?>&camera=<?= $cn ?>" role="tab" aria-selected="<?= $cameraNo === $cn ? 'true' : 'false' ?>">
          <i class="fa-solid fa-video"></i><span><b><?= $sd ?></b> · Camera <?= $cn ?></span><small><?= $hint ?></small>
          <?php /* Preview = the frame this camera's detector already uploads (no extra camera connection). */ ?>
          <span class="cs-cam-thumb" data-key="<?= $e($ci['key']) ?>" data-online="<?= $ci['online'] ? 1 : 0 ?>">
            <?php if ($ci['online']): ?><img alt="" src="../uploads/snapshots/live_<?= $e($ci['key']) ?>.jpg?t=<?= time() ?>"/><?php else: ?><em>Detector off: no preview</em><?php endif; ?>
          </span>
          <span class="cs-cam-facts">
            <span class="<?= $ci['online'] ? 'is-ok' : 'is-off' ?>"><i class="fa-solid fa-circle"></i> Detector <?= $ci['online'] ? 'on' : 'off' ?></span>
            <span class="<?= $ci['baseline'] ? 'is-ok' : 'is-off' ?>"><i class="fa-solid <?= $ci['baseline'] ? 'fa-check' : 'fa-xmark' ?>"></i> Baseline</span>
            <span class="<?= $ci['zones'] ? 'is-ok' : 'is-off' ?>"><?= (int)$ci['zones'] ?> zone<?= $ci['zones'] === 1 ? '' : 's' ?></span>
          </span></a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="setup-grid">
        <section class="csx-panel" id="setupFeedCard" aria-labelledby="csxFeedTitle">
          <div class="csx-panel-head">
            <h2 id="csxFeedTitle">Live view<?= $side ? ' · ' . $side . ' camera' : '' ?></h2>
            <div class="csx-actions">
              <button class="btn btn-sm" onclick="captureBaseline()" title="Save the current frame as this camera's baseline"><i class="fa-solid fa-camera"></i> Capture baseline</button>
              <button class="btn btn-primary btn-sm" onclick="openRoiEditor()"><i class="fa-solid fa-pen-ruler"></i> Set up zones</button>
              <button class="btn btn-sm" onclick="toggleSetupFullScreen()" title="Full screen"><i class="fa-solid fa-expand"></i><span class="visually-hidden">Full screen</span></button>
            </div>
          </div>
          <div class="csx-video">
            <div id="setupVideoBox">
              <canvas id="previewCanvas"></canvas>
            </div>
          </div>
        </section>

        <aside class="csx-side">
          <section class="csx-panel">
            <h2 class="csx-side-title">This camera</h2>
            <dl class="csx-facts">
              <div><dt>Detector</dt><dd class="<?= $here['online'] ? 'is-ok' : 'is-off' ?>"><span class="dot"></span><?= $here['online'] ? 'On' : 'Off' ?></dd></div>
              <div><dt>Baseline</dt><dd><?= $baselineAt ? $e(date('M j, g:i A', $baselineAt)) : '<span class="is-bad">Not captured</span>' ?></dd></div>
              <div><dt>Zones</dt><dd><?= count($roisList) ?></dd></div>
              <div><dt>Detection method</dt><dd><a href="settings.php#detection" title="Change in Settings"><?= $e($methodTxt) ?></a></dd></div>
              <div><dt>Last calibrated</dt><dd><?= $selectedRoom['last_calibrated'] ? $e(date('M j, g:i A', strtotime($selectedRoom['last_calibrated']))) : 'Never' ?></dd></div>
            </dl>
            <?php if (!$baselineAt): ?>
              <p class="csx-hint is-bad"><i class="fa-solid fa-circle-exclamation"></i> Capture a baseline first: zones are drawn on it, and the detector compares every frame with it.</p>
            <?php elseif ($baselineAgeMin >= 30): ?>
              <p class="csx-hint is-warn"><i class="fa-solid fa-clock"></i> The baseline is <?= $baselineAgeMin >= 120 ? round($baselineAgeMin / 60, 1) . ' hours' : $baselineAgeMin . ' minutes' ?> old. If the lighting changed, capture a new one before drawing zones.</p>
            <?php endif; ?>
          </section>

          <section class="csx-panel">
            <div class="csx-side-head">
              <h2 class="csx-side-title">Zones</h2>
              <?php if ($roisList): ?><button class="csx-link is-danger" id="btnResetSystemSetup" onclick="resetSystemSetup()">Clear zones</button><?php endif; ?>
            </div>
            <?php if (!$roisList): ?>
              <p class="csx-none">No zones yet. Use <b>Set up zones</b> to auto-detect or draw them.</p>
            <?php else: ?>
            <ul class="csx-zones">
              <?php foreach ($roisList as $roi): ?>
                <li><span><?= $e($roi['label']) ?></span><small><?= (int)$roi['w'] ?> × <?= (int)$roi['h'] ?> px</small></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </section>
        </aside>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php /* ══════ ROI EDITOR MODAL ══════ */ ?>
<div class="modal-overlay" id="roiEditorModal" onclick="if(event.target===this)closeRoiEditor()">
  <div class="modal-box" style="width: 1200px; max-width: 96vw; max-height: 95vh;">
    <div class="modal-head">
      <div class="modal-title">Zones · <?= htmlspecialchars($selectedRoomId) ?><?= $side ? ' ' . $side . ' camera' : '' ?></div>
      <div class="modal-close" onclick="closeRoiEditor()"><i class="fa-solid fa-xmark"></i></div>
    </div>
    <div style="display:flex; flex-direction:column; gap:16px; padding:18px; overflow-y:auto; height:calc(100% - 60px);">
      
      <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
        <span style="font-size:.68rem; font-weight:800; color:var(--text-dim); text-transform:uppercase; letter-spacing:.04em;">Add zones via:</span>
        <button type="button" id="btnModeAuto" onclick="selectRoiEditMode('auto')" style="font-size:.74rem; padding:6px 12px; border-radius:6px; font-weight:700; cursor:pointer;">
          <i class="fa-solid fa-wand-magic-sparkles"></i> Auto Generate
        </button>
        <button type="button" id="btnModeManual" onclick="selectRoiEditMode('manual')" style="font-size:.74rem; padding:6px 12px; border-radius:6px; font-weight:700; cursor:pointer;">
          <i class="fa-solid fa-pen"></i> Manual Draw
        </button>
      </div>
      <p id="roiModeHint" style="font-size:.76rem; color:var(--text-muted); margin:0;"></p>

      <?php if ($baselineAgeMin === null): ?>
        <p class="csx-hint is-bad"><i class="fa-solid fa-circle-exclamation"></i> No baseline for this camera yet. Close this, click <b>Capture baseline</b>, then come back.</p>
      <?php elseif ($baselineAgeMin >= 30): ?>
        <p class="csx-hint is-warn"><i class="fa-solid fa-clock"></i> The baseline is <?= $baselineAgeMin >= 120 ? round($baselineAgeMin / 60, 1) . ' hours' : $baselineAgeMin . ' minutes' ?> old (<?= date('g:i A', $baselineAt) ?>). If the lighting changed, capture a new one first.</p>
      <?php endif; ?>

      <div style="display:grid; grid-template-columns: 1fr 340px; gap:18px; align-items:start;">
        <?php /* Canvas area */ ?>
        <div style="display:flex; justify-content:center;">
          <div class="editor-canvas-wrap" id="canvasWrap">
            <canvas id="editorCanvas" style="display:block; max-width:100%; height:auto;"></canvas>
          </div>
        </div>

        <?php /* Details & list area */ ?>
        <div style="display:flex; flex-direction:column; gap:12px; height:100%; max-height:540px;">
          <?php /* Automatic ROI suggestions — the primary setup workflow. Manual drawing (below) is for items this scan misses, not the normal way to register a room. Classes offered here are driven by this room's own configured equipment categories (auth/room_categories.php), never hardcoded per room — see loadSuggestClasses(). */ ?>
          <div id="suggestPanel" style="padding:12px; border-radius:8px; border:1px solid var(--accent, #4a7dff); background:rgba(74,125,255,.06); display:flex; flex-direction:column; gap:10px;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:8px;">
              <div style="font-weight:800; font-size:.78rem; color:var(--text-primary);"><i class="fa-solid fa-wand-magic-sparkles"></i> Auto-Detect ROIs</div>
              <span style="font-size:.6rem; font-weight:800; letter-spacing:.04em; color:#4a7dff; text-transform:uppercase;">Start here</span>
            </div>
            <div style="font-size:.68rem; color:var(--text-muted); line-height:1.4;">
              Scans this room's configured equipment categories on the live camera and proposes boxes to review below. Draw boxes by hand only for items the scan misses.
            </div>
            <div id="suggestClassList" style="display:flex; flex-wrap:wrap; gap:10px; font-size:.7rem;">
              <span style="color:var(--text-muted);">Loading this room's equipment categories…</span>
            </div>
            <div id="suggestUnsupported" style="font-size:.64rem; color:var(--text-muted); display:none;"></div>
            <div style="display:flex; gap:8px;">
              <button class="btn btn-primary btn-sm" id="btnSuggest" onclick="requestRoiSuggestions()" style="flex:1; justify-content:center;"><i class="fa-solid fa-magnifying-glass"></i> Scan &amp; Suggest</button>
              <button class="btn btn-sm" onclick="discardSuggestions()" title="Remove all suggested boxes that are still unreviewed">Discard</button>
            </div>
            <div id="suggestWarning" style="display:none; font-size:.68rem; padding:8px 10px; border-radius:6px; background:rgba(255,193,7,0.12); border:1px solid rgba(255,193,7,0.3); color:#a67c00;"></div>
            <div id="suggestStatus" style="font-size:.66rem; color:var(--text-muted);">Proposals appear as dashed orange boxes on the canvas. Keep, rename, delete, or draw your own.</div>
          </div>
          <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
            <div style="font-weight:800; font-size:.8rem; color:var(--text-primary);"><i class="fa-solid fa-list"></i> Target ROI Zones List</div>
            <?php /* Display-only, same as Room Monitor's category filter: hides other categories' zones from THIS LIST/CANVAS only. editorRois always keeps every category in memory; Save always sends all of it. */ ?>
            <select id="editorCategorySelect" onchange="selectEditorCategory(this.value)" title="Show one category at a time while editing. Saving always keeps every category — this never deletes anything hidden."
                    style="font-size:.7rem; font-weight:700; padding:4px 8px; border-radius:6px; border:1px solid var(--border); background:var(--bg-base); color:var(--text-primary);">
              <option value="All">Showing: All categories</option>
            </select>
          </div>
          <div id="roiList" style="display:flex; flex-direction:column; gap:10px; flex:1; overflow-y:auto; min-height:200px;">
            <?php /* Rendered dynamically */ ?>
          </div>
          
          <div style="display:flex; gap:10px; margin-top:10px;">
            <button class="btn btn-primary" style="flex:1; justify-content:center; padding:10px;" onclick="saveRoisToSystem()">
              <i class="fa-solid fa-floppy-disk"></i> Save ROI Config
            </button>
            <button class="btn" style="padding:10px; border:1px solid var(--border);" onclick="closeRoiEditor()">Cancel</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/stream-viewer.js') ?>"></script>
<script>

const ROOM_ID = '<?= htmlspecialchars($selectedRoomId) ?>';
// Camera this page works on; CAM_KEY = ROOM_ID for camera 1, ROOM_ID + '_CAM02' for camera 2.
const CAMERA_NO = <?= (int)$cameraNo ?>;
const CAM_KEY = '<?= htmlspecialchars($cameraKey) ?>';
let rois = <?= json_encode($roisList) ?>;
let editorRois = [];
let editorImg = new Image();

// ── Category state (display-only; see editorCategorySelect above) ──────────
// editorRois ALWAYS holds every category's zones, whether or not the editor
// is currently showing them. activeEditorCategory only controls what
// renderRoiList()/redrawEditorCanvas() draw — it never removes anything from
// editorRois, and saveRoisToSystem() always sends the full array. That is
// what makes "save mice" safe without wiping previously-saved monitors.
let editorCategories = [];        // [{name, keywords}] for this room
let editorRoiCategoryMap = {};    // label -> category, resolved server-side (room_categories.php)
let activeEditorCategory = 'All';

// Normalizes a category name into the same safe identifier shape a freshly
// drawn box's auto-generated label uses (see endDrag()'s `stem`). Both sides
// MUST use this one function — if they drift (e.g. endDrag strips all
// punctuation into underscores but categoryOfRoi compared against the raw,
// space-containing name) a manually drawn box for a multi-word category like
// "Power Supply" or "PC Unit" gets added to editorRois but is immediately
// hidden by the active category filter, with no feedback that it happened.
function roiLabelStem(name) {
  return String(name).toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '') || 'zone';
}

// Shared by endDrag() (Manual Draw) and applySuggestions() (Auto) so both
// numbering schemes are actually the same scheme — before this, Manual used
// "mouse_1" while Auto's labels came straight from yolo_detector.py's own
// "mouse1" (no underscore) counter, and neither side recognized the other's
// name, so a mouse added by one path never continued the other's sequence.
//
// `takenLabels` is a Set the caller builds from the room's FULL editorRois —
// saved boxes, unsaved drafts, and anything hidden by the category filter
// all count the same way, since activeEditorCategory only affects what gets
// drawn/listed, never what's actually in the array. The caller adds each
// newly assigned label back into the same Set immediately, so a second
// suggestion in one Auto scan sees the first one too.
//
// A legacy label like "mouse1" (no underscore, from before this fix, or any
// future detector output) occupies the same slot as "mouse_1" would — this
// checks both forms — so an old room's existing boxes are never renamed, but
// the next NEW box still continues the sequence instead of restarting at 1.
function nextRoiLabel(stem, takenLabels) {
  let n = 1;
  while (takenLabels.has(`${stem}_${n}`) || takenLabels.has(`${stem}${n}`)) n++;
  return `${stem}_${n}`;
}

/** Which category a zone belongs to: server-resolved first (covers explicit
 * admin assignments from the Room Monitor category editor), then the same
 * keyword-match rule room_categories.php uses for labels it has not seen yet
 * (freshly suggested or hand-drawn this session). */
function categoryOfRoi(roi) {
  if (editorRoiCategoryMap[roi.label]) return editorRoiCategoryMap[roi.label];
  const low = roi.label.toLowerCase();
  for (const cat of editorCategories) {
    if (low.includes(cat.name.toLowerCase()) || low.includes(roiLabelStem(cat.name))
        || (cat.keywords || []).some(k => k && low.includes(String(k).toLowerCase()))) {
      return cat.name;
    }
  }
  return null;
}

function renderEditorCategorySelect() {
  const sel = document.getElementById('editorCategorySelect');
  if (!sel) return;
  const prev = activeEditorCategory;
  sel.innerHTML = '<option value="All">Showing: All categories</option>'
    + editorCategories.map(c => `<option value="${c.name.replace(/"/g, '&quot;')}">Showing: ${c.name}</option>`).join('');
  // Keep the admin's current focus across a reload/re-fetch when that category still exists.
  activeEditorCategory = editorCategories.some(c => c.name === prev) ? prev : 'All';
  sel.value = activeEditorCategory;
}

function selectEditorCategory(name) {
  activeEditorCategory = name;
  renderRoiList();
  redrawEditorCanvas();
  // Convenience only: focus the Auto-ROI checkboxes on this category's class.
  // The admin can still check others by hand; "All" leaves checkboxes as-is.
  if (name !== 'All') {
    const cls = suggestClassForCategory({ name, keywords: (editorCategories.find(c => c.name === name) || {}).keywords });
    document.querySelectorAll('.sugg-cls').forEach(cb => { cb.checked = !!cls && cb.value === cls; });
  }
  // The Manual Draw hint names the active category — keep it accurate.
  selectRoiEditMode(roiEditMode);
}

// ── Auto Generate / Manual Draw — explicit, clearly labeled choices ────────
// Both capabilities are ALWAYS live regardless of which button is "selected" —
// Auto-Detect ROIs and manual canvas drawing were never mutually exclusive,
// so switching between them here only changes which instructions/panel are
// highlighted. Nothing in editorRois or activeEditorCategory is touched, so
// switching can never silently clear an in-progress edit.
let roiEditMode = 'auto';

function selectRoiEditMode(mode) {
  roiEditMode = mode;
  const autoBtn = document.getElementById('btnModeAuto');
  const manualBtn = document.getElementById('btnModeManual');
  const hint = document.getElementById('roiModeHint');
  if (!autoBtn || !manualBtn || !hint) return;
  const activeStyle = 'background:#4a7dff; border:1px solid #4a7dff; color:#fff;';
  const idleStyle = 'background:var(--bg-base); border:1px solid var(--border); color:var(--text-primary);';
  autoBtn.setAttribute('style', 'font-size:.74rem; padding:6px 12px; border-radius:6px; font-weight:700; cursor:pointer;' + (mode === 'auto' ? activeStyle : idleStyle));
  manualBtn.setAttribute('style', 'font-size:.74rem; padding:6px 12px; border-radius:6px; font-weight:700; cursor:pointer;' + (mode === 'manual' ? activeStyle : idleStyle));

  if (mode === 'auto') {
    hint.innerHTML = 'Scans this room\'s configured equipment categories on the live camera and proposes boxes below — review, rename, move, resize, or delete each one before saving. Nothing is scanned until you click <strong>Scan &amp; Suggest</strong>.';
    document.getElementById('suggestPanel')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  } else {
    let msg = 'Click and drag on the preview to draw a box. Drag inside an existing box to move it, or drag a corner handle to resize it.';
    if (activeEditorCategory !== 'All') {
      msg += ` New boxes you draw now will be filed under <strong>${activeEditorCategory}</strong> (the category currently shown in the list).`;
    } else if (editorCategories.length) {
      msg += ' Tip: pick a category from the "Showing" dropdown first to keep new boxes organized — not required, drawing works fine on "All" too.';
    }
    hint.innerHTML = msg;
    document.getElementById('canvasWrap')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
}

function switchRoom(val) {
  window.location.href = 'camera-setup.php?room=' + val;
}

async function captureBaseline() {
  showToast('info', 'Connecting to RTSP camera stream and capturing frame...');
  try {
    const res = await spotitFetch(`../auth/capture_frame.php?room_id=${ROOM_ID}&camera=${CAMERA_NO}&t=${Date.now()}`);
    if (res && res.success) {
      showToast('success', res.message || 'Baseline captured successfully!');
      setTimeout(() => location.reload(), 900);
    } else {
      showToast('error', res?.message || 'Failed to capture baseline. Make sure camera is online.');
    }
  } catch (err) {
    showToast('error', 'Network error while attempting capture.');
  }
}
const recaptureBaseline = captureBaseline;

// Clear preview canvas overlay so live stream handles dynamic ROI rendering without double boxes
function initPreviewCanvas() {
  const box = document.getElementById('setupVideoBox');
  const canvas = document.getElementById('previewCanvas');
  if (!box || !canvas) return;

  canvas.width = 960;
  canvas.height = 540;

  const ctx = canvas.getContext('2d');
  ctx.clearRect(0, 0, canvas.width, canvas.height);
}

function toggleSetupFullScreen() {
  const card = document.getElementById('setupFeedCard');
  if (!card) return;
  if (!document.fullscreenElement) {
    if (card.requestFullscreen) card.requestFullscreen();
    else if (card.webkitRequestFullscreen) card.webkitRequestFullscreen();
  } else {
    if (document.exitFullscreen) document.exitFullscreen();
  }
}

async function resetSystemSetup() {
  const side = <?= json_encode($side ? $side . ' camera' : 'camera') ?>;
  if (!(await spotitConfirm(`Every zone of the ${side} of ${ROOM_ID} is removed, so you can draw them again. Detection history and logs are kept.`,
      { title: 'Clear these zones?', ok: 'Clear zones', cancel: 'Go back', danger: true }))) return;
  const btn = document.getElementById('btnResetSystemSetup');
  if (btn) btn.disabled = true;
  const res = await spotitFetch('../auth/reset_room_state.php', { method: 'POST', body: new URLSearchParams({ room_id: ROOM_ID, camera: CAMERA_NO }) });
  if (res && res.success) { showToast('success', res.message); setTimeout(() => location.reload(), 900); }
  else { showToast('error', (res && res.message) || 'Could not clear the zones.'); if (btn) btn.disabled = false; }
}

// ── WEB ROI CANVAS EDITOR ───────────────────────────────────────────────────
function openRoiEditor() {
  openModal('roiEditorModal');
  activeEditorCategory = 'All';   // always open showing everything
  selectRoiEditMode('auto');      // "Start here" — matches the suggest panel's own badge
  loadExistingRoisForEditor();
  loadEditorCategoryData();
}

function closeRoiEditor() {
  closeModal('roiEditorModal');
}

async function loadExistingRoisForEditor() {
  const canvas = document.getElementById('editorCanvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');

  editorImg.onload = function() {
    canvas.width = editorImg.naturalWidth;
    canvas.height = editorImg.naturalHeight;
    redrawEditorCanvas();
    setupCanvasDragging();
  };
  editorImg.src = `../uploads/snapshots/${CAM_KEY}_baseline.jpg?t=${Date.now()}`;

  try {
    const response = await fetch(`../auth/get_rois.php?room_id=${ROOM_ID}&camera=${CAMERA_NO}&t=${Date.now()}`);
    if (response.ok) {
      const data = await response.json();
      editorRois = data.map(r => ({
        label: r.label,
        tier: r.tier || 'tier1',
        x: r.x, y: r.y, w: r.w, h: r.h
      }));
      renderRoiList();
    }
  } catch (e) {
    console.error('Failed to load existing ROIs', e);
  }
}

let activeDrawing = false;
let startX = 0, startY = 0;
let currentX = 0, currentY = 0;

// ── Move / resize existing boxes ────────────────────────────────────────────
// dragMode distinguishes a brand-new box (drag on empty canvas, handled by the
// startX/startY vars above) from repositioning or resizing a box that already
// exists (drawn, auto-suggested, or loaded from the saved config). All three
// kinds of box are plain entries in editorRois, so the same drag logic applies
// to all of them — nothing is saved until the admin clicks Save either way.
let dragMode = null;      // null | 'draw' | 'move' | 'resize'
let dragIdx = null;
let dragHandle = null;    // 'nw' | 'ne' | 'sw' | 'se' (resize only)
let dragOrigRoi = null;   // snapshot of the box's x/y/w/h at drag start

function visibleEditorRoiEntries() {
  const all = editorRois.map((roi, idx) => ({ roi, idx }));
  return activeEditorCategory === 'All'
    ? all
    : all.filter(({ roi }) => categoryOfRoi(roi) === activeEditorCategory);
}

function roiCorners(roi) {
  return {
    nw: { x: roi.x,         y: roi.y },
    ne: { x: roi.x + roi.w, y: roi.y },
    sw: { x: roi.x,         y: roi.y + roi.h },
    se: { x: roi.x + roi.w, y: roi.y + roi.h },
  };
}

// mx/my and tol must all be in canvas-native pixels (same space editorRois
// coordinates live in), so this works correctly regardless of how much the
// canvas is scaled down on screen. Only boxes visible under the current
// category filter are hit-testable — a hidden box can't be dragged by
// accident. Handles are checked before box bodies, topmost (last-drawn) box
// first, so a resize grab always wins over a move grab on the same box.
function hitTestEditorRoi(mx, my, tol) {
  const entries = visibleEditorRoiEntries();
  for (let i = entries.length - 1; i >= 0; i--) {
    const { roi, idx } = entries[i];
    const corners = roiCorners(roi);
    for (const handle in corners) {
      const pt = corners[handle];
      if (Math.abs(mx - pt.x) <= tol && Math.abs(my - pt.y) <= tol) {
        return { mode: 'resize', idx, handle };
      }
    }
  }
  for (let i = entries.length - 1; i >= 0; i--) {
    const { roi, idx } = entries[i];
    if (mx >= roi.x && mx <= roi.x + roi.w && my >= roi.y && my <= roi.y + roi.h) {
      return { mode: 'move', idx };
    }
  }
  return null;
}

function cursorForHit(hit) {
  if (!hit) return 'crosshair';
  if (hit.mode === 'move') return 'move';
  return (hit.handle === 'nw' || hit.handle === 'se') ? 'nwse-resize' : 'nesw-resize';
}

function setupCanvasDragging() {
  const canvas = document.getElementById('editorCanvas');
  if (!canvas) return;
  // editorImg.onload runs this fresh every time the baseline image finishes
  // loading — which is every time the editor is opened, including a
  // close-then-reopen within the same page load. The canvas is static markup
  // that's never recreated, so without this guard, repeated opens stack
  // duplicate mousedown/mousemove/mouseup/mouseleave handlers that all read
  // and write the same shared drag state (dragMode, startX, etc). Confirmed
  // (not hypothetical) to break a real drag: with two stacked listener sets,
  // dragMode gets reset to null partway through mousemove, so the box being
  // drawn never gets created and nothing visibly happens — exactly the
  // silent "dragged, nothing appeared" failure this guard prevents.
  if (canvas.dataset.dragBound === '1') return;
  canvas.dataset.dragBound = '1';

  function canvasPoint(e) {
    const rect = canvas.getBoundingClientRect();
    const baseScaleX = canvas.width / rect.width;
    const baseScaleY = canvas.height / rect.height;
    return {
      x: (e.clientX - rect.left) * baseScaleX,
      y: (e.clientY - rect.top) * baseScaleY,
      scaleX: baseScaleX, scaleY: baseScaleY,
    };
  }

  function endDrag() {
    if (dragMode === 'draw') {
      activeDrawing = false;
      const rx = Math.round(Math.min(startX, currentX));
      const ry = Math.round(Math.min(startY, currentY));
      const rw = Math.round(Math.abs(currentX - startX));
      const rh = Math.round(Math.abs(currentY - startY));

      if (rw > 10 && rh > 10) {
        // While a specific category is focused, default the new box's label to
        // that category's own name so it lands in the right category (and stays
        // visible) without the admin having to rename it first.
        const stem = activeEditorCategory !== 'All' ? roiLabelStem(activeEditorCategory) : 'zone';
        const label = nextRoiLabel(stem, new Set(editorRois.map(r => r.label)));
        const tier = detectRoiTier(label);
        const newRoi = { label, x: rx, y: ry, w: rw, h: rh, tier: tier };
        editorRois.push(newRoi);
        renderRoiList();
        redrawEditorCanvas();

        // Confirm something actually happened — this is the step that was
        // silently invisible before roiLabelStem() existed: a box could land
        // in editorRois but never get drawn because the active category
        // filter didn't recognize its own generated label. If that can still
        // somehow occur, don't leave the admin guessing — reveal it instead
        // of hiding it.
        if (activeEditorCategory !== 'All' && categoryOfRoi(newRoi) !== activeEditorCategory) {
          showToast('warn', `Added "${label}", but it isn't filed under "${activeEditorCategory}" — showing all categories so you can see it.`);
          activeEditorCategory = 'All';
          renderEditorCategorySelect();
          renderRoiList();
          redrawEditorCanvas();
        } else {
          showToast('success', `Added zone "${label}". Adjust it, then Save when ready.`);
        }
      }
    } else if (dragMode === 'move' || dragMode === 'resize') {
      // The box's x/y/w/h were already updated live during mousemove — just
      // refresh the coordinate text in the list now that the drag is done.
      renderRoiList();
      redrawEditorCanvas();
    }
    dragMode = null;
    dragIdx = null;
    dragHandle = null;
    dragOrigRoi = null;
  }

  canvas.addEventListener('mousedown', (e) => {
    const p = canvasPoint(e);
    const tol = 9 * Math.max(p.scaleX, p.scaleY);
    const hit = hitTestEditorRoi(p.x, p.y, tol);

    if (hit) {
      dragMode = hit.mode;
      dragIdx = hit.idx;
      dragHandle = hit.handle || null;
      dragOrigRoi = { x: editorRois[dragIdx].x, y: editorRois[dragIdx].y, w: editorRois[dragIdx].w, h: editorRois[dragIdx].h };
      startX = p.x; startY = p.y; // reused below as the drag's reference point
      return;
    }

    dragMode = 'draw';
    startX = p.x; startY = p.y;
    currentX = p.x; currentY = p.y;
    activeDrawing = true;
  });

  canvas.addEventListener('mousemove', (e) => {
    const p = canvasPoint(e);

    if (!dragMode) {
      const tol = 9 * Math.max(p.scaleX, p.scaleY);
      canvas.style.cursor = cursorForHit(hitTestEditorRoi(p.x, p.y, tol));
      return;
    }

    if (dragMode === 'draw') {
      currentX = p.x; currentY = p.y;
      redrawEditorCanvas(true);
      return;
    }

    const roi = editorRois[dragIdx];
    const dx = p.x - startX;
    const dy = p.y - startY;
    const maxX = canvas.width, maxY = canvas.height;

    if (dragMode === 'move') {
      roi.x = Math.round(Math.min(Math.max(0, dragOrigRoi.x + dx), Math.max(0, maxX - dragOrigRoi.w)));
      roi.y = Math.round(Math.min(Math.max(0, dragOrigRoi.y + dy), Math.max(0, maxY - dragOrigRoi.h)));
    } else if (dragMode === 'resize') {
      const MIN = 10;
      let { x, y, w, h } = dragOrigRoi;
      if (dragHandle.includes('e')) w = Math.max(MIN, Math.min(dragOrigRoi.w + dx, maxX - x));
      if (dragHandle.includes('s')) h = Math.max(MIN, Math.min(dragOrigRoi.h + dy, maxY - y));
      if (dragHandle.includes('w')) {
        const newX = Math.max(0, Math.min(dragOrigRoi.x + dx, dragOrigRoi.x + dragOrigRoi.w - MIN));
        w = (dragOrigRoi.x + dragOrigRoi.w) - newX;
        x = newX;
      }
      if (dragHandle.includes('n')) {
        const newY = Math.max(0, Math.min(dragOrigRoi.y + dy, dragOrigRoi.y + dragOrigRoi.h - MIN));
        h = (dragOrigRoi.y + dragOrigRoi.h) - newY;
        y = newY;
      }
      roi.x = Math.round(x); roi.y = Math.round(y);
      roi.w = Math.round(w); roi.h = Math.round(h);
    }
    redrawEditorCanvas();
  });

  canvas.addEventListener('mouseup', endDrag);
  canvas.addEventListener('mouseleave', () => {
    // A drag abandoned by the pointer leaving the canvas must still commit
    // cleanly (box keeps its last dragged position/size) rather than getting
    // stuck mid-drag on the next mousedown elsewhere.
    if (dragMode) endDrag();
    canvas.style.cursor = 'crosshair';
  });
}

function detectRoiTier(label) {
  const l = label.toLowerCase();
  const tier1Keywords = ['monitor', 'keyboard', 'mouse', 'pc', 'computer', 'ups', 'laptop'];
  if (tier1Keywords.some(kw => l.includes(kw))) {
    return 'tier1';
  }
  return 'tier2';
}

function redrawEditorCanvas(drawPreview = false) {
  const canvas = document.getElementById('editorCanvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  
  if (editorImg.complete) {
    ctx.drawImage(editorImg, 0, 0);
  }

  editorRois.forEach((roi, idx) => {
    // Display-only category filter: a hidden zone is still in editorRois (and
    // still gets saved) — it just isn't drawn while a different category is
    // being focused on.
    if (activeEditorCategory !== 'All' && categoryOfRoi(roi) !== activeEditorCategory) return;
    ctx.strokeStyle = roi.suggested ? '#ff9f40' : '#5cffac';
    ctx.lineWidth = 2;
    if (roi.suggested) ctx.setLineDash([6, 4]);
    ctx.strokeRect(roi.x, roi.y, roi.w, roi.h);
    ctx.setLineDash([]);

    ctx.fillStyle = roi.suggested ? 'rgba(255,159,64,0.85)' : 'rgba(92,255,172,0.85)';
    ctx.font = 'bold 15px sans-serif';
    ctx.fillRect(roi.x, roi.y - 20, 110, 20);
    ctx.fillStyle = '#000';
    ctx.fillText(`#${idx+1}: ${roi.label}`, roi.x + 4, roi.y - 5);

    // Corner handles — purely visual grab targets; hitTestEditorRoi() uses its
    // own screen-scaled tolerance, not this drawn size, so this can stay small.
    ctx.fillStyle = roi.suggested ? '#ff9f40' : '#5cffac';
    const hs = 8;
    [[roi.x, roi.y], [roi.x + roi.w, roi.y], [roi.x, roi.y + roi.h], [roi.x + roi.w, roi.y + roi.h]]
      .forEach(([hx, hy]) => ctx.fillRect(hx - hs / 2, hy - hs / 2, hs, hs));
  });

  if (drawPreview && activeDrawing) {
    ctx.strokeStyle = 'rgba(255,255,255,0.7)';
    ctx.lineWidth = 1.5;
    ctx.setLineDash([5, 5]);
    ctx.strokeRect(startX, startY, currentX - startX, currentY - startY);
    ctx.setLineDash([]);
  }
}

function renderRoiList() {
  const container = document.getElementById('roiList');
  if (!container) return;
  // Build from (roi, realIdx) pairs over the FULL editorRois array, then filter
  // for display only — onclick handlers below must keep using realIdx so a
  // filtered view can never point its Delete/rename buttons at the wrong zone.
  const shown = visibleEditorRoiEntries();
  const hiddenCount = editorRois.length - shown.length;
  container.innerHTML = (shown.length ? shown.map(({ roi, idx }) => `
    <div style="display:flex; flex-direction:column; gap:6px; padding:10px; border-radius:6px; border:1px solid var(--border); background:var(--bg-base);">
      <div style="display:flex; justify-content:space-between; align-items:center;">
        <span style="font-weight:800; font-size:.7rem; color:var(--text-dim);">Zone #${idx+1}${roi.suggested ? ` <span style="color:#ff9f40;">· suggested (${roi.sourceClass} ${roi.score})</span>` : ''}</span>
        <button class="btn btn-sm" onclick="deleteEditorRoi(${idx})" style="padding:2px 6px; font-size:.64rem; color:var(--red-main); background:rgba(220,53,69,0.1); border:1px solid rgba(220,53,69,0.2);">
          <i class="fa-solid fa-trash"></i>
        </button>
      </div>
      <div style="display:grid; grid-template-columns: 1fr 120px; gap:8px;">
        <input type="text" class="form-control form-control-sm" value="${roi.label}" onchange="updateEditorRoiLabel(${idx}, this.value)" style="padding:3px 6px; font-size:.7rem; font-weight:700;"/>
        <select class="form-control form-control-sm" onchange="updateEditorRoiTier(${idx}, this.value)" style="padding:3px 6px; font-size:.7rem; height:auto;">
          <option value="tier1" ${roi.tier==='tier1'?'selected':''}>Tier 1 (DNN)</option>
          <option value="tier2" ${roi.tier==='tier2'?'selected':''}>Tier 2 (Template)</option>
          <option value="tier3" ${roi.tier==='tier3'?'selected':''}>Tier 3 (Bulk)</option>
          <option value="tier4" ${roi.tier==='tier4'?'selected':''}>Tier 4 (Low)</option>
        </select>
      </div>
      <div style="font-size:.62rem; color:var(--text-muted); font-family:var(--font-mono);">
        Coords: x:${roi.x}, y:${roi.y} · Size: w:${roi.w}, h:${roi.h}
      </div>
    </div>
  `).join('') : '<div class="text-center py-3" style="color:var(--text-dim); font-size:.78rem;">No zones in this category yet. Run Auto-ROI or draw one.</div>')
    + (hiddenCount ? `<div style="font-size:.66rem; color:var(--text-muted); padding:6px 2px;"><i class="fa-solid fa-eye-slash"></i> ${hiddenCount} zone(s) in other categories are hidden, not deleted — they will still be saved.</div>` : '');
}

function updateEditorRoiLabel(idx, val) {
  const cleanLabel = val.trim().replace(/\s+/g, '_');
  editorRois[idx].label = cleanLabel;
  // Only re-guess the tier from the label while the admin has not explicitly
  // chosen one. Previously this line ran unconditionally, so typing a label
  // containing a Tier 1 keyword ("mouse", "laptop") silently discarded the tier
  // just picked from the dropdown — the UI showed Tier 2 and saved Tier 1.
  if (!editorRois[idx].tierLocked) {
    editorRois[idx].tier = detectRoiTier(cleanLabel);
  }
  renderRoiList();
  redrawEditorCanvas();
}

function updateEditorRoiTier(idx, val) {
  editorRois[idx].tier = val;
  editorRois[idx].tierLocked = true;  // admin chose deliberately — stop auto-guessing
}

function deleteEditorRoi(idx) {
  editorRois.splice(idx, 1);
  renderRoiList();
  redrawEditorCanvas();
}

// ── Automatic ROI suggestions (experimental) ────────────────────────────────
// Asks the detector (auth/suggest_rois.php -> main.py) to run YOLO on its
// full-resolution frame. Proposals are added to editorRois marked `suggested`;
// the admin keeps / renames / deletes / redraws them and saves with the normal
// save button. Nothing is stored until Save.
let suggestPollTimer = null;

// Category -> COCO class usable for auto-suggestion. Mirrors the slice of
// yolo_detector.py's LABEL_TO_CLASSES that auth/suggest_rois.php's
// SUGGEST_CLASSES allowlist actually accepts (keyboard, mouse, tv, laptop,
// cell phone) — NOT the full belongings list main.py uses for monitoring.
// Keep these three in sync if any of them changes.
const SUGGEST_CATEGORY_CLASSES = [
  { match: ['keyboard', 'kb'], cls: 'keyboard' },
  { match: ['mouse'], cls: 'mouse' },
  { match: ['monitor', 'screen', 'display', 'tv'], cls: 'tv' },
  { match: ['laptop'], cls: 'laptop' },
  { match: ['phone'], cls: 'cell phone' },
];

function suggestClassForCategory(cat) {
  const haystacks = [cat.name, ...(cat.keywords || [])].map(s => String(s).toLowerCase());
  for (const entry of SUGGEST_CATEGORY_CLASSES) {
    if (haystacks.some(h => entry.match.some(m => h.includes(m)))) return entry.cls;
  }
  return null;
}

// Fetches THIS room's configured equipment categories (auth/room_categories.php)
// ONCE and feeds both the Auto-ROI checkboxes and the "Showing:" category
// selector above the ROI list — so a brand-new room gets a working auto-ROI
// workflow with zero code changes, and a room whose categories are
// oscilloscopes/power supplies correctly shows none, stated plainly instead
// of silently offering nothing.
let editorCategoryLoadFailed = false;

async function loadEditorCategoryData() {
  let data = null;
  try {
    data = await (await fetch(`../auth/room_categories.php?room_id=${ROOM_ID}&t=${Date.now()}`)).json();
  } catch (e) { /* handled below */ }
  editorCategoryLoadFailed = !data || !data.success;
  editorCategories = editorCategoryLoadFailed ? [] : (Array.isArray(data.categories) ? data.categories : []);
  editorRoiCategoryMap = {};
  if (!editorCategoryLoadFailed) {
    (data.rois || []).forEach(r => { if (r.category) editorRoiCategoryMap[r.label] = r.category; });
  }
  renderSuggestClassList();
  renderEditorCategorySelect();
  selectRoiEditMode(roiEditMode); // refresh the Manual Draw tip now that editorCategories is known
}

function renderSuggestClassList() {
  const list = document.getElementById('suggestClassList');
  const unsupported = document.getElementById('suggestUnsupported');
  const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  unsupported.style.display = 'none';
  if (editorCategoryLoadFailed) {
    list.innerHTML = '<span style="color:var(--red-main);">Could not load this room\'s equipment categories. Configure them from Room Monitor, or select classes manually.</span>'
      + ['keyboard','mouse','tv','laptop'].map(c => `<label><input type="checkbox" class="sugg-cls" value="${c}" ${c==='keyboard'||c==='mouse'?'checked':''}> ${c}</label>`).join('');
    return;
  }
  const seen = new Set();
  const boxes = [];
  const skipped = [];
  for (const cat of editorCategories) {
    const cls = suggestClassForCategory(cat);
    if (!cls) { skipped.push(cat.name); continue; }
    if (seen.has(cls)) continue; // e.g. "Monitor" and "Screen" both map to the tv checkbox
    seen.add(cls);
    const checked = cls === 'keyboard' || cls === 'mouse' ? 'checked' : '';
    boxes.push(`<label title="Category: ${esc(cat.name)}"><input type="checkbox" class="sugg-cls" value="${cls}" ${checked}> ${esc(cat.name)}</label>`);
  }
  list.innerHTML = boxes.length ? boxes.join('')
    : '<span style="color:var(--text-muted);">None of this room\'s configured categories can be auto-detected by camera — draw all boxes manually below.</span>';
  if (skipped.length) {
    unsupported.style.display = 'block';
    unsupported.innerHTML = `<i class="fa-solid fa-circle-info"></i> Not auto-detectable by camera (no object-detection class for these): <strong>${skipped.map(esc).join(', ')}</strong>. Draw these manually.`;
  }
}

function _iou(a, b) {
  const ix = Math.max(0, Math.min(a.x + a.w, b.x + b.w) - Math.max(a.x, b.x));
  const iy = Math.max(0, Math.min(a.y + a.h, b.y + b.h) - Math.max(a.y, b.y));
  const inter = ix * iy;
  return inter / (a.w * a.h + b.w * b.h - inter || 1);
}

async function requestRoiSuggestions() {
  const classes = [...document.querySelectorAll('.sugg-cls:checked')].map(c => c.value);
  const status = document.getElementById('suggestStatus');
  if (!classes.length) { showToast('warn', 'Choose at least one equipment type.'); return; }
  const btn = document.getElementById('btnSuggest');
  btn.disabled = true;
  status.textContent = 'Asking the detector for proposals…';
  document.getElementById('suggestWarning').style.display = 'none';
  let res = null, httpStatus = 0;
  try {
    const r = await fetch('../auth/suggest_rois.php', {
      method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ room_id: CAM_KEY, classes: classes.join(',') }),
    });
    httpStatus = r.status;
    res = await r.json().catch(() => null);
  } catch (e) { /* handled below */ }
  if (!res || !res.success) {
    btn.disabled = false;
    status.textContent = (res && res.message) || 'Could not request suggestions.';
    if (httpStatus === 409) offerDetectorStart();   // detector off: offer the switch right here
    else showToast('error', status.textContent);
    return;
  }
  const started = Date.now();
  clearInterval(suggestPollTimer);
  suggestPollTimer = setInterval(async () => {
    let g = null;
    try { g = await (await fetch(`../auth/suggest_rois.php?room_id=${CAM_KEY}&t=${Date.now()}`)).json(); } catch (e) {}
    if (g && g.result) {
      clearInterval(suggestPollTimer);
      btn.disabled = false;
      applySuggestions(g.result);
    } else if (Date.now() - started > 60000) {
      clearInterval(suggestPollTimer);
      btn.disabled = false;
      status.textContent = 'No answer from the detector within 60 s. Check that its Detector switch is on in Room Cameras and that the camera is online.';
      showToast('error', status.textContent);
    }
  }, 1500);
}

// Auto-scan needs this room's detector running (it scans the detector's live
// full-resolution frame). Offer to switch it on from here (auth/detector_process.php).
function offerDetectorStart() {
  const w = document.getElementById('suggestWarning');
  w.style.display = 'block';
  w.innerHTML = "Auto-scan needs this room's detector running. "
    + '<button class="btn btn-sm" id="btnSuggestDet" style="margin-top:6px;"><i class="fa-solid fa-power-off"></i> Switch the detector on</button>';
  document.getElementById('btnSuggestDet').onclick = async (ev) => {
    const b = ev.currentTarget; b.disabled = true; b.textContent = 'Starting…';
    const fd = new FormData();
    fd.append('room_id', ROOM_ID); fd.append('action', 'start'); fd.append('csrf_token', window.SPOTIT_CSRF || '');
    const r = await spotitFetch('../auth/detector_process.php', { method: 'POST', body: fd });
    if (r && r.success) {
      w.textContent = 'Detector starting. Press Scan & Suggest again once the live feed above shows the camera (usually 10–30 s).';
      showToast('success', r.message);
    } else {
      w.textContent = (r && r.message) || 'Could not start the detector.';
      showToast('error', w.textContent);
    }
  };
}

function applySuggestions(result) {
  const status = document.getElementById('suggestStatus');
  const warnBox = document.getElementById('suggestWarning');
  if (result.warning) {
    warnBox.style.display = 'block';
    warnBox.innerHTML = `<i class="fa-solid fa-triangle-exclamation"></i> ${result.warning}`;
  } else {
    warnBox.style.display = 'none';
  }
  if (result.error) { status.textContent = result.error; showToast('error', result.error); return; }
  // Resolution guard (Fix 1): boxes are in the detector frame's coordinates and
  // must match the baseline this editor draws on, or they would land elsewhere.
  if (result.frame_w !== editorImg.naturalWidth || result.frame_h !== editorImg.naturalHeight) {
    status.textContent = `Proposals were made on a ${result.frame_w}x${result.frame_h} frame, but this baseline is `
      + `${editorImg.naturalWidth}x${editorImg.naturalHeight}. Recapture the baseline, then try again.`;
    showToast('error', 'Resolution mismatch — suggestions not applied.');
    return;
  }
  const used = new Set(editorRois.map(r => r.label));
  let added = 0, skipped = 0;
  for (const s of result.suggestions) {
    if (editorRois.some(r => _iou(r, s) > 0.5)) { skipped++; continue; }   // already registered
    // s.label arrives from yolo_detector.py as "<stem><n>" (e.g. "mouse1", no
    // underscore — see suggest_rois()). Strip the trailing run-number back
    // off to get the bare stem, then hand off to the SAME numbering rule
    // Manual Draw uses, so the two paths share one sequence per stem instead
    // of each only recognizing its own label shape.
    const stem = s.label.replace(/[0-9]+$/, '') || 'zone';
    const label = nextRoiLabel(stem, used);
    used.add(label);
    editorRois.push({ label, tier: s.tier || detectRoiTier(label), x: s.x, y: s.y, w: s.w, h: s.h,
                      suggested: true, sourceClass: s.class, score: s.score });
    added++;
  }
  renderRoiList();
  redrawEditorCanvas();
  status.textContent = `${added} proposal(s) added from a ${result.source_w}x${result.source_h} frame`
    + (skipped ? `, ${skipped} skipped (already registered)` : '')
    + '. Review each one, then Save. Draw any missed items manually.';
  showToast(added ? 'success' : 'warn', added ? `${added} ROI proposal(s) added for review.` : 'No new equipment found.');
}

function discardSuggestions() {
  // Scoped to what's currently shown: discarding while focused on Mouse must
  // not also wipe an earlier, still-unreviewed Monitor scan hidden by the
  // filter — that would break "keep unsaved suggestions when switching
  // categories" just as surely as a bad Save would.
  const before = editorRois.length;
  editorRois = editorRois.filter(r => {
    if (!r.suggested) return true;
    if (activeEditorCategory === 'All') return false; // discard every unreviewed suggestion
    return categoryOfRoi(r) !== activeEditorCategory;  // keep other categories' pending suggestions
  });
  renderRoiList();
  redrawEditorCanvas();
  const removed = before - editorRois.length;
  document.getElementById('suggestStatus').textContent = activeEditorCategory === 'All'
    ? `${removed} suggestion(s) discarded.`
    : `${removed} "${activeEditorCategory}" suggestion(s) discarded. Other categories' pending suggestions are untouched.`;
}

async function saveRoisToSystem() {
  if (editorRois.length === 0) {
    if (!(await spotitConfirm('Saving now removes every monitoring target for this camera.', { title: 'No zones drawn', ok: 'Save anyway', danger: true }))) return;
  }
  
  try {
    const res = await spotitFetch('../auth/save_rois.php', {
      method: 'POST',
      body: new URLSearchParams({
        room_id: ROOM_ID,
        camera: CAMERA_NO,
        rois: JSON.stringify(editorRois)
      })
    });
    if (res && res.success) {
      showToast('success', 'ROI configurations saved successfully!');
      closeRoiEditor();
      setTimeout(() => location.reload(), 900);
    } else {
      showToast('error', res ? res.message : 'Save failed');
    }
  } catch (e) {
    showToast('error', 'Network error saving configurations.');
  }
}

async function switchRoom(newRoomId) {
  try {
    const fd = new FormData();
    fd.append('room_id', newRoomId);
    await spotitFetch('../auth/toggle_detection_mode.php', { method: 'POST', body: fd });
    window.location.href = `camera-setup.php?room=${newRoomId}`;
  } catch (err) {
    window.location.href = `camera-setup.php?room=${newRoomId}`;
  }
}

document.addEventListener('DOMContentLoaded', () => {
  // Start the seamless double-buffered live stream
  initLiveFrameStream('setupVideoBox', CAM_KEY);
  // LEFT/RIGHT card previews: refresh the frame each detector already uploads.
  setInterval(() => {
    if (document.hidden) return;
    document.querySelectorAll('.cs-cam-thumb[data-online="1"] img').forEach(img => {
      img.src = `../uploads/snapshots/live_${img.parentElement.dataset.key}.jpg?t=${Date.now()}`;
    });
  }, 4000);
  // Draw ROI overlay on top of the live stream
  initPreviewCanvas();
});
</script>
</body>
</html>
