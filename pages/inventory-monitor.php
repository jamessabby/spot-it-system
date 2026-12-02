<?php
/**
 * S.P.O.T.-IT — Inventory Monitor
 * pages/inventory-monitor.php
 *
 *  - Room cards (like Room Cameras): pick a room.
 *  - Equipment status of the chosen room: every registered item, per camera.
 *    Live (PRESENT / checking / OCCLUDED / MISSING) only while that camera's
 *    detector is reporting; otherwise the last recorded state from the database,
 *    because the live-state file is left behind when a detector stops.
 *  - Event log below: the existing logbook, for the chosen room or all rooms.
 *    Opens on Everything + All time, so resolved events still show.
 *  - Export to CSV with the same filters (auth/export_inventory_log.php).
 *
 * "Occluded" is a live detector state only (held for seconds, never written to
 * the database), so it appears in the equipment status, never in the log.
 *
 * No SQL here: services/monitoring/db.php (shared with the CSV export).
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();
$active_page = 'inventory';
$user_role   = $_SESSION['user_role'] ?? 'admin';

$statusSel = $_GET['status'] ?? 'all';
$statusMap = [
    'all'       => [],
    'open'      => ['pending', 'potential', 'confirmed_missing'],   // still missing, not resolved
    'recovered' => ['recovered'],
    'dismissed' => ['dismissed'],
];
if (!isset($statusMap[$statusSel])) $statusSel = 'all';
$period = in_array($_GET['period'] ?? '', ['today', 'week', 'month', 'date', 'all'], true) ? $_GET['period'] : 'all';
$date   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
$room   = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_GET['room'] ?? '')));

$rooms = array_values(array_filter(ms_rooms_for_list($monitorPdo), fn($r) => $r['is_active'] && $r['is_enabled']));
$roomRow = null;
foreach ($rooms as $r) if ($r['room_id'] === $room) $roomRow = $r;
if ($room !== '' && !$roomRow) $room = '';           // unknown / out-of-service room: show all rooms
$two = $roomRow && (int)$roomRow['camera_count'] === 2;

$camera    = $two && in_array((int)($_GET['camera'] ?? 0), [1, 2], true) ? (int)$_GET['camera'] : 0;
$equipment = '';   // equipment filter removed from the page

[$from, $to] = ms_inv_period($period, $date);
$rows      = ms_inventory_log($monitorPdo, $statusMap[$statusSel], $from, $to, $room, 500, $camera, $equipment);
$openByRoom = ms_open_alert_counts_by_room($monitorPdo);
$tone  = ['pending' => 'alert', 'potential' => 'alert', 'confirmed_missing' => 'alert', 'recovered' => 'ok', 'dismissed' => 'muted'];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dur = function (string $start, ?string $end): string {
    $m = max(0, (int)floor(((($end ? strtotime($end) : time())) - strtotime($start)) / 60));
    if ($m < 60) return $m . ' min';
    if ($m < 1440) return floor($m / 60) . ' h ' . ($m % 60) . ' min';
    return floor($m / 1440) . ' d ' . floor(($m % 1440) / 60) . ' h';
};

// ── Equipment status of the chosen room ──────────────────────────────────────
$equipGroups = [];
if ($roomRow) {
    $openRows = ms_inventory_log($monitorPdo, $statusMap['open'], '1970-01-01 00:00:00', '2999-12-31 23:59:59', $room, 500);
    $openByZone = [];
    foreach ($openRows as $o) $openByZone[$o['object_zone']] ??= $o;     // newest first
    $live = detector_room_live_state($room);
    $equipAll = ms_room_equipment($monitorPdo, $room);
    foreach ($two ? [1, 2] : [1] as $cn) {
        $online = detector_health(detector_key($room, $cn))['online'];
        $items = [];
        foreach ($equipAll as $q) {
            if (((int)$q['camera_no'] === 2 ? 2 : 1) !== $cn) continue;
            $z = $q['roi_label'];
            $open = $openByZone[$z] ?? null;
            if ($online && isset($live[$z]) && (int)($live[$z]['camera'] ?? 1) === $cn) {
                $st = strtoupper((string)($live[$z]['state'] ?? ''));
                [$label, $t] = match (true) {
                    !empty($live[$z]['is_missing']) => ['Missing', 'alert'],
                    $st === 'OCCLUDED'              => ['Occluded', 'info'],
                    $st === 'ABSENT'                => ['Checking', 'warn'],
                    default                         => ['Present', 'ok'],
                };
            } elseif ($open) {
                [$label, $t] = ['Missing', 'alert'];
            } else {
                [$label, $t] = ['No open event', 'muted'];
            }
            $items[] = ['zone' => $z, 'name' => $q['item_name'], 'label' => $label, 'tone' => $t,
                        'since' => $open ? $dur($open['detected_at'], null) : null];
        }
        $equipGroups[] = ['n' => $cn, 'online' => $online, 'items' => $items,
                          'tag' => $two ? ($cn === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : 'CAM01',
                          'cls' => $two ? ($cn === 2 ? 'is-r' : 'is-l') : ''];
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Inventory Monitor | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/room-list.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/inventory.css') ?>"/>
  
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Inventory Monitor</span><span class="topbar-sub">By room</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body inv-page">
      <?php if (!$roomRow): ?>
      <div class="pg-bar">
        <p>Open a room to see only its log records. Every room's records are listed together below.</p>
        <div class="pg-actions"><button class="btn btn-sm" onclick="openModal('exportModal')"><i class="fa-solid fa-file-csv"></i> Export to CSV</button></div>
      </div>

      <?php /* Room cards: same look as Room Cameras. Each opens that room's own log. */ ?>
      <div class="rl-grid inv-rooms">
        <?php if (!$rooms): ?><div class="empty-state rl-empty"><i class="fa-solid fa-door-closed"></i><p>No rooms are in service.</p></div><?php endif; ?>
        <?php foreach ($rooms as $r):
          $rid = $r['room_id']; $open = (int)($openByRoom[$rid] ?? 0); $zc = array_sum(ms_zone_counts($monitorPdo, $rid));
          $r2 = (int)$r['camera_count'] === 2; ?>
        <a class="rl-card inv-room-card tone-<?= $open ? 'alert' : 'ok' ?>" href="?<?= $e(http_build_query(['room' => $rid])) ?>">
          <div class="rl-card-top">
            <span class="rl-code"><?= $e($rid) ?></span>
            <span class="status-pill tone-<?= $open ? 'alert' : 'muted' ?>"><span class="dot"></span><?= $open ? $open . ' open event' . ($open === 1 ? '' : 's') : 'No open events' ?></span>
          </div>
          <div class="rl-name"><?= $e($r['room_name']) ?></div>
          <dl class="rl-facts">
            <div><dt>Floor</dt><dd title="<?= $e($r['floor'] ?: '') ?>"><?= $e(ms_parse_room_code($rid)['floor_short'] ?? ($r['floor'] ?: '—')) ?></dd></div>
            <div><dt>Items watched</dt><dd><?= $zc ?></dd></div>
            <div><dt>Cameras</dt><dd><?= $r2 ? '2' : '1' ?></dd></div>
          </dl>
          <span class="rl-go">View log records <i class="fa-solid fa-arrow-right"></i></span>
        </a>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <nav class="inv-crumbs" aria-label="Breadcrumb">
        <a href="inventory-monitor.php"><i class="fa-solid fa-arrow-left"></i> All rooms</a>
        <span>/</span><span aria-current="page"><?= $e($room) ?></span>
      </nav>
      <header class="inv-room-head">
        <div>
          <h1 class="inv-room-name"><?= $e($roomRow['room_name']) ?></h1>
          <div class="inv-room-meta">
            <span class="inv-room"><?= $e($room) ?></span>
            <span><?= $e($roomRow['floor'] ?: 'Floor not set') ?></span><span class="sep">·</span><span><?= $two ? '2 cameras' : '1 camera' ?></span>
          </div>
        </div>
        <div class="pg-actions">
          <a class="inv-link" href="room-monitor.php?room=<?= urlencode($room) ?>"><i class="fa-solid fa-video"></i> Open live feed</a>
          <button class="btn btn-sm" onclick="openModal('exportModal')"><i class="fa-solid fa-file-csv"></i> Export to CSV</button>
        </div>
      </header>

      <?php /* Equipment status of this room, one group per camera. */ ?>
      <section class="inv-equip" id="equipment">
        <div class="inv-sec-head">
          <h2 class="inv-sec-title">Equipment status</h2>
        </div>
        <div class="inv-equip-grid">
          <?php foreach ($equipGroups as $g): ?>
          <div class="inv-equip-cam <?= $g['cls'] ?>">
            <div class="inv-equip-cam-head">
              <span class="inv-cam <?= $g['cls'] ?: 'is-one' ?>"><?= $e($g['tag']) ?></span>
              <span class="inv-src"><?= $g['online'] ? '<span class="dot is-live"></span>Live from the detector' : 'Detector off: last recorded state' ?></span>
            </div>
            <?php if (!$g['items']): ?>
              <p class="inv-sub inv-equip-empty">No equipment registered for this camera. <a href="camera-setup.php?room=<?= urlencode($room) ?>">Register zones in Camera Setup</a>.</p>
            <?php else: ?>
            <ul class="inv-equip-list">
              <?php foreach ($g['items'] as $it): ?>
              <li>
                <span class="inv-eq-name"><?= $e($it['name'] ?: $it['zone']) ?><code><?= $e($it['zone']) ?></code></span>
                <span class="inv-eq-state tone-<?= $e($it['tone']) ?>"><span class="dot"></span><?= $e($it['label']) ?><?= $it['since'] && $it['tone'] !== 'ok' ? '<small>for ' . $e($it['since']) . '</small>' : '' ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <section class="inv-log">
        <div class="inv-sec-head">
          <h2 class="inv-sec-title"><?= $room ? 'Log records' : 'Event log · All' ?></h2>
        </div>
        <form class="inv-filters" method="get" id="invFilters">
          <input type="hidden" name="room" value="<?= $e($room) ?>"/>
          <label><span>Status</span>
            <select name="status" onchange="this.form.submit()">
              <?php foreach (['all' => 'Everything', 'open' => 'Missing (still open)', 'recovered' => 'Recovered', 'dismissed' => 'Dismissed'] as $k => $l): ?>
                <option value="<?= $k ?>"<?= $statusSel === $k ? ' selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select></label>
          <label><span>Period</span>
            <select name="period" onchange="document.getElementById('dateWrap').hidden=this.value!=='date'; if(this.value!=='date') this.form.submit()">
              <?php foreach (['all' => 'All time', 'today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'date' => 'A specific date'] as $k => $l): ?>
                <option value="<?= $k ?>"<?= $period === $k ? ' selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select></label>
          <label id="dateWrap"<?= $period === 'date' ? '' : ' hidden' ?>><span>Date</span>
            <input type="date" name="date" value="<?= $e($date) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()"/></label>
          <?php if ($two): ?>
          <label><span>Camera</span>
            <select name="camera" onchange="this.form.submit()">
              <?php foreach ([0 => 'All cameras', 1 => 'LEFT / CAM01', 2 => 'RIGHT / CAM02'] as $k => $l): ?>
                <option value="<?= $k ?>"<?= $camera === $k ? ' selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select></label>
          <?php endif; ?>
          <div class="inv-count"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?><?= count($rows) === 500 ? ' (latest 500 — export for all)' : '' ?></div>
        </form>

        <div class="inv-table-wrap">
          <table class="inv-table">
            <thead><tr><th>When</th><?php if (!$room): ?><th>Room</th><?php endif; ?><th>Camera</th><th>Item / zone</th><th>Status</th><th>Evidence</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="7" class="inv-empty"><i class="fa-solid fa-clipboard-check"></i> Nothing to show for these filters.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r):
              $isOpen = in_array($r['status'], ['pending', 'potential', 'confirmed_missing'], true);
              $snapA = ms_snapshot_url($r['snapshot_path']); $snapB = ms_snapshot_url($r['snapshot_path_b']); ?>
              <tr>
                <td><div class="inv-when"><?= $e(date('M j, Y', strtotime($r['detected_at']))) ?></div><div class="inv-sub"><?= $e(date('g:i A', strtotime($r['detected_at']))) ?></div></td>
                <?php if (!$room): ?><td><span class="inv-room"><?= $e($r['room_id']) ?></span></td><?php endif; ?>
                <td><?php $cl = ms_camera_label($r); ?><?= $cl !== '' ? '<span class="inv-cam is-' . ((int)$r['camera_no'] === 2 ? 'r' : 'l') . '">' . ((int)$r['camera_no'] === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') . '</span>' : '<span class="inv-sub">CAM01</span>' ?></td>
                <td><?= $e($r['object_zone'] ?: ($r['object_type'] ?: '—')) ?></td>
                <td><span class="status-pill tone-<?= $tone[$r['status']] ?? 'muted' ?>"><span class="dot"></span><?= $e(MS_INV_STATUS[$r['status']] ?? $r['status']) ?></span></td>
                <td>
                  <?php /* A = frame saved when the item was confirmed missing; B = a later frame when someone touched the zone. */ ?>
                  <div class="inv-thumbs">
                  <?php foreach (['A' => [$snapA, 'Item gone'], 'B' => [$snapB, $r['status'] === 'recovered' ? 'Item back (recovered)' : 'Later interaction']] as $k => [$u, $cap]): if (!$u) continue; ?>
                    <button type="button" class="inv-thumb" title="<?= $e($cap) ?>: open full size"
                            onclick="spotitOpenImage('<?= $e($u) ?>','<?= $e($cap . ' · ' . $r['room_id'] . ' ' . ($r['object_zone'] ?: '')) ?>')">
                      <img src="<?= $e($u) ?>" alt="<?= $e($cap) ?>" loading="lazy" onerror="this.parentElement.classList.add('is-broken')"/>
                      <?php if ($snapA && $snapB): ?><span><?= $k ?></span><?php endif; ?>
                    </button>
                  <?php endforeach; ?>
                  </div>
                  <?php if (!$snapA && !$snapB): ?><span class="inv-sub">—</span><?php endif; ?>
                </td>
                <td><?php if ($isOpen): ?><a class="btn-claim" href="alerts.php?room=<?= urlencode($r['room_id']) ?>&amp;event=<?= (int)$r['detection_id'] ?>">Review</a><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  </div>
</div>

<?php /* Export */ ?>
<div class="modal-overlay" id="exportModal" onclick="if(event.target===this)closeModal('exportModal')">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head"><div class="modal-title">Export to CSV</div><div class="modal-close" onclick="closeModal('exportModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <form class="modal-body inv-export" action="../auth/export_inventory_log.php" method="get">
      <fieldset><legend>Include</legend>
        <?php foreach (['open' => 'Missing (still open)', 'recovered' => 'Recovered', 'dismissed' => 'Dismissed'] as $k => $l): ?>
          <label><input type="checkbox" name="status[]" value="<?= $k ?>" <?= $k === 'open' ? 'checked' : '' ?>/> <?= $l ?></label>
        <?php endforeach; ?>
      </fieldset>
      <fieldset><legend>Period</legend>
        <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'date' => 'A specific date', 'all' => 'All time'] as $k => $l): ?>
          <label><input type="radio" name="period" value="<?= $k ?>" <?= $k === 'today' ? 'checked' : '' ?> onchange="document.getElementById('expDate').hidden=this.value!=='date'"/> <?= $l ?></label>
        <?php endforeach; ?>
        <input type="date" name="date" id="expDate" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" hidden/>
      </fieldset>
      <label class="inv-export-room"><span>Room</span>
        <select name="room"><option value="">All rooms</option>
          <?php foreach ($rooms as $r): ?><option value="<?= $e($r['room_id']) ?>"<?= $room === $r['room_id'] ? ' selected' : '' ?>><?= $e($r['room_id']) ?> — <?= $e($r['room_name']) ?></option><?php endforeach; ?>
        </select></label>
      <label class="inv-export-room"><span>Camera</span>
        <select name="camera"><option value="0">All cameras</option><option value="1">LEFT · Camera 1</option><option value="2">RIGHT · Camera 2</option></select></label>
      <p class="inv-export-note">Opens in Excel. The file starts with a title block (period, filters, who exported it), then one row per event.</p>
      <div class="modal-actions">
        <button type="button" class="modal-btn dismiss" onclick="closeModal('exportModal')">Cancel</button>
        <button type="submit" class="modal-btn recover" onclick="setTimeout(()=>closeModal('exportModal'),300)"><i class="fa-solid fa-download"></i> Download</button>
      </div>
    </form>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
// Keeps the equipment status and the log current; skipped while a dialog, the
// image viewer or a filter dropdown is in use.
setInterval(() => {
  if (document.hidden) return;
  if (document.querySelector('.modal-overlay.open, .spotit-lightbox.open')) return;
  if (document.activeElement && document.activeElement.closest('#invFilters')) return;
  location.reload();
}, 20000);
// Old notification links pointed here with #alerts — show the open items.
if (location.hash === '#alerts' && !location.search) location.replace('?status=open&period=all');
</script>
</body>
</html>
