<?php
/**
 * S.P.O.T.-IT — Alerts: room-based incident centre
 * pages/alerts.php   ·   styles: assets/css/pages/alerts.css
 *
 * Two views on one page:
 *   alerts.php                  room cards: which rooms need attention
 *   alerts.php?room=<ID>        that room's cameras, open alerts and history
 *     &tab=active|history|recovered|dismissed|archived
 *     &camera=1|2 &zone= &state= &review= &from= &to=   (filters)
 *     &event=<detection_id>     open that event (links from notifications)
 * Older links (?scope=cctv&room=X from the dashboard and Inventory) land on
 * the room view; ?scope is ignored.
 *
 * Data: the existing detections rows only. One row is one incident lifecycle
 * (ingest_detection.php updates the open row for a zone + camera rather than
 * adding rows), so counts are counts of incidents. Camera/detector state comes
 * from each camera's own heartbeat (detector_camera_status), never from the
 * other camera of the room. Lost & Found claims are not shown here; published
 * Lost & Found reports that name the room are listed separately on its page.
 *
 * Actions use the existing endpoints: update_event_status.php (dismiss /
 * recovered / confirm missing) and validate_detection.php (staff review).
 * MICROSERVICES: queries live in services/monitoring/db.php and
 * services/community/db.php; this page runs none itself.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/detector_launcher.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'alerts';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/** "CAM02 · RIGHT" in a two-camera room, "CAM01" in a one-camera room. */
function al_cam_tag(int $n, bool $two): string {
    return $two ? ($n === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : 'CAM01';
}
function al_cam_cls(int $n, bool $two): string {
    return $two ? ($n === 2 ? 'is-r' : 'is-l') : 'is-one';
}
function al_when(?string $ts): string {
    return $ts ? date('M j, g:i A', strtotime($ts)) : '—';
}
function al_ago(?string $ts): string {
    if (!$ts) return '';
    $m = max(0, intdiv(time() - strtotime($ts), 60));
    if ($m < 60)   return $m . ' min';
    if ($m < 1440) return intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
    return intdiv($m, 1440) . ' d ' . intdiv($m % 1440, 60) . ' h';
}
/** Plain word for an event state, as an administrator would say it. */
function al_state_word(array $d): string {
    return match ($d['status']) {
        'pending'           => 'Missing',
        'potential'         => 'Potentially lost',
        'confirmed_missing' => ms_staff_confirmed($d) ? 'Confirmed missing' : 'Missing, escalated',
        'recovered'         => 'Recovered',
        'dismissed'         => 'Dismissed',
        default             => ucfirst((string)$d['status']),
    };
}
function al_state_tone(string $status): string {
    return match ($status) {
        'confirmed_missing', 'pending' => 'alert',
        'potential'                    => 'warn',
        'recovered'                    => 'ok',
        default                        => 'muted',
    };
}
const AL_REVIEW = [
    'pending_review' => 'Awaiting review',
    'needs_review'   => 'Flagged for review',
    'verified'       => 'Verified',
    'rejected'       => 'False alarm',
    'auto_accepted'  => 'Auto-accepted',
];

/**
 * A room's cameras and its operational state. Each camera is judged on its
 * own heartbeat; the room's label is its most serious problem, if any.
 */
function al_room_state(array $r): array {
    $two  = (int)$r['camera_count'] === 2;
    $cams = [];
    foreach ($two ? [1, 2] : [1] as $n) {
        $st   = detector_camera_status($r['room_id'], $n);
        $h    = detector_health($st['key']);
        $cams[] = [
            'n'          => $n,
            'tag'        => al_cam_tag($n, $two),
            'cls'        => al_cam_cls($n, $two),
            'cond'       => detector_camera_condition($st, $n === 2 ? $r['camera2_ip'] : $r['camera_ip']),
            'online'     => $st['online'],
            'fps'        => $st['fps'],
            'last_seen'  => $h['last_seen'],
            'last_frame' => $h['last_frame_at'],
            'message'    => $h['feed_message'],
        ];
    }
    $out = ['two' => $two, 'cams' => $cams, 'problems' => [], 'running' => false, 'tone' => 'ok', 'label' => 'Running', 'disabled' => false];
    if (!(int)$r['is_enabled']) {
        return ['tone' => 'muted', 'label' => 'Monitoring disabled', 'disabled' => true] + $out;
    }
    $out['running'] = (bool)array_filter($cams, fn($c) => $c['online']);
    // Worst first. A problem on one camera of two names that camera.
    $rank = ['camera_offline' => 0, 'reconnecting' => 1, 'detector_off' => 2, 'no_camera' => 3, 'no_address' => 4];
    $bad  = array_values(array_filter($cams, fn($c) => $c['cond']['problem']));
    usort($bad, fn($a, $b) => $rank[$a['cond']['key']] <=> $rank[$b['cond']['key']]);
    foreach ($bad as $c) $out['problems'][] = ($two ? $c['tag'] . ': ' : '') . $c['cond']['label'];
    if ($r['monitoring_status'] !== 'active') {
        $out['problems'][] = $r['monitoring_status'] === 'calibrating' ? 'Calibrating' : 'Monitoring paused';
    }
    if ($bad) {
        $c = $bad[0];
        $all = count($bad) === count($cams) && count(array_unique(array_map(fn($x) => $x['cond']['key'], $bad))) === 1;
        $out['label'] = ($two && !$all ? $c['tag'] . ' ' . lcfirst($c['cond']['label']) : $c['cond']['label']);
        $out['tone']  = $c['cond']['tone'];   // detector off / no address stay gray
    } elseif ($r['monitoring_status'] !== 'active') {
        $out['label'] = $r['monitoring_status'] === 'calibrating' ? 'Calibrating' : 'Monitoring paused';
        $out['tone']  = 'warn';
    }
    return $out;
}

/* ═══════════════════════════════ ROOM VIEW DATA ═══════════════════════════════ */
$roomId = strtoupper(trim((string)($_GET['room'] ?? '')));
$room   = preg_match('/^[A-Z0-9_]{1,20}$/', $roomId) && $roomId !== 'DESK' ? ms_alert_room($monitorPdo, $roomId) : null;

if ($room) {
    $rs       = al_room_state($room);
    $two      = $rs['two'];
    $tabs     = ['active' => 'Active alerts', 'history' => 'Event history', 'recovered' => 'Recovered', 'dismissed' => 'Dismissed', 'archived' => 'Archive'];
    $eventId  = (int)($_GET['event'] ?? 0);
    $tab      = $_GET['tab'] ?? '';
    if (!isset($tabs[$tab])) {
        $tab = ($eventId ? ms_detection_alert_tab($monitorPdo, $roomId, $eventId) : null) ?? 'active';
    }
    $filters = [
        'camera' => $two ? (int)($_GET['camera'] ?? 0) : 0,
        'zone'   => trim((string)($_GET['zone'] ?? '')),
        'state'  => $tab === 'history' ? (string)($_GET['state'] ?? '') : '',
        'review' => (string)($_GET['review'] ?? ''),
        'from'   => (string)($_GET['from'] ?? ''),
        'to'     => (string)($_GET['to'] ?? ''),
    ];
    $events    = ms_room_alert_events($monitorPdo, $roomId, $tab, $filters);
    $counts    = ms_room_alert_tab_counts($monitorPdo, $roomId, $filters);
    $summary   = ms_room_alert_summary($monitorPdo, $roomId);
    $zones     = ms_room_alert_zones($monitorPdo, $roomId);
    $labels    = ms_registered_labels($monitorPdo, $roomId);
    $listings  = cm_room_open_listings($communityPdo, $roomId);
    $lostPosts = cm_room_lost_reports($communityPdo, $roomId);
    $filtered  = (bool)array_filter($filters, fn($v) => $v !== '' && $v !== 0);

    // Zones the detector currently cannot see (a hand or person in front of
    // them). Live only, never counted: shown so staff know why nothing fires.
    $occluded = [];
    $live = detector_room_live_state($roomId);
    $onlineCams = array_column(array_filter($rs['cams'], fn($c) => $c['online']), 'n');
    $lower = array_map('strtolower', $labels);
    foreach ($live as $zone => $z) {
        if (is_array($z) && ($z['state'] ?? '') === 'OCCLUDED' && in_array((int)($z['camera'] ?? 1), $onlineCams, true)
            && in_array(strtolower((string)$zone), $lower, true)) {
            $occluded[] = ['zone' => $zone, 'cam' => (int)($z['camera'] ?? 1)];
        }
    }

    // Per-camera panels: each line from real state (heartbeat, baseline file, zones).
    // A stopped detector makes the camera "unknown", not "failed": nothing is
    // asking the camera for frames, so nothing can be said about it.
    $zoneCount = ms_zone_counts($monitorPdo, $roomId);
    $monitorLine = match (true) {
        $rs['disabled']                              => ['Out of service', 'muted'],
        $room['monitoring_status'] === 'active'      => ['Active', 'ok'],
        $room['monitoring_status'] === 'calibrating' => ['Calibrating', 'warn'],
        default                                      => ['Paused', 'warn'],
    };
    foreach ($rs['cams'] as &$c) {
        $k = $c['cond']['key'];
        $c['lines'] = [];
        $c['lines']['Camera'] = $c['online']
            ? match ($k) { 'camera_offline' => ['Not sending frames', 'alert'], 'reconnecting' => ['Reconnecting', 'warn'],
                           'no_camera' => ['No camera assigned', 'muted'], default => ['Connected', 'ok'] }
            : ($k === 'no_address' ? ['No address set', 'muted'] : ['Unknown (detector stopped)', 'muted']);
        $c['lines']['Detector'] = $c['online']
            ? ['Running' . ($c['fps'] ? ' · ' . $c['fps'] . ' fps' : ''), 'ok']
            : ($k === 'starting' ? ['Starting', 'warn'] : ['Stopped' . ($c['last_seen'] ? ' · last report ' . al_when($c['last_seen']) : ''), 'muted']);
        $c['lines']['Monitoring'] = $monitorLine;
        $base = detector_ref_image_file(detector_key($roomId, $c['n']));
        $c['lines']['Baseline'] = is_file($base) ? ['Captured ' . al_when(date('Y-m-d H:i:s', filemtime($base))), 'ok'] : ['Not captured', 'warn'];
        $zn = $zoneCount[$c['n']] ?? 0;
        $c['lines']['Zones'] = $zn ? [$zn . ' registered', 'ok'] : ['None registered', 'warn'];
    }
    unset($c);

    // Everything the review window needs, per row.
    $rowsJs = [];
    foreach ($events as $d) {
        $kind = ms_event_kind($d, $labels);
        $zone = ms_event_zone($d);
        $open = in_array($d['status'], ['pending', 'potential', 'confirmed_missing'], true);
        $snapA = ms_snapshot_info($d['snapshot_path'], $d['detected_at']);
        $snapB = ms_snapshot_info($d['snapshot_path_b'], $d['updated_at'] ?? $d['detected_at']);
        $rowsJs[(int)$d['detection_id']] = [
            'id'        => (int)$d['detection_id'],
            'room'      => $roomId,
            'camera'    => al_cam_tag((int)$d['camera_no'] === 2 ? 2 : 1, $two),
            'item'      => $d['item_name'] ?: ($kind === EVENT_KIND_REGISTERED ? $zone : 'Unregistered item'),
            'zone'      => $zone,
            'state'     => al_state_word($d),
            'status'    => $d['status'],
            'open'      => $open,
            'staff_confirmed' => ms_staff_confirmed($d),
            'review'    => AL_REVIEW[$d['validation_status']] ?? $d['validation_status'],
            'detected'  => al_when($d['detected_at']),
            'updated'   => $d['updated_at'] ? al_when($d['updated_at']) : null,
            'snapA'     => $snapA['url'], 'snapB' => $snapB['url'],
            'snapA_rewritten' => $snapA['rewritten'] ? al_when($snapA['written_at']) : null,
            'notes'     => trim((string)$d['notes']),
            'prompts'   => [
                'recovered'         => ms_action_prompt($kind, 'recovered', $zone),
                'dismissed'         => ms_action_prompt($kind, 'dismissed', $zone),
                'confirmed_missing' => ms_action_prompt($kind, 'confirmed_missing', $zone),
            ],
            'registered' => $kind === EVENT_KIND_REGISTERED,
        ];
    }

    /** Link to this room with the current filters, some of them replaced. */
    $roomUrl = function (array $over = []) use ($roomId, $tab, $filters): string {
        $q = array_merge(['room' => $roomId, 'tab' => $tab], array_filter($filters, fn($v) => $v !== '' && $v !== 0), $over);
        return 'alerts.php?' . http_build_query(array_filter($q, fn($v) => $v !== null && $v !== '' && $v !== 0));
    };
}

/* ═══════════════════════════════ OVERVIEW DATA ═══════════════════════════════ */
if (!$room) {
    $cards = []; $disabled = [];
    $needAttention = 0; $openTotal = 0; $camsDown = 0; $camsFault = 0;
    foreach (ms_alert_rooms($monitorPdo) as $r) {
        $st = al_room_state($r);
        $r += ['state' => $st, 'latest' => ms_room_latest_event($monitorPdo, $r['room_id'])];
        if ($st['disabled']) { $disabled[] = $r; continue; }
        $open = (int)$r['open_n'];
        $openTotal += $open;
        $camsDown  += count(array_filter($st['cams'], fn($c) => $c['cond']['problem']));
        $camsFault += count(array_filter($st['cams'], fn($c) => $c['cond']['problem'] && $c['cond']['tone'] !== 'muted'));
        // Gray (detector off, no address) is idle, not a fault: only alerts and orange/red problems count.
        $r['attention'] = $open > 0 || in_array($st['tone'], ['alert', 'warn'], true);
        if ($r['attention']) $needAttention++;
        $cards[] = $r;
    }
    // Rooms with open alerts first (most first), then rooms with a camera or
    // monitoring problem, then quiet rooms; by room code within each group.
    usort($cards, fn($a, $b) =>
        [-(int)$a['open_n'], $a['state']['problems'] ? 0 : 1, $a['room_id']]
        <=> [-(int)$b['open_n'], $b['state']['problems'] ? 0 : 1, $b['room_id']]);
    $unknownRoom = $roomId !== '' ? $roomId : null;
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title><?= $room ? $e($roomId) . ' alerts' : 'Alerts' ?> | S.P.O.T.-IT</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/alerts.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  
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
      <div>
        <span class="topbar-title">Alerts</span>
        <span class="topbar-sub">By room</span>
      </div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body al-page">
<?php if (!$room): /* ═══════════════════════════ OVERVIEW ═══════════════════════════ */ ?>

      <?php if ($unknownRoom): ?>
        <p class="al-notice"><i class="fa-solid fa-circle-info"></i> There is no room <b><?= $e($unknownRoom) ?></b>. Choose one of the rooms below.</p>
      <?php endif; ?>

      <div class="al-overview-head">
        <p class="al-lead">Choose a room to review its alerts and detection history.</p>
        <dl class="al-tally" aria-label="Summary">
          <div class="<?= $needAttention ? 'is-hot' : '' ?>"><dt>Rooms needing attention</dt><dd><?= $needAttention ?></dd></div>
          <div class="<?= $openTotal ? 'is-hot' : '' ?>"><dt>Unresolved alerts</dt><dd><?= $openTotal ?></dd></div>
          <div class="<?= $camsFault ? 'is-warn' : '' ?>"><dt title="Cameras of rooms in service whose detector is off, or that are offline, reconnecting or have no address">Cameras not watching</dt><dd><?= $camsDown ?></dd></div>
        </dl>
      </div>

      <?php if (!$cards): ?>
        <div class="empty-state al-empty"><i class="fa-solid fa-door-closed"></i>
          <p>No rooms are in service yet.</p>
          <a class="btn btn-sm" href="room-setup.php"><i class="fa-solid fa-plus"></i> Set up a room</a>
        </div>
      <?php endif; ?>

      <div class="al-rooms">
        <?php foreach ($cards as $r):
          $st = $r['state']; $open = (int)$r['open_n']; $lt = $r['latest'];
          $ltOpen = $lt && in_array($lt['status'], ['pending', 'potential', 'confirmed_missing'], true); ?>
        <a class="al-room<?= $open ? ' has-alerts' : '' ?> tone-<?= $open ? 'alert' : $e($st['tone']) ?>" href="alerts.php?room=<?= urlencode($r['room_id']) ?>">
          <div class="al-room-head">
            <div class="al-room-id">
              <span class="al-room-code"><?= $e($r['room_id']) ?></span>
              <span class="al-room-floor"><?= $e($r['floor'] ?: 'Floor not set') ?></span>
            </div>
            <div class="al-room-count<?= $open ? ' is-hot' : '' ?>" title="<?= $open ?> unresolved alert<?= $open === 1 ? '' : 's' ?>">
              <b><?= $open ?></b><span class="visually-hidden"> active alert<?= $open === 1 ? '' : 's' ?></span>
            </div>
          </div>
          <div class="al-room-name"><?= $e($r['room_name']) ?></div>

          <?php $idle = stripos($st['label'], 'detector off') !== false; ?>
          <div class="al-room-state tone-<?= $e($open ? 'alert' : ($idle ? 'muted' : $st['tone'])) ?>">
            <span class="dot"></span><?php if (!$idle): ?><?= $e($st['label']) ?><span class="sep">·</span><?php endif; ?><?= $open ? $open . ' active alert' . ($open === 1 ? '' : 's') : 'No active alerts' ?>
          </div>

          <ul class="al-room-cams">
            <?php foreach ($st['cams'] as $c): ?>
              <li><span class="al-cam <?= $c['cls'] ?>"><?= $e($c['tag']) ?></span>
                  <?php if ($c['cond']['key'] !== 'detector_off'): ?><span class="al-cond tone-<?= $e($c['cond']['tone']) ?>"><?= $e($c['cond']['label']) ?></span><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>

          <div class="al-room-latest">
            <?php if ($lt): ?>
              <?= $ltOpen ? '' : '<span class="muted">Last event:</span> ' ?>
              <?= $e(al_state_word($lt)) ?> <code><?= $e($lt['object_zone']) ?></code>
              <span class="muted">· <?= $st['two'] ? $e(al_cam_tag((int)$lt['camera_no'] === 2 ? 2 : 1, true)) . ' · ' : '' ?><?= $e(al_when($lt['detected_at'])) ?></span>
            <?php else: ?>
              <span class="muted">No events recorded yet</span>
            <?php endif; ?>
          </div>

          <div class="al-room-foot">
            <span><?= $st['two'] ? '2 cameras' : '1 camera' ?><?= (int)$r['review_n'] ? ' · ' . (int)$r['review_n'] . ' awaiting review' : '' ?></span>
            <span class="go">Open <i class="fa-solid fa-arrow-right"></i></span>
          </div>
        </a>
        <?php endforeach; ?>
      </div>

      <?php if ($disabled): ?>
        <h2 class="al-section-title">Out of service</h2>
        <div class="al-rooms is-quiet">
          <?php foreach ($disabled as $r): $open = (int)$r['open_n']; ?>
          <a class="al-room tone-muted" href="alerts.php?room=<?= urlencode($r['room_id']) ?>">
            <div class="al-room-head">
              <div class="al-room-id"><span class="al-room-code"><?= $e($r['room_id']) ?></span><span class="al-room-floor"><?= $e($r['floor'] ?: 'Floor not set') ?></span></div>
              <div class="al-room-count<?= $open ? ' is-hot' : '' ?>" title="<?= $open ?> unresolved alert<?= $open === 1 ? '' : 's' ?>"><b><?= $open ?></b><span class="visually-hidden"> active alert<?= $open === 1 ? '' : 's' ?></span></div>
            </div>
            <div class="al-room-name"><?= $e($r['room_name']) ?></div>
            <div class="al-room-state tone-muted"><span class="dot"></span>Monitoring disabled</div>
            <div class="al-room-foot"><span><?= (int)$r['camera_count'] === 2 ? '2 cameras' : '1 camera' ?></span><span class="go">History <i class="fa-solid fa-arrow-right"></i></span></div>
          </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

<?php else: /* ═══════════════════════════ ONE ROOM ═══════════════════════════ */ ?>

      <nav class="al-crumbs" aria-label="Breadcrumb">
        <a href="alerts.php"><i class="fa-solid fa-arrow-left"></i> All rooms</a>
        <span>/</span><span aria-current="page"><?= $e($roomId) ?></span>
      </nav>

      <section class="al-head" aria-labelledby="alRoomName">
        <div class="al-head-top">
          <div class="al-head-id">
            <h1 class="al-hero-name" id="alRoomName"><?= $e($room['room_name']) ?></h1>
            <div class="al-head-eyebrow">
              <span class="al-head-code"><?= $e($roomId) ?></span>
              <span><?= $e($room['floor'] ?: 'Floor not set') ?></span>
              <span class="sep">·</span><span><?= $two ? '2 cameras' : '1 camera' ?></span>
              <?php if (!(int)$room['is_active']): ?><span class="sep">·</span><span>Archived room</span><?php endif; ?>
            </div>
            <div class="al-head-chips">
              <span class="al-head-status tone-<?= $e($rs['tone']) ?>"><span class="dot"></span><?= $e($rs['label']) ?></span>
              <span class="al-head-status tone-<?= $summary['open'] ? 'alert' : 'ok' ?>"><span class="dot"></span><?= $summary['open'] ? $summary['open'] . ' active alert' . ($summary['open'] === 1 ? '' : 's') : 'No active alerts' ?></span>
            </div>
          </div>
          <div class="al-hero-actions">
            <?php if ((int)$room['is_active'] && (int)$room['is_enabled']): ?>
              <a class="btn btn-sm" href="room-monitor.php?room=<?= urlencode($roomId) ?>"><i class="fa-solid fa-video"></i> Room Monitor</a>
            <?php endif; ?>
            <a class="btn btn-sm" href="<?= $e($roomUrl()) ?>"><i class="fa-solid fa-rotate"></i> Refresh</a>
          </div>
        </div>

        <?php /* One panel per configured camera; every line comes from real state. */ ?>
        <div class="al-camgrid" aria-label="Cameras">
          <?php foreach ($rs['cams'] as $c): ?>
            <div class="al-campanel <?= $c['cls'] ?>">
              <div class="al-campanel-head"><span class="al-cam <?= $c['cls'] ?>"><?= $e($c['tag']) ?></span></div>
              <dl>
                <?php foreach ($c['lines'] as $k => [$txt, $tone]): ?>
                  <div><dt><?= $e($k) ?></dt><dd class="tone-<?= $e($tone) ?>"><span class="dot"></span><?= $e($txt) ?></dd></div>
                <?php endforeach; ?>
              </dl>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if ($occluded): ?>
          <div class="al-head-note is-muted">
            <i class="fa-solid fa-hand"></i>
            <span><b>Blocked from view right now</b> (not counted as alerts):
              <?php foreach ($occluded as $i => $o): ?><?= $i ? ', ' : '' ?><code><?= $e($o['zone']) ?></code><?= $two ? ' (' . $e(al_cam_tag($o['cam'], true)) . ')' : '' ?><?php endforeach; ?></span>
          </div>
        <?php endif; ?>

      </section>

      <nav class="al-tabs" role="tablist" aria-label="Event lists">
        <?php foreach ($tabs as $k => $lbl): ?>
          <a class="al-tab<?= $tab === $k ? ' active' : '' ?>" role="tab" aria-selected="<?= $tab === $k ? 'true' : 'false' ?>"
             href="<?= $e($roomUrl(['tab' => $k, 'state' => null])) ?>"><?= $lbl ?> <span class="count"><?= $counts[$k] ?></span></a>
        <?php endforeach; ?>
      </nav>

      <form class="al-filters" method="get" action="alerts.php" aria-labelledby="alFilterTitle">
        <div class="al-filters-head">
          <span id="alFilterTitle"><i class="fa-solid fa-filter"></i> Filter events</span>
          <?php if ($filtered): ?><a href="<?= $e('alerts.php?' . http_build_query(['room' => $roomId, 'tab' => $tab])) ?>">Reset</a><?php endif; ?>
        </div>
        <input type="hidden" name="room" value="<?= $e($roomId) ?>"/>
        <input type="hidden" name="tab" value="<?= $e($tab) ?>"/>
        <div class="al-filters-row">
          <?php if ($two): ?>
          <label><span>Camera</span>
            <select name="camera">
              <option value="">All cameras</option>
              <option value="1" <?= $filters['camera'] === 1 ? 'selected' : '' ?>>LEFT / CAM01</option>
              <option value="2" <?= $filters['camera'] === 2 ? 'selected' : '' ?>>RIGHT / CAM02</option>
            </select></label>
          <?php endif; ?>
          <label><span>Equipment</span>
            <select name="zone">
              <option value="">All equipment</option>
              <?php foreach ($zones as $z): ?>
                <option value="<?= $e($z['zone']) ?>" <?= $filters['zone'] === $z['zone'] ? 'selected' : '' ?>>
                  <?= $e($z['zone']) ?><?= $z['registered'] ? '' : ' (unregistered)' ?><?= $two ? ' · ' . ((int)$z['camera_no'] === 2 ? 'RIGHT' : 'LEFT') : '' ?></option>
              <?php endforeach; ?>
            </select></label>
          <?php if ($tab === 'history'): ?>
          <label><span>State</span>
            <select name="state">
              <option value="">All states</option>
              <?php foreach (['pending' => 'Missing', 'potential' => 'Potentially lost', 'confirmed_missing' => 'Confirmed / escalated', 'recovered' => 'Recovered', 'dismissed' => 'Dismissed'] as $k => $lbl): ?>
                <option value="<?= $k ?>" <?= $filters['state'] === $k ? 'selected' : '' ?>><?= $lbl ?></option>
              <?php endforeach; ?>
            </select></label>
          <?php endif; ?>
          <label><span>Review</span>
            <select name="review">
              <option value="">Any review status</option>
              <?php foreach (['pending_review', 'needs_review', 'verified', 'rejected'] as $k): ?>
                <option value="<?= $k ?>" <?= $filters['review'] === $k ? 'selected' : '' ?>><?= AL_REVIEW[$k] ?></option>
              <?php endforeach; ?>
            </select></label>
          <label><span>From</span><input type="date" name="from" value="<?= $e($filters['from']) ?>"/></label>
          <label><span>To</span><input type="date" name="to" value="<?= $e($filters['to']) ?>"/></label>
          <button class="btn btn-sm btn-primary al-apply" type="submit">Apply</button>
        </div>
      </form>

      <section class="al-events">
        <?php if (!$events): ?>
          <div class="empty-state al-empty">
            <i class="fa-solid <?= $tab === 'active' && !$filtered ? 'fa-circle-check' : 'fa-inbox' ?>"></i>
            <p><?= $filtered ? 'No events match these filters.' : match ($tab) {
                'active'    => 'No active alerts in this room.',
                'recovered' => 'Nothing has been recovered in this room yet.',
                'dismissed' => 'No alerts were dismissed in the last ' . MS_DISMISSED_ARCHIVE_DAYS . ' days.',
                'archived'  => 'The archive is empty.',
                default     => 'No events recorded for this room yet.',
            } ?></p>
          </div>
        <?php else: ?>
        <div class="al-table-wrap">
          <table class="al-table">
            <thead><tr>
              <th>Event</th><th>Equipment</th><th>Camera</th><th>Status</th><th>Detected</th><th>Review</th><th>Evidence</th><th class="al-th-act"><span class="visually-hidden">Actions</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($events as $d):
              $id = (int)$d['detection_id']; $j = $rowsJs[$id]; $cn = (int)$d['camera_no'] === 2 ? 2 : 1; ?>
              <tr id="ev-<?= $id ?>" class="<?= $j['open'] ? 'is-open' : '' ?><?= $id === $eventId ? ' is-target' : '' ?>">
                <td class="al-td-id"><span class="al-type"><?= $j['registered'] ? 'Missing equipment' : 'Unregistered item' ?></span><small>#<?= $id ?></small></td>
                <td class="al-td-item"><?= $e($j['registered'] ? $j['item'] : $j['zone']) ?><code><?= $e($j['zone']) ?></code></td>
                <td><span class="al-cam <?= al_cam_cls($cn, $two) ?>"><?= $e(al_cam_tag($cn, $two)) ?></span></td>
                <td><span class="al-state tone-<?= al_state_tone($d['status']) ?>"><span class="dot"></span><?= $e($j['state']) ?></span>
                    <small class="al-sub"><?= $j['open'] ? 'for ' . $e(al_ago($d['detected_at'])) : ($d['updated_at'] ? 'last change ' . $e(al_when($d['updated_at'])) : '') ?></small></td>
                <td class="al-td-when"><?= $e(al_when($d['detected_at'])) ?></td>
                <td><span class="al-review is-<?= $e($d['validation_status']) ?>"><?= $e($j['review']) ?></span></td>
                <td><?php if ($j['snapA'] || $j['snapB']): ?>
                    <button type="button" class="al-thumb" onclick="alOpen(<?= $id ?>)" title="Open the evidence">
                      <?php if ($j['snapA']): ?><img src="<?= $e($j['snapA']) ?>" alt="Snapshot of event <?= $id ?>" loading="lazy" onerror="this.replaceWith(document.createTextNode('Image missing'))"/><?php else: ?>B only<?php endif; ?>
                    </button>
                  <?php else: ?><span class="al-sub">No snapshot</span><?php endif; ?></td>
                <td class="al-td-act"><button type="button" class="btn btn-sm<?= $j['open'] ? ' btn-primary' : '' ?>" onclick="alOpen(<?= $id ?>)"><?= $j['open'] ? 'Review' : 'Details' ?></button></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if (count($events) >= 300): ?><p class="al-sub al-more">Showing the newest 300. Narrow the dates to see older events.</p><?php endif; ?>
        <?php endif; ?>
      </section>

      <?php if ($listings || $lostPosts): ?>
      <section class="al-listings">
        <h2 class="al-section-title">Student reports for <?= $e($roomId) ?></h2>
        <p class="al-sub">Found-item reports that name this room and are still open, and students' lost-item posts that name it as the last room (last 30 days). They are not counted as alerts.</p>
        <ul>
          <?php foreach ($lostPosts as $lp): ?>
          <li>
            <span class="al-l-kind is-lost">Lost item</span>
            <a href="forum.php?post=<?= (int)$lp['id'] ?>"><?= $e($lp['title']) ?></a>
            <span class="al-sub"><?= $e($lp['author_name']) ?> · posted <?= $e(al_when($lp['created_at'])) ?> · Social Feed</span>
          </li>
          <?php endforeach; ?>
          <?php foreach ($listings as $l): ?>
          <li>
            <span class="al-l-kind"><?= $l['category'] === 'found_item' ? 'Found item' : 'Lost item' ?></span>
            <a href="lost-thread.php"><?= $e($l['title']) ?></a>
            <span class="al-sub"><?= $e($l['author_name']) ?> · <?= $e(al_when($l['seen_at'] ?: $l['created_at'])) ?>
              <?php if ($l['category'] === 'found_item'): ?> · <?= (int)$l['at_dispensing'] ? 'at the Dispensing Room' : ($l['dropoff_at'] ? 'to be brought ' . $e(al_when($l['dropoff_at'])) : 'not yet at the Dispensing Room') ?><?php endif; ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>

<?php endif; ?>
    </div>
  </div>
</div>

<?php if ($room): /* ══════ REVIEW WINDOW ══════ */ ?>
<div class="modal-overlay" id="evModal" onclick="if(event.target===this)closeModal('evModal')">
  <div class="modal-box al-modal" role="dialog" aria-modal="true" aria-labelledby="evTitle">
    <div class="modal-head">
      <div class="modal-title" id="evTitle">Event</div>
      <div class="modal-close" onclick="closeModal('evModal')" role="button" aria-label="Close"><i class="fa-solid fa-xmark"></i></div>
    </div>
    <div class="modal-body">
      <dl class="al-ev-facts" id="evFacts"></dl>
      <div class="al-snaps">
        <figure id="evSnapA"></figure>
        <figure id="evSnapB"></figure>
      </div>
      <p class="al-ev-warn" id="evRewritten" hidden></p>
      <details class="al-ev-notes" id="evNotesWrap" hidden><summary>Notes so far</summary><pre id="evNotes"></pre></details>

      <div id="evOpenBlock">
        <p class="al-ev-check">Check the room before acting: the item is not in its zone, it was not just moved, and the camera view is not blocked.</p>
        <div class="form-group">
          <label class="form-label" for="evNote">Your note (optional)</label>
          <textarea class="form-control" id="evNote" rows="2" placeholder="What you found in the room"></textarea>
        </div>
        <p class="al-ev-hint" id="evHint"></p>
        <div class="modal-actions">
          <button class="modal-btn dismiss" type="button" onclick="alAct('dismissed')" title="Close this alert as a false alarm. It moves to Dismissed, then to the archive after <?= MS_DISMISSED_ARCHIVE_DAYS ?> days."><i class="fa-solid fa-ban"></i> Dismiss</button>
          <button class="modal-btn recover" type="button" onclick="alAct('recovered')"><i class="fa-solid fa-circle-check"></i> Recovered</button>
          <button class="modal-btn confirm" type="button" id="evConfirmBtn" onclick="alAct('confirmed_missing')"><i class="fa-solid fa-triangle-exclamation"></i> Confirm missing</button>
        </div>
      </div>

      <div id="evClosedBlock">
        <p class="al-ev-check">This event is closed. You can still record your review of it.</p>
        <div class="modal-actions al-review-btns">
          <button class="modal-btn" type="button" onclick="alReview('verified')"><i class="fa-solid fa-circle-check"></i> Verified</button>
          <button class="modal-btn" type="button" onclick="alReview('rejected')"><i class="fa-solid fa-ban"></i> False alarm</button>
          <button class="modal-btn" type="button" onclick="alReview('needs_review')"><i class="fa-solid fa-flag"></i> Needs review</button>
        </div>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<?php if ($room): ?>
<script>
const AL_EVENTS = <?= json_encode((object)$rowsJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let alCurrent = null;

// Like spotitFetch, but a refusal (HTTP 4xx with a JSON reason) keeps its message
// instead of becoming null, so the toast can say why nothing was saved.
async function alPost(url, opts) {
  try {
    const res = await fetch(url, { ...opts, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' } });
    return await res.json().catch(() => ({ success: false, message: `The server answered ${res.status} without a reason.` }));
  } catch (e) {
    return { success: false, message: 'Could not reach the server. Check the connection and try again.' };
  }
}

function alEsc(s) { return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

function alSnap(fig, url, label, emptyText, caption) {
  fig.innerHTML = url
    ? `<button type="button" class="al-snap-img" title="Open full size"><img src="${alEsc(url)}" alt="${alEsc(label)}"/></button><figcaption>${alEsc(label)}</figcaption>`
    : `<div class="al-snap-empty">${alEsc(emptyText)}</div><figcaption>${alEsc(label)}</figcaption>`;
  const btn = fig.querySelector('.al-snap-img');
  if (btn) {
    btn.addEventListener('click', () => spotitOpenImage(url, `${label} · ${caption}`));
    btn.querySelector('img').addEventListener('error', () => { fig.querySelector('.al-snap-img').outerHTML = '<div class="al-snap-empty">The image could not be loaded</div>'; });
  }
}

function alOpen(id) {
  const ev = AL_EVENTS[id];
  if (!ev) return;
  alCurrent = ev;
  document.getElementById('evTitle').textContent = `Event #${ev.id} · ${ev.zone}`;
  const facts = [
    ['Room', ev.room], ['Camera', ev.camera], ['Equipment', ev.item], ['ROI label', ev.zone],
    ['State', ev.state], ['Detected', ev.detected], ['Last change', ev.updated || '—'], ['Review', ev.review],
  ];
  document.getElementById('evFacts').innerHTML = facts.map(([k, v]) => `<div><dt>${k}</dt><dd>${alEsc(v)}</dd></div>`).join('');
  const cap = `#${ev.id} ${ev.zone} · ${ev.room} ${ev.camera}`;
  alSnap(document.getElementById('evSnapA'), ev.snapA, 'Snapshot A: item gone', 'No detection snapshot stored', cap);
  // A recovered event's Snapshot B is the frame of the item back in its zone.
  alSnap(document.getElementById('evSnapB'), ev.snapB,
    ev.status === 'recovered' ? 'Snapshot B: item back (recovered)' : 'Snapshot B: later interaction',
    ev.status === 'recovered' ? 'No recovered snapshot' : 'No follow-up snapshot', cap);
  const rw = document.getElementById('evRewritten');
  rw.hidden = !ev.snapA_rewritten;
  rw.textContent = ev.snapA_rewritten ? `Snapshot A's file was written at ${ev.snapA_rewritten}, not at the time of this event, so it may show a later moment.` : '';
  document.getElementById('evNotesWrap').hidden = !ev.notes;
  document.getElementById('evNotes').textContent = ev.notes;

  document.getElementById('evOpenBlock').hidden = !ev.open;
  document.getElementById('evClosedBlock').hidden = ev.open;
  document.getElementById('evNote').value = '';
  document.getElementById('evHint').textContent = !ev.open ? '' : (ev.registered
    ? 'Registered lab equipment: "Recovered" returns it to the lab. It is not added to Lost & Found.'
    : 'Unregistered item: "Recovered" means it was found again. It goes to the Dispensing Room and is listed in Lost & Found for its owner to claim.');
  // Already confirmed by a person: confirming again adds nothing.
  document.getElementById('evConfirmBtn').hidden = ev.status === 'confirmed_missing' && ev.staff_confirmed;
  openModal('evModal');
}

function alReloadWithout() {
  const url = new URL(location.href);
  url.searchParams.delete('event');
  location.href = url.toString();
}

async function alAct(status) {
  const ev = alCurrent;
  if (!ev) return;
  const titles = { dismissed: 'Dismiss this alert?', recovered: 'Item recovered?', confirmed_missing: 'Confirm missing?' };
  if (!(await spotitConfirm(ev.prompts[status] || '', { title: titles[status], ok: 'Confirm', cancel: 'Go back', danger: status === 'confirmed_missing' }))) return;
  const r = await alPost('../auth/update_event_status.php', {
    method: 'POST',
    body: new URLSearchParams({ detection_id: ev.id, status, notes: document.getElementById('evNote').value.trim() }),
  });
  if (r && r.success) {
    const done = { dismissed: 'Alert dismissed. It is now under Dismissed.', confirmed_missing: 'Recorded as confirmed missing.' };
    showToast(status === 'confirmed_missing' ? 'warn' : 'success', (status === 'recovered' && r.message) || done[status] || 'Saved.');
    closeModal('evModal');
    setTimeout(alReloadWithout, 900);
  } else {
    showToast('error', (r && r.message) || 'The change was not saved.');
  }
}

async function alReview(value) {
  const ev = alCurrent;
  if (!ev) return;
  const r = await alPost('../auth/validate_detection.php', {
    method: 'POST',
    body: new URLSearchParams({ detection_id: ev.id, validation_status: value }),
  });
  if (r && r.success) {
    showToast('success', 'Review saved.');
    closeModal('evModal');
    setTimeout(alReloadWithout, 700);
  } else {
    showToast('error', (r && r.message) || 'The review was not saved.');
  }
}

// Opened from a notification (?event=<id>): show that event.
(function () {
  const id = <?= (int)$eventId ?>;
  if (!id) return;
  const row = document.getElementById('ev-' + id);
  if (row) { row.scrollIntoView({ block: 'center' }); alOpen(id); }
  else showToast('info', `Event #${id} is not listed here. It may belong to another room or be filtered out.`);
})();
</script>
<?php endif; ?>
</body>
</html>
