<?php
/**
 * S.P.O.T.-IT — Admin Overview
 * pages/dashboard-admin.php   ·   styles: assets/css/pages/dashboard-admin.css
 *
 * A command centre, not a copy of the detailed pages:
 *   1. Greeting + Review alerts.
 *   2. Four figures: detection events today · rooms in service · open detection
 *      alerts · awaiting staff review (ms_overview_kpis(): the Alerts page's scope).
 *   3. Room monitoring overview (each camera judged on its own heartbeat) beside
 *      "Needs attention" (open events + real camera faults, at most four).
 *   4. Recent detection activity: today's and yesterday's events, grouped.
 * The full event history lives in Inventory Monitor, incident review in Alerts,
 * activity logs in System Logs / Audit Log.
 *
 * The event pop-up (openEventModal, ?event=<id> deep links from notifications,
 * staff review and status actions) is unchanged in behaviour.
 * No SQL here: services/monitoring/db.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/detector_launcher.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();   // students get the "authorized personnel only" page
$active_page = 'dashboard';
$user_role   = 'admin';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$kpi        = ms_overview_kpis($monitorPdo);
$openByRoom = ms_open_alert_counts_by_room($monitorPdo);

/** "CAM02 · RIGHT" in a two-camera room, "CAM01" in a one-camera room. */
function ov_cam_tag(int $n, bool $two): string { return $two ? ($n === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : 'CAM01'; }
function ov_cam_cls(int $n, bool $two): string { return $two ? ($n === 2 ? 'is-r' : 'is-l') : 'is-one'; }
function ov_when(?string $ts): string {
    if (!$ts) return '—';
    $t = strtotime($ts);
    return date('Y-m-d', $t) === date('Y-m-d') ? 'Today ' . date('g:i A', $t) : date('M j, g:i A', $t);
}

// ── Rooms in service, each camera on its own heartbeat ──────────────────────
$rooms = [];
$cameraFaults = [];
foreach (ms_overview_rooms($monitorPdo) as $r) {
    $two  = (int)$r['camera_count'] === 2;
    $cams = [];
    foreach ($two ? [1, 2] : [1] as $n) {
        $st   = detector_camera_status($r['room_id'], $n);
        $cond = detector_camera_condition($st, $n === 2 ? $r['camera2_ip'] : $r['camera_ip']);
        $cams[] = ['n' => $n, 'tag' => ov_cam_tag($n, $two), 'cls' => ov_cam_cls($n, $two), 'cond' => $cond, 'online' => $st['online']];
        // Real faults only: a camera that stopped sending frames, or is reconnecting.
        // A detector that is simply switched off is idle (grey), not a fault.
        if (in_array($cond['key'], ['camera_offline', 'reconnecting'], true)) {
            $hb = detector_health($st['key']);
            $cameraFaults[] = ['room' => $r['room_id'], 'tag' => ov_cam_tag($n, $two), 'label' => $cond['label'],
                               'tone' => $cond['tone'], 'at' => $hb['last_frame_at'] ?? $hb['last_seen']];
        }
    }
    $up     = count(array_filter($cams, fn($c) => $c['online']));
    $open   = (int)($openByRoom[$r['room_id']] ?? 0);
    $paused = $r['monitoring_status'] !== 'active';
    // Room tone follows the Alerts colours: red = open alerts, orange = a fault or a
    // pause, grey = detectors off, green = running smoothly.
    $fault = (bool)array_filter($cams, fn($c) => in_array($c['cond']['tone'], ['alert', 'warn'], true));
    $tone  = $open ? 'alert' : ($fault || ($paused && $up) ? 'warn' : ($up === count($cams) && !$paused ? 'ok' : 'muted'));
    $rooms[] = $r + ['two' => $two, 'cams' => $cams, 'up' => $up, 'open' => $open, 'paused' => $paused, 'tone' => $tone];
}

// ── Needs attention: newest open events, then real camera faults (max 4) ─────
$attention = [];
foreach (ms_overview_open_events($monitorPdo, 4) as $o) {
    $two = (int)$o['camera_count'] === 2;
    $attention[] = [
        'tone'  => $o['status'] === 'potential' ? 'warn' : 'alert',
        'icon'  => $o['status'] === 'potential' ? 'fa-clock' : 'fa-circle-minus',
        'room'  => $o['room_id'],
        'what'  => $o['object_zone'] . ($two ? ' · ' . ov_cam_tag((int)$o['camera_no'] === 2 ? 2 : 1, true) : ''),
        'issue' => match ($o['status']) {
            'potential'         => 'Potentially lost',
            'confirmed_missing' => ms_staff_confirmed($o) ? 'Confirmed missing' : 'Missing, escalated',
            default             => 'Missing, awaiting review',
        },
        'at'    => $o['detected_at'],
        'href'  => 'alerts.php?room=' . rawurlencode($o['room_id']) . '&event=' . (int)$o['detection_id'],
    ];
}
foreach ($cameraFaults as $f) {
    if (count($attention) >= 4) break;
    $attention[] = ['tone' => $f['tone'], 'icon' => 'fa-video-slash', 'room' => $f['room'], 'what' => $f['tag'],
                    'issue' => $f['label'], 'at' => $f['at'] ? date('Y-m-d H:i:s', strtotime($f['at'])) : null,
                    'href' => 'room-monitor.php?room=' . rawurlencode($f['room'])];
}

/** Today: "12 min ago" / "6 hrs ago"; yesterday: the clock time. */
function ov_ago(string $ts): string {
    $s = max(0, time() - strtotime($ts));
    if ($s < 60)    return 'Just now';
    if ($s < 3600)  return intdiv($s, 60) . ' min ago';
    $h = intdiv($s, 3600);
    return $h . ($h === 1 ? ' hr ago' : ' hrs ago');
}

// ── Recent detection activity: today and yesterday only ─────────────────────
$recent = [];
foreach (ms_overview_recent_events($monitorPdo, 30, true) as $d) {
    $two = (int)$d['camera_count'] === 2;
    $cn  = (int)$d['camera_no'] === 2 ? 2 : 1;
    $snap = ms_snapshot_info($d['snapshot_path']);
    $recent[] = [
        'id'    => (int)$d['detection_id'],
        'room'  => $d['room_id'], 'room_name' => $d['room_name'],
        'cam'   => ov_cam_tag($cn, $two), 'cam_cls' => ov_cam_cls($cn, $two),
        'item'  => $d['item_name'] ?: $d['object_zone'], 'zone' => $d['object_zone'],
        'state' => match ($d['status']) {
            'pending' => 'Missing', 'potential' => 'Potentially lost',
            'confirmed_missing' => ms_staff_confirmed($d) ? 'Confirmed missing' : 'Missing, escalated',
            'recovered' => 'Recovered', 'dismissed' => 'Dismissed', default => ucfirst((string)$d['status']),
        },
        'tone'  => match ($d['status']) { 'pending', 'confirmed_missing' => 'alert', 'potential' => 'warn', 'recovered' => 'ok', default => 'muted' },
        'at'    => $d['detected_at'],
        'day'   => date('Y-m-d', strtotime($d['detected_at'])) === date('Y-m-d') ? 'today' : 'yesterday',
        'thumb' => $snap['exists'] ? $snap['url'] : null,
    ];
}
$recentDays = ['today' => [], 'yesterday' => []];
foreach ($recent as $ev) $recentDays[$ev['day']][] = $ev;

$hr = (int)date('G');
$greet = $hr < 12 ? 'Good morning' : ($hr < 18 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', $_SESSION['user_name'] ?? 'Admin')[0];
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Admin Dashboard | S.P.O.T.-IT</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/onboarding.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/dashboard-admin.css') ?>"/>
  
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body data-skeleton="dashboard">
<script src="<?= spotit_asset('js/skeleton.js') ?>"></script>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Overview Dashboard</span><span class="topbar-sub">CEAT · Maria Salome Llanera Hall</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body adm">
      <div class="dash-hello adm-hello">
        <div>
          <h1 class="dash-hello-title"><?= $greet ?>, <?= $h($firstName) ?></h1>
          <p class="dash-hello-sub">The CEAT monitoring system at a glance, <?= date('l, F j') ?>.</p>
        </div>
        <a class="btn <?= $kpi['open'] ? 'btn-primary' : '' ?> adm-review" href="alerts.php"><i class="fa-solid fa-triangle-exclamation"></i> Review alerts</a>
      </div>

      <?php /* Four figures, each a real link to the records behind it. */ ?>
      <nav class="adm-kpis" id="tourStatGrid" aria-label="Summary">
        <a class="adm-kpi" href="inventory-monitor.php?period=today">
          <span class="adm-kpi-label">Detection events today</span><b><?= $kpi['today'] ?></b><small>Recorded today</small>
        </a>
        <a class="adm-kpi" href="room-monitor.php">
          <span class="adm-kpi-label">Rooms in service</span><b><?= $kpi['rooms'] ?></b><small>Enabled laboratory rooms</small>
        </a>
        <a class="adm-kpi<?= $kpi['open'] ? ' is-hot' : '' ?>" href="alerts.php">
          <span class="adm-kpi-label">Open detection alerts</span><b><?= $kpi['open'] ?></b><small><?= $kpi['open'] ? 'Require attention' : 'Nothing open' ?></small>
        </a>
        <a class="adm-kpi<?= $kpi['review'] ? ' is-warn' : '' ?>" href="alerts.php">
          <span class="adm-kpi-label">Awaiting staff review</span><b><?= $kpi['review'] ?></b><small><?= $kpi['review'] ? 'Open events not yet checked' : 'Nothing to review' ?></small>
        </a>
      </nav>

      <div class="adm-main">
        <?php /* Room monitoring overview: every room in service, each camera judged on its own heartbeat. */ ?>
        <section class="adm-panel adm-rooms" id="tourRoomTable" aria-labelledby="admRoomsTitle">
          <div class="adm-panel-head">
            <h2 id="admRoomsTitle">Room monitoring overview</h2>
            <a href="room-monitor.php">View all rooms <i class="fa-solid fa-arrow-right"></i></a>
          </div>
          <?php if (!$rooms): ?>
            <div class="adm-empty">No rooms are in service. <a href="room-setup.php">Set up a room</a>.</div>
          <?php else: ?>
          <ul class="adm-room-list">
            <?php foreach ($rooms as $r): ?>
            <li class="adm-room tone-<?= $h($r['tone']) ?>">
              <div class="adm-room-id">
                <span class="adm-code"><?= $h($r['room_id']) ?></span>
                <span class="adm-room-name"><?= $h($r['room_name']) ?></span>
                <span class="adm-room-floor"><?= $h($r['floor'] ?: 'Floor not set') ?></span>
              </div>
              <div class="adm-room-cams">
                <span class="adm-reporting"><?= $r['up'] ? $r['up'] . ' of ' . count($r['cams']) . ' cameras active' : 'No active cameras' ?><?= $r['paused'] ? ' · Paused' : '' ?></span>
                <?php foreach ($r['cams'] as $c): ?>
                  <?php $off = $c['cond']['key'] === 'detector_off'; ?>
                  <span class="adm-cam-line"><span class="adm-cam <?= $c['cls'] ?><?= $off ? ' is-off' : '' ?>"<?= $off ? ' title="Detector off"' : '' ?>><?= $h($c['tag']) ?><?= $off ? '<span class="visually-hidden"> (detector off)</span>' : '' ?></span>
                    <?php if (!$off): ?><span class="adm-cond tone-<?= $h($c['cond']['tone']) ?>"><span class="dot"></span><?= $h($c['cond']['label']) ?></span><?php endif; ?></span>
                <?php endforeach; ?>
              </div>
              <div class="adm-room-alerts">
                <?php if ($r['open']): ?><a class="adm-open is-hot" href="alerts.php?room=<?= urlencode($r['room_id']) ?>"><?= $r['open'] ?> open alert<?= $r['open'] === 1 ? '' : 's' ?></a>
                <?php else: ?><span class="adm-open">No open alerts</span><?php endif; ?>
                <span class="adm-last">Last event: <span class="adm-nowrap"><?= $h(ov_when($r['last_event_at'])) ?></span></span>
              </div>
              <div class="adm-room-act">
                <?php if ($r['open']): ?><a class="btn btn-sm" href="alerts.php?room=<?= urlencode($r['room_id']) ?>">Review alert</a><?php endif; ?>
                <a class="btn btn-sm btn-primary" href="room-monitor.php?room=<?= urlencode($r['room_id']) ?>">Open room <i class="fa-solid fa-arrow-right"></i></a>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </section>

        <?php /* Needs attention: only things an administrator should act on. */ ?>
        <section class="adm-panel adm-attn" id="tourAlerts" aria-labelledby="admAttnTitle">
          <div class="adm-panel-head">
            <h2 id="admAttnTitle">Needs attention</h2>
            <a href="alerts.php">View all alerts <i class="fa-solid fa-arrow-right"></i></a>
          </div>
          <?php if (!$attention): ?>
            <div class="adm-empty"><i class="fa-solid fa-circle-check"></i> No immediate issues requiring attention.</div>
          <?php else: ?>
          <ul class="adm-attn-list">
            <?php foreach ($attention as $a): ?>
            <li>
              <a href="<?= $h($a['href']) ?>">
                <span class="adm-attn-ico tone-<?= $h($a['tone']) ?>"><i class="fa-solid <?= $h($a['icon']) ?>"></i></span>
                <span class="adm-attn-body">
                  <b><?= $h($a['room']) ?></b> · <?= $h($a['what']) ?>
                  <span class="adm-attn-issue tone-<?= $h($a['tone']) ?>"><?= $h($a['issue']) ?></span>
                  <small><?= $h(ov_when($a['at'])) ?></small>
                </span>
                <i class="fa-solid fa-chevron-right adm-attn-go"></i>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </section>
      </div>

      <?php /* Recent detection activity: today and yesterday, grouped; full history in Inventory Monitor. */ ?>
      <section class="adm-panel adm-recent" id="tourEventLog" aria-labelledby="admRecentTitle">
        <div class="adm-panel-head">
          <h2 id="admRecentTitle">Recent detection activity</h2>
          <a href="inventory-monitor.php">View event history <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <?php foreach (['today' => 'Today', 'yesterday' => 'Yesterday'] as $dayKey => $dayLabel): ?>
        <h3 class="adm-day"><?= $dayLabel ?><span><?= count($recentDays[$dayKey]) ?></span></h3>
        <?php if (!$recentDays[$dayKey]): ?>
          <div class="adm-empty adm-empty-day">No detection events <?= $dayKey ?>.</div>
        <?php else: ?>
        <ul class="adm-recent-list">
          <?php foreach ($recentDays[$dayKey] as $ev): ?>
          <li>
            <button type="button" class="adm-recent-row" onclick="openEventModal(<?= $ev['id'] ?>)" title="Open event #<?= $ev['id'] ?>">
              <span class="adm-thumb"><?php if ($ev['thumb']): ?><img src="<?= $h($ev['thumb']) ?>" alt="" loading="lazy" onerror="this.remove()"/><?php else: ?><i class="fa-regular fa-image"></i><?php endif; ?></span>
              <span class="adm-r-room"><b><?= $h($ev['room']) ?></b><small><?= $h($ev['room_name'] ?: '') ?></small></span>
              <span class="adm-cam <?= $ev['cam_cls'] ?>"><?= $h($ev['cam']) ?></span>
              <span class="adm-r-item"><?= $h($ev['item']) ?><code><?= $h($ev['zone']) ?></code></span>
              <span class="adm-cond tone-<?= $h($ev['tone']) ?>"><span class="dot"></span><?= $h($ev['state']) ?></span>
              <time datetime="<?= $h($ev['at']) ?>" title="<?= $h(date('M j, Y · g:i A', strtotime($ev['at']))) ?>"><?= $h($dayKey === 'today' ? ov_ago($ev['at']) : date('g:i A', strtotime($ev['at']))) ?></time>
            </button>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php endforeach; ?>
      </section>
    </div>
  </div>
</div>

<?php /* EVENT MODAL — opened by a recent-activity row or by ?event=<id> (notification links). */ ?>
<div class="modal-overlay" id="eventModal" onclick="if(event.target===this)closeModal('eventModal')">
  <div class="modal-box">
    <div class="modal-head">
      <div class="modal-title" id="modalTitle">Detection Event</div>
      <div class="modal-close" onclick="closeModal('eventModal')"><i class="fa-solid fa-xmark"></i></div>
    </div>
    <div class="modal-body">
      <?php /* Evidence viewer: the real Snapshot A / B files for this event, through auth/snapshot.php. */ ?>
      <div class="ev-meta" id="evMeta"></div>
      <div class="ev-grid" id="evGrid">
        <div class="ev-box" id="evBoxA"></div>
        <div class="ev-box" id="evBoxB"></div>
      </div>
      <div class="detail-grid">
        <div class="detail-cell"><div class="detail-key">Room</div><div class="detail-val" id="dRoom">—</div></div>
        <div class="detail-cell"><div class="detail-key">Detected At</div><div class="detail-val" id="dTime">—</div></div>
        <div class="detail-cell"><div class="detail-key">Baseline Count</div><div class="detail-val" id="dBaseline">—</div></div>
        <div class="detail-cell"><div class="detail-key">Live Count</div><div class="detail-val" id="dLive">—</div></div>
        <div class="detail-cell"><div class="detail-key">ROI Zone</div><div class="detail-val" id="dZone">—</div></div>
        <div class="detail-cell"><div class="detail-key">Duration</div><div class="detail-val" id="dDuration">—</div></div>
        <div class="detail-cell"><div class="detail-key">Camera</div><div class="detail-val" id="dCamera">—</div></div>
        <div class="detail-cell"><div class="detail-key">Status</div><div class="detail-val" id="dStatus">—</div></div>
      </div>

      <?php /* Staff review: whether the detection was right is decided by a person here. */ ?>
      <div id="reviewPanel" class="adm-review-panel">
        <div class="adm-review-top">
          <div class="adm-review-title"><i class="fa-solid fa-user-check"></i> Staff review</div>
          <span id="dValidationStatus" class="adm-review-state"><i class="fa-solid fa-clock"></i> Pending Verification</span>
        </div>
        <div class="adm-review-btns">
          <span>Was this detection correct?</span>
          <button class="btn btn-sm" onclick="submitValidation('verified')"><i class="fa-solid fa-circle-check" style="color:var(--ok);"></i> Verify</button>
          <button class="btn btn-sm" onclick="submitValidation('rejected')"><i class="fa-solid fa-ban" style="color:var(--text-dim);"></i> False Alarm</button>
          <button class="btn btn-sm" onclick="submitValidation('needs_review')"><i class="fa-solid fa-flag" style="color:var(--warn);"></i> Flag for Review</button>
        </div>
      </div>
      <?php /* Detection timeline from the event's real times (was hard-coded sample times). */ ?>
      <div class="stage-pipeline" id="evStages">
        <div class="stage-label">Detection Timeline</div>
        <div class="stage-dot-wrap" id="evStage1"><div class="stage-dot" style="background:var(--ok);"></div><div class="stage-text" id="evStage1Txt">—</div></div>
        <div class="stage-line"></div>
        <div class="stage-dot-wrap" id="evStage2"><div class="stage-dot" style="background:var(--warn);"></div><div class="stage-text" id="evStage2Txt">—</div></div>
        <div class="stage-line"></div>
        <div class="stage-dot-wrap" id="evStage3"><div class="stage-dot" style="background:var(--alert);"></div><div class="stage-text" id="evStage3Txt">—</div></div>
      </div>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('eventModal')"><i class="fa-solid fa-xmark"></i> Close</button>
        <button class="modal-btn dismiss" id="btnEvDismiss" onclick="markEvent('dismissed')"><i class="fa-solid fa-ban"></i> Dismiss</button>
        <button class="modal-btn recover" id="btnEvRecover" onclick="markEvent('recovered')"><i class="fa-solid fa-circle-check"></i> Recovered</button>
        <button class="modal-btn confirm" id="btnEvConfirm" onclick="markEvent('confirm')"><i class="fa-solid fa-triangle-exclamation"></i> Confirm Missing</button>
      </div>
    </div>
  </div>
</div>
<div class="toast-stack" id="toastStack"></div>

<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const TIMER_POTENTIAL_MIN = <?= (int)(defined('TIMER_POTENTIAL_MIN') ? TIMER_POTENTIAL_MIN : 30) ?>;
const TIMER_CONFIRMED_MIN = <?= (int)(defined('TIMER_CONFIRMED_MIN') ? TIMER_CONFIRMED_MIN : 60) ?>;
let currentEvent = null;

function _setText(id, text) { const el = document.getElementById(id); if (el) el.textContent = text; }
function _escHtml(s) { return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;'); }
function _fmt(d) { return d.toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); }

async function openEventModal(detId) {
  currentEvent = null;
  let data = null;
  try {
    const res = await fetch(`../auth/get_detections.php?id=${encodeURIComponent(detId)}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    data = await res.json();
  } catch (e) { /* handled below */ }
  const d = data && data.detections && data.detections[0];
  if (!d) { showToast('error', 'Could not load this event from the server.'); return; }
  currentEvent = d;

  const isEquip = d.event_kind === 'registered_equipment';
  const stage   = d.stage || {};
  const sev     = d.status === 'confirmed_missing' ? 'alert' : d.status === 'recovered' ? 'ok' : d.status === 'dismissed' ? '' : 'warn';
  const color   = sev === 'alert' ? '#ff4d4d' : sev === 'ok' ? '#5cffac' : '#e67e00';
  const dev     = Number(d.deviation || 0);

  _setText('modalTitle', `Detection Event #${d.detection_id} — ${d.room_id}`);
  renderEvidence(d, color);
  _setText('dRoom', d.room_name ? `${d.room_id} — ${d.room_name}` : d.room_id);
  _setText('dTime', d.detected_at);
  _setText('dBaseline', `${d.baseline_count} items`);
  _setText('dLive', `${d.live_count} items (${dev > 0 ? '+' : ''}${dev})`);
  document.getElementById('dLive').className = 'detail-val ' + (dev < 0 ? 'alert' : dev > 0 ? 'warn' : '');
  _setText('dZone', `${d.object_zone} (${isEquip ? 'registered lab equipment' : 'unregistered item'})`);
  _setText('dDuration', `${stage.mins ?? d.elapsed_minutes} min — ${stage.label || ''}`);
  document.getElementById('dDuration').className = 'detail-val ' + sev;
  _setText('dCamera', +d.camera_count === 2 ? (+d.camera_no === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : 'CAM01');
  _setText('dStatus', d.status_label + (d.staff_confirmed && d.verified_by_name ? ` (by ${d.verified_by_name})` : ''));
  document.getElementById('dStatus').className = 'detail-val ' + sev;

  const validLabels = { auto_accepted: 'Auto-Accepted', verified: 'Verified by Staff', rejected: 'Rejected (False Alarm)',
                        needs_review: 'Needs Review', pending_review: 'Pending Verification' };
  _setText('dValidationStatus', validLabels[d.validation_status] || d.validation_status || '—');
  renderStages(d);

  const closed = d.status === 'recovered' || d.status === 'dismissed';
  ['btnEvRecover', 'btnEvDismiss', 'btnEvConfirm'].forEach(id => {
    const b = document.getElementById(id);
    if (b) { b.disabled = closed; b.title = closed ? `This event is already ${d.status}.` : ''; }
  });
  openModal('eventModal');
}

// Detection timeline from the event's real time: detected, then the 30- and
// 60-minute escalation points. A step is lit once the event has reached it.
function renderStages(d) {
  const start = spotitParseTs(d.detected_at);
  const reached = { potential: 2, confirmed: 3 }[(d.stage || {}).stage] || 1;
  const s2 = new Date(start.getTime() + TIMER_POTENTIAL_MIN * 60000), s3 = new Date(start.getTime() + TIMER_CONFIRMED_MIN * 60000);
  _setText('evStage1Txt', `${_fmt(start)} — First detected`);
  _setText('evStage2Txt', `${_fmt(s2)} — Potentially lost (${TIMER_POTENTIAL_MIN} min)`);
  _setText('evStage3Txt', `${_fmt(s3)} — Missing, escalated (${TIMER_CONFIRMED_MIN / 60 >= 1 ? TIMER_CONFIRMED_MIN / 60 + ' h' : TIMER_CONFIRMED_MIN + ' min'})`);
  ['evStage1', 'evStage2', 'evStage3'].forEach((id, i) => {
    const el = document.getElementById(id);
    if (el) { el.classList.toggle('active', i + 1 === reached); el.style.opacity = i + 1 <= reached ? '1' : '.4'; }
  });
}

// Evidence viewer: real Snapshot A and B; a thumbnail opens the full-size file.
function _evBox(boxId, info, label, caption, emptyText) {
  const box = document.getElementById(boxId);
  if (!box) return;
  if (!info || !info.url || info.exists === false) {
    box.innerHTML = `<div class="ev-empty"><i class="fa-solid fa-image"></i>${_escHtml(info && info.url && info.exists === false ? 'Snapshot file is missing on the server' : emptyText)}</div>
                     <div class="ev-label"><span>${_escHtml(label)}</span></div>`;
    return;
  }
  box.innerHTML = `<img src="${_escHtml(info.url)}" alt="${_escHtml(label)}" loading="lazy" title="Open full size"
                        onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'ev-empty',textContent:'The image could not be loaded.'}))">
                   <div class="ev-label"><span>${_escHtml(label)}</span><span class="ev-time">${_escHtml(info.written_at || '')}</span></div>
                   ${info.rewritten ? `<div class="ev-note"><i class="fa-solid fa-circle-info"></i> File was written at ${_escHtml(info.written_at)}, after this event — the detector reused the file name for a later event.</div>` : ''}`;
  box.querySelector('img').addEventListener('click', () => spotitOpenImage(info.url, caption));
}
function renderEvidence(d, color) {
  const meta = document.getElementById('evMeta');
  if (meta) {
    meta.innerHTML = `<span><b>${_escHtml(d.room_id)}</b>${d.room_name ? ' · ' + _escHtml(d.room_name) : ''}</span>
                      <span>Equipment: <b>${_escHtml(d.object_zone)}</b></span>
                      <span>Status: <b style="color:${color}">${_escHtml(d.status_label)}</b></span>
                      <span>Detected: <b>${_escHtml(d.detected_at)}</b></span>
                      ${d.updated_at && d.updated_at !== d.detected_at ? `<span>Updated: <b>${_escHtml(d.updated_at)}</b></span>` : ''}`;
  }
  const cap = `${d.object_zone} · ${d.room_id} · detected ${d.detected_at}`;
  const bLabel = d.status === 'recovered' ? 'Snapshot B — item back (recovered)' : 'Snapshot B — follow-up';
  _evBox('evBoxA', d.snapshot_a || (d.snapshot_url ? { url: d.snapshot_url, exists: true } : null),
         'Snapshot A — detection', 'Snapshot A — ' + cap, 'No detection snapshot stored');
  _evBox('evBoxB', d.snapshot_b || (d.snapshot_url_b ? { url: d.snapshot_url_b, exists: true } : null),
         bLabel, bLabel + ' — ' + cap, d.status === 'recovered' ? 'No recovered snapshot' : 'No follow-up snapshot available');
}

// Deep link from a notification: dashboard-admin.php?event=<detection_id> opens
// that event; the parameter is dropped so a reload does not reopen it.
(function openLinkedEvent() {
  const params = new URLSearchParams(location.search);
  const id = parseInt(params.get('event'), 10);
  if (!id) return;
  params.delete('event');
  history.replaceState(null, '', location.pathname + (params.toString() ? '?' + params : '') + location.hash);
  openEventModal(id);
})();

async function submitValidation(validationStatus) {
  if (!currentEvent) { showToast('error', 'No event is loaded. Close this window and open the event again.'); return; }
  let result = null;
  try {
    const res = await fetch('../auth/validate_detection.php', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ detection_id: currentEvent.detection_id, validation_status: validationStatus }),
    });
    result = await res.json().catch(() => null);
  } catch (e) { /* network error: handled below */ }
  if (!result || !result.success) {
    showToast('error', (result && result.message) || 'The server did not accept this change. Nothing was updated.');
    return;
  }
  const labels = {
    verified:     'Detection verified by staff. Validation status saved.',
    rejected:     'Marked as a false alarm (validation only — the event status is unchanged).',
    needs_review: 'Flagged for review. Validation status saved.',
  };
  showToast(validationStatus === 'verified' ? 'success' : validationStatus === 'rejected' ? 'warn' : 'error', labels[validationStatus]);
  currentEvent.validation_status = validationStatus;
  const validEl = document.getElementById('dValidationStatus');
  const icons   = { verified: 'fa-circle-check', rejected: 'fa-ban', needs_review: 'fa-triangle-exclamation' };
  const colors  = { verified: 'var(--ok)', rejected: 'var(--text-dim)', needs_review: 'var(--alert)' };
  const labels2 = { verified: 'Verified by Staff', rejected: 'Rejected (False Alarm)', needs_review: 'Needs Review' };
  validEl.innerHTML = `<i class="fa-solid ${icons[validationStatus]}"></i> ${labels2[validationStatus]}`;
  validEl.style.color = colors[validationStatus];
}

// Staff action from the pop-up, through the same endpoint as Alerts. The question
// comes from the server and says what happens to THIS kind of event.
async function markEvent(action) {
  if (!currentEvent) { showToast('error', 'No event is loaded. Close this window and open the event again.'); return; }
  const status = action === 'confirm' ? 'confirmed_missing' : action;
  const prompt = (currentEvent.action_prompts || {})[status];
  if (!prompt) { showToast('error', 'This action is not available for this event.'); return; }
  const titles = { dismissed: 'Dismiss this alert?', recovered: 'Item recovered?', confirmed_missing: 'Confirm missing?' };
  if (!(await spotitConfirm(prompt, { title: titles[status], ok: 'Confirm', cancel: 'Go back', danger: status === 'confirmed_missing' }))) return;

  const buttons = ['btnEvRecover', 'btnEvDismiss', 'btnEvConfirm'].map(id => document.getElementById(id)).filter(Boolean);
  buttons.forEach(b => { b.disabled = true; });
  let result = null;
  try {
    const res = await fetch('../auth/update_event_status.php', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ detection_id: currentEvent.detection_id, status }),
    });
    result = await res.json().catch(() => null);   // a refusal carries a JSON reason too
  } catch (e) { /* network error: handled below */ }

  if (result && result.success) {
    const fallback = { recovered: 'Event marked recovered.', dismissed: 'Alert dismissed as a false alarm.',
                       confirmed_missing: 'Confirmed missing — recorded as checked by you.' };
    showToast(status === 'recovered' ? 'success' : status === 'dismissed' ? 'warn' : 'error', result.message || fallback[status]);
    closeModal('eventModal');
    setTimeout(() => location.reload(), 1200);
  } else {
    buttons.forEach(b => { b.disabled = false; });
    showToast('error', (result && result.message) || 'The server did not accept this change. Nothing was updated.');
  }
}
</script>

<?php /* First-time onboarding tour (targets updated for this layout; missing targets are skipped). */ ?>
<script>
window.SPOTIT_USER_ROLE = 'admin';
window.SPOTIT_TOUR_STEPS = [
  { target: '#sidebar', icon: 'fa-solid fa-compass', title: 'Your Navigation Hub',
    desc: 'Everything lives here, grouped: Monitoring (room cameras, alerts, inventory), Lost &amp; Found, Social Feed (with your posts and announcements), Setup and Records. Hover a group to open it.', placement: 'right' },
  { target: '#tourStatGrid', icon: 'fa-solid fa-gauge-high', title: 'At-a-Glance Overview',
    desc: 'Four numbers: detection events today, rooms in service, open detection alerts, and open events awaiting staff review. Each one opens the records behind it.', placement: 'bottom' },
  { target: '#tourRoomTable', icon: 'fa-solid fa-door-open', title: 'Room Monitoring Overview',
    desc: 'Every room in service with each camera\'s own status (CAM01 · LEFT, CAM02 · RIGHT), its open alerts and its last event. <strong>Open room</strong> shows the live feed.', placement: 'top' },
  { target: '#tourAlerts', icon: 'fa-solid fa-bell', title: 'Needs Attention',
    desc: 'Only what needs you: open detection events and cameras that stopped sending frames. Click one to review it.', placement: 'left' },
  { target: '#tourEventLog', icon: 'fa-solid fa-clock-rotate-left', title: 'Recent Detection Activity',
    desc: 'The newest five events. Click a row to see its snapshots and review it; the full history is in Inventory Monitor.', placement: 'top' },
  { target: '.tb-bell-btn', icon: 'fa-solid fa-bell', title: 'Notification Bell',
    desc: 'Quick access to notifications from any page. A notification about a detection opens that event.', placement: 'bottom' },
  { target: '.tb-account-btn', icon: 'fa-solid fa-circle-user', title: 'Your Account',
    desc: 'Your profile photo opens your Profile, Settings (detection method, privacy, this tour) and Sign out.', placement: 'bottom' },
];
</script>
<script src="<?= spotit_asset('js/onboarding.js') ?>"></script>
</body>
</html>
