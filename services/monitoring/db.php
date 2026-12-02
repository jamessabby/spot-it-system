<?php
/**
 * S.P.O.T.-IT — Monitoring Service DB
 * Database: spotit_monitor_db
 * Tables:   rooms, registered_lab_items, detections, monitoring_logs
 *
 * MICROSERVICES: This file only connects to spotit_monitor_db.
 */
require_once __DIR__ . '/../../config/env.php';

function getMonitorDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . MONITOR_DB_NAME . ";charset=utf8mb4",
                MONITOR_DB_USER,
                MONITOR_DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Monitor DB connection failed']);
            exit();
        }
    }
    return $pdo;
}

// ── Detection timer stage helper ──────────────────────────────────────────────
// Single definition lives in auth/event_kinds.php (pure functions, no DB access).
// Loaded here because auth/ingest_detection.php and auth/escalate_detections.php
// include only this file, not the full service_bootstrap.php; require_once keeps one definition.
require_once __DIR__ . '/../../auth/event_kinds.php';

/**
 * Admin dashboard KPI cards, with the scope of each number stated (WEB-14).
 */
function ms_dashboard_kpis(PDO $monitorPdo): array
{
    $open = "d.status IN ('pending','potential','confirmed_missing')";
    $review = "d.validation_status IN ('pending_review','needs_review')";
    $row = $monitorPdo->query("
        SELECT
          SUM($open)                                                       AS open_all,
          SUM($open AND r.is_enabled = 1 AND r.is_active = 1)              AS open_enabled,
          SUM($open AND d.detected_at < NOW() - INTERVAL 1 DAY)            AS open_stale,
          SUM($review AND $open)                                           AS review_open,
          SUM($review AND d.status IN ('recovered','dismissed'))           AS review_closed,
          SUM(DATE(d.detected_at) = CURDATE())                             AS today
        FROM detections d
        LEFT JOIN rooms r ON r.room_id = d.room_id
        WHERE d.is_removed = 0
    ")->fetch() ?: [];
    $rooms = (int) $monitorPdo->query(
        "SELECT COUNT(*) FROM rooms WHERE is_active = 1 AND is_enabled = 1"
    )->fetchColumn();
    return [
        'rooms'         => $rooms,
        'open'          => (int) ($row['open_all'] ?? 0),
        'open_enabled'  => (int) ($row['open_enabled'] ?? 0),
        'open_stale'    => (int) ($row['open_stale'] ?? 0),
        'review_open'   => (int) ($row['review_open'] ?? 0),
        'review_closed' => (int) ($row['review_closed'] ?? 0),
        'today'         => (int) ($row['today'] ?? 0),
    ];
}

/**
 * Admin Overview figures, scoped like the Alerts page so the
 * numbers agree: rooms in service (is_active + is_enabled, never DESK), open
 * events and open events awaiting review in those rooms, and events detected
 * today in any real room. ms_dashboard_kpis() above is left unchanged for
 * any other caller.
 */
function ms_overview_kpis(PDO $pdo): array
{
    $inService = "r.is_active = 1 AND r.is_enabled = 1 AND r.room_id <> 'DESK'";
    $open      = "d.status IN " . MS_OPEN_STATUSES;
    $row = $pdo->query("
        SELECT
          SUM($open AND $inService)                                                         AS open_n,
          SUM($open AND $inService AND d.validation_status IN ('pending_review','needs_review')) AS review_n,
          SUM(DATE(d.detected_at) = CURDATE() AND d.room_id <> 'DESK')                      AS today_n
        FROM detections d
        LEFT JOIN rooms r ON r.room_id = d.room_id
        WHERE d.is_removed = 0
    ")->fetch() ?: [];
    $rooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms r WHERE $inService")->fetchColumn();
    return ['rooms' => $rooms, 'open' => (int)($row['open_n'] ?? 0),
            'review' => (int)($row['review_n'] ?? 0), 'today' => (int)($row['today_n'] ?? 0)];
}

/** Rooms in service for the Overview, with their newest event (any status). */
function ms_overview_rooms(PDO $pdo): array
{
    return $pdo->query(
        "SELECT r.room_id, r.room_name, r.floor, r.camera_count, r.camera_ip, r.camera2_ip, r.monitoring_status,
                (SELECT MAX(d.detected_at) FROM detections d WHERE d.room_id = r.room_id AND d.is_removed = 0) AS last_event_at
           FROM rooms r
          WHERE r.is_active = 1 AND r.is_enabled = 1 AND r.room_id <> 'DESK'
          ORDER BY r.room_id"
    )->fetchAll();
}

/** Newest detection events of real rooms, with room name, camera count and item name. */
function ms_overview_recent_events(PDO $pdo, int $limit = 5, bool $todayAndYesterday = false): array
{
    return $pdo->query(
        "SELECT d.detection_id, d.room_id, d.camera_no, d.object_type, d.object_zone, d.status, d.verified_by,
                d.validation_status, d.detected_at, d.snapshot_path, r.room_name, r.camera_count,
                (SELECT li.item_name FROM registered_lab_items li
                  WHERE li.room_id = d.room_id AND li.roi_label = d.object_zone LIMIT 1) AS item_name
           FROM detections d
           LEFT JOIN rooms r ON r.room_id = d.room_id
          WHERE d.is_removed = 0 AND d.room_id <> 'DESK'"
          . ($todayAndYesterday ? " AND d.detected_at >= CURDATE() - INTERVAL 1 DAY" : '') . "
          ORDER BY d.detected_at DESC, d.detection_id DESC
          LIMIT " . max(1, min($limit, 50))
    )->fetchAll();
}

/** Open events in rooms in service, newest first (the Overview's "Needs attention"). */
function ms_overview_open_events(PDO $pdo, int $limit = 4): array
{
    return $pdo->query(
        "SELECT d.detection_id, d.room_id, d.camera_no, d.object_zone, d.status, d.verified_by, d.detected_at, r.camera_count
           FROM detections d
           JOIN rooms r ON r.room_id = d.room_id
          WHERE d.is_removed = 0 AND d.status IN " . MS_OPEN_STATUSES . "
            AND r.is_active = 1 AND r.is_enabled = 1 AND r.room_id <> 'DESK'
          ORDER BY d.detected_at DESC, d.detection_id DESC
          LIMIT " . max(1, min($limit, 20))
    )->fetchAll();
}

/**
 * Per-room count of unresolved CCTV alerts — WEB-05 (Option A): the Admin
 * Dashboard's Room Status table shows this as "Open Alerts" instead of the
 * ambiguous "Deviation" column, and links straight to this same set on
 * alerts.php?scope=cctv&room=<id>. Same status list as ms_dashboard_kpis()'s
 * $open, kept here instead of re-typing it, specifically so the two numbers
 * cannot drift apart: pending/potential/confirmed_missing are "unresolved",
 * recovered/dismissed are not, regardless of which page is asking.
 *
 * @return array<string,int> room_id => open alert count (rooms with zero are
 *                            simply absent — callers should default to 0)
 */
function ms_open_alert_counts_by_room(PDO $monitorPdo): array
{
    $rows = $monitorPdo->query("
        SELECT room_id, COUNT(*) AS n
        FROM detections
        WHERE status IN ('pending','potential','confirmed_missing') AND is_removed = 0
        GROUP BY room_id
    ")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[$r['room_id']] = (int) $r['n'];
    }
    return $out;
}

/**
 * Every room except the DESK sandbox, for the Room Cameras list.
 * Grouped by the caller: active (in service), inactive (taken out of service,
 * is_enabled = 0) and archived (soft-deleted, is_active = 0).
 */
function ms_rooms_for_list(PDO $monitorPdo): array
{
    return $monitorPdo->query("
        SELECT room_id, room_name, floor, room_type, camera_ip, camera2_ip, camera_count, baseline_count,
               monitoring_status, last_calibrated, is_active, is_enabled
          FROM rooms
         WHERE room_id <> 'DESK'
         ORDER BY room_id
    ")->fetchAll();
}

// ── Inventory logbook ───────────────────────────────────────────
// One definition of the statuses, period filter and query, shared by
// pages/inventory-monitor.php and auth/export_inventory_log.php so the screen
// and the exported file can never disagree.

/** detections.status => plain-language label used on screen and in CSV. */
const MS_INV_STATUS = [
    // The three open stages show as one "Missing". They stay
    // separate in the database: the detector posts 'pending' and the 30/60-min
    // escalation moves an event to 'potential' and 'confirmed_missing'.
    'pending'           => 'Missing',
    'potential'         => 'Missing',
    'confirmed_missing' => 'Missing',
    'recovered'         => 'Recovered',   // seen missing, then detected back in its zone
    'dismissed'         => 'Dismissed',
];

/** [from, to] datetimes for today | week | month | date(Y-m-d) | all. */
function ms_inv_period(string $period, ?string $date = null): array
{
    $today = date('Y-m-d');
    return match ($period) {
        'today' => ["$today 00:00:00", "$today 23:59:59"],
        'week'  => [date('Y-m-d 00:00:00', strtotime('monday this week')), "$today 23:59:59"],
        'month' => [date('Y-m-01 00:00:00'), "$today 23:59:59"],
        'date'  => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)
                    ? ["$date 00:00:00", "$date 23:59:59"] : ["$today 00:00:00", "$today 23:59:59"],
        default => ['1970-01-01 00:00:00', '2999-12-31 23:59:59'],
    };
}

/** Detection rows for the logbook. $statuses empty = every status. */
function ms_inventory_log(PDO $pdo, array $statuses, string $from, string $to, string $room = '', int $limit = 1000,
                          int $camera = 0, string $equipment = ''): array
{
    $statuses = array_values(array_intersect($statuses, array_keys(MS_INV_STATUS)));
    $where  = ['d.is_removed = 0', 'd.detected_at BETWEEN ? AND ?'];
    $params = [$from, $to];
    if ($statuses) { $where[] = 'd.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')'; $params = array_merge($params, $statuses); }
    if ($room !== '') { $where[] = 'd.room_id = ?'; $params[] = $room; }
    // one history per room, filterable by camera side and zone.
    if (in_array($camera, [1, 2], true)) { $where[] = 'd.camera_no = ?'; $params[] = $camera; }
    if ($equipment !== '') { $where[] = 'd.object_zone = ?'; $params[] = $equipment; }
    $st = $pdo->prepare(
        "SELECT d.detection_id, d.room_id, r.room_name, r.camera_count, d.camera_no, d.object_type, d.object_zone, d.detected_at,
                d.updated_at, d.status, d.snapshot_path, d.snapshot_path_b, d.notes
           FROM detections d
           LEFT JOIN rooms r ON r.room_id = d.room_id
          WHERE " . implode(' AND ', $where) . "
          ORDER BY d.detected_at DESC
          LIMIT " . max(1, min($limit, 20000))
    );
    $st->execute($params);
    return $st->fetchAll();
}

/** Registered zones of one room (or every room), for the logbook's equipment filter. */
function ms_inventory_equipment(PDO $pdo, string $room = ''): array
{
    $st = $pdo->prepare(
        "SELECT DISTINCT roi_label, camera_no FROM registered_lab_items
          WHERE is_active = 1" . ($room !== '' ? " AND room_id = ?" : '') . "
          ORDER BY camera_no, roi_label"
    );
    $st->execute($room !== '' ? [$room] : []);
    return $st->fetchAll();
}

/** A room's registered equipment (one row per zone), camera 1 first. */
function ms_room_equipment(PDO $pdo, string $room): array
{
    $st = $pdo->prepare(
        "SELECT roi_label, MAX(item_name) AS item_name, MIN(camera_no) AS camera_no
           FROM registered_lab_items WHERE room_id = ? AND is_active = 1
          GROUP BY roi_label ORDER BY camera_no, roi_label"
    );
    $st->execute([$room]);
    return $st->fetchAll();
}

/** 'LEFT · Cam 1' / 'RIGHT · Cam 2' for two-camera rooms, '' for one-camera rooms. */
function ms_camera_label(array $row): string
{
    if ((int)($row['camera_count'] ?? 1) !== 2) return '';
    return (int)($row['camera_no'] ?? 1) === 2 ? 'RIGHT · Cam 2' : 'LEFT · Cam 1';
}

/** Figures for the "Today" strip: what is open right now + today's activity. */
function ms_inventory_today(PDO $pdo): array
{
    $open = $pdo->query(
        "SELECT status, COUNT(*) n FROM detections
          WHERE is_removed = 0 AND status IN ('pending','potential','confirmed_missing')
          GROUP BY status"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $watched = (int)$pdo->query(
        "SELECT COALESCE(SUM(baseline_count),0) FROM rooms
          WHERE is_active = 1 AND is_enabled = 1 AND room_id <> 'DESK'"
    )->fetchColumn();
    $today = (int)$pdo->query(
        "SELECT COUNT(*) FROM detections WHERE is_removed = 0 AND DATE(detected_at) = CURDATE()"
    )->fetchColumn();
    return [
        'watched'   => $watched,
        'pending'   => (int)($open['pending'] ?? 0),
        'potential' => (int)($open['potential'] ?? 0),
        'missing'   => (int)($open['confirmed_missing'] ?? 0),
        'today'     => $today,
    ];
}

/**
 * Room Setup list.
 * Disabled rooms are listed on purpose — this is the only page that can
 * re-enable them. Camera passwords are NOT selected: the page never needs to
 * show them, so they never reach the HTML.
 */
function ms_setup_rooms(PDO $pdo): array {
    return $pdo->query(
        "SELECT room_id, room_name, floor, room_type, camera_count, baseline_count, monitoring_status,
                last_calibrated, camera_ip, camera_user, camera2_ip, camera2_user, is_enabled,
                (camera_pass IS NOT NULL AND camera_pass <> '')   AS has_pass,
                (camera2_pass IS NOT NULL AND camera2_pass <> '') AS has_pass2
           FROM rooms WHERE is_active = 1 AND room_id <> 'DESK'
          ORDER BY is_enabled DESC, room_id"
    )->fetchAll();
}

/** Camera Setup room picker. */
function ms_camera_setup_rooms(PDO $pdo): array {
    return $pdo->query(
        "SELECT room_id, room_name, floor, room_type, camera_count, baseline_count, baseline_image, last_calibrated
           FROM rooms WHERE is_active = 1 AND is_enabled = 1 AND room_id <> 'DESK' ORDER BY room_id"
    )->fetchAll();
}

/**
 * Accuracy measured from recorded test trials.
 * Each accuracy_trials row is one test: what should have happened vs what the
 * system did, classified TP / TN / FP / FN. Accuracy = correct / all.
 */
function ms_trial_accuracy(PDO $pdo, ?string $room = null, ?int $camera = null, bool $labOnly = false): array
{
    // Filters (migration 18): one room, one camera of it, or every lab room
    // ($labOnly: trials recorded in a room, i.e. not the DESK sandbox).
    $where = []; $params = [];
    if ($room !== null)   { $where[] = 'room_id = ?';   $params[] = $room; }
    if ($camera !== null) { $where[] = 'camera_no = ?'; $params[] = $camera; }
    if ($labOnly)         { $where[] = "room_id IS NOT NULL AND room_id <> 'DESK'"; }
    $c = ['TP' => 0, 'TN' => 0, 'FP' => 0, 'FN' => 0];
    try {
        $st = $pdo->prepare("SELECT classification, COUNT(*) AS n FROM accuracy_trials"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " GROUP BY classification");
        $st->execute($params);
        foreach ($st as $r) $c[$r['classification']] = (int)$r['n'];
    } catch (Throwable $e) { /* columns/table missing on an unmigrated DB: no trials */ }
    $total   = array_sum($c);
    $correct = $c['TP'] + $c['TN'];
    return $c + [
        'total'    => $total,
        'correct'  => $correct,
        'accuracy' => $total > 0 ? round($correct / $total * 100, 1) : null,
    ];
}

/** Registered zones per camera of one room: [1 => n, 2 => n]. */
function ms_zone_counts(PDO $pdo, string $room): array
{
    $out = [1 => 0, 2 => 0];
    $st = $pdo->prepare("SELECT camera_no, COUNT(*) n FROM registered_lab_items WHERE room_id = ? AND is_active = 1 GROUP BY camera_no");
    $st->execute([$room]);
    foreach ($st as $r) $out[(int)$r['camera_no'] === 2 ? 2 : 1] += (int)$r['n'];
    return $out;
}

// ── Alerts page (room-first) ────────────────────────────────────
// Everything reads the existing `detections` rows. One row = one incident
// lifecycle: ingest_detection.php updates the open row for a zone+camera
// instead of inserting a new one, so counting rows counts incidents once.

/** Unresolved = still needs someone. Same list as ms_open_alert_counts_by_room(). */
const MS_OPEN_STATUSES = "('pending','potential','confirmed_missing')";
/** Dismissed events move to the archive this many days after they were dismissed. */
const MS_DISMISSED_ARCHIVE_DAYS = 7;

/**
 * Every room that exists (not archived), with its incident figures, for the
 * Alerts room cards. Out-of-service rooms are included so they stay reachable.
 */
function ms_alert_rooms(PDO $pdo): array
{
    return $pdo->query(
        "SELECT r.room_id, r.room_name, r.floor, r.camera_count, r.camera_ip, r.camera2_ip,
                r.monitoring_status, r.is_enabled, r.baseline_count,
                (SELECT COUNT(*) FROM detections d
                  WHERE d.room_id = r.room_id AND d.is_removed = 0 AND d.status IN " . MS_OPEN_STATUSES . ") AS open_n,
                (SELECT COUNT(*) FROM detections d
                  WHERE d.room_id = r.room_id AND d.is_removed = 0 AND d.status <> 'dismissed'
                    AND d.validation_status IN ('pending_review','needs_review')) AS review_n
           FROM rooms r
          WHERE r.is_active = 1 AND r.room_id <> 'DESK'
          ORDER BY r.room_id"
    )->fetchAll();
}

/** The newest event of a room: the newest unresolved one if any, else the newest of all. */
function ms_room_latest_event(PDO $pdo, string $room): ?array
{
    $st = $pdo->prepare(
        "SELECT detection_id, camera_no, object_zone, status, verified_by, detected_at, updated_at
           FROM detections
          WHERE room_id = ? AND is_removed = 0
          ORDER BY (status IN " . MS_OPEN_STATUSES . ") DESC, detected_at DESC, detection_id DESC
          LIMIT 1"
    );
    $st->execute([$room]);
    return $st->fetch() ?: null;
}

/** One room row (archived rooms included, for old links), or null. */
function ms_alert_room(PDO $pdo, string $room): ?array
{
    $st = $pdo->prepare(
        "SELECT room_id, room_name, floor, camera_count, camera_ip, camera2_ip, monitoring_status,
                is_enabled, is_active, baseline_count, last_calibrated
           FROM rooms WHERE room_id = ? LIMIT 1"
    );
    $st->execute([$room]);
    return $st->fetch() ?: null;
}

/** SQL condition for an Alerts tab. Dismissal time = when staff acted (validated_at). */
function ms_alert_tab_where(string $tab): string
{
    $dismissedAt = "COALESCE(d.validated_at, d.updated_at, d.detected_at)";
    $days = MS_DISMISSED_ARCHIVE_DAYS;
    return match ($tab) {
        'active'    => "d.status IN " . MS_OPEN_STATUSES,
        'recovered' => "d.status = 'recovered'",
        'dismissed' => "d.status = 'dismissed' AND $dismissedAt >= NOW() - INTERVAL $days DAY",
        'archived'  => "d.status = 'dismissed' AND $dismissedAt <  NOW() - INTERVAL $days DAY",
        default     => '1 = 1',   // history: every event of the room
    };
}

/** The filter part of an Alerts query: [sql fragments, params]. Unknown values are ignored. */
function ms_alert_filter_sql(array $f): array
{
    $w = []; $p = [];
    if (in_array((int)($f['camera'] ?? 0), [1, 2], true)) { $w[] = 'd.camera_no = ?'; $p[] = (int)$f['camera']; }
    if (($f['zone'] ?? '') !== '')                        { $w[] = 'd.object_zone = ?'; $p[] = $f['zone']; }
    if (isset(MS_INV_STATUS[$f['state'] ?? '']))          { $w[] = 'd.status = ?'; $p[] = $f['state']; }
    if (in_array($f['review'] ?? '', ['pending_review', 'needs_review', 'verified', 'rejected', 'auto_accepted'], true)) {
        $w[] = 'd.validation_status = ?'; $p[] = $f['review'];
    }
    foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f[$k] ?? ''))) {
            $w[] = "d.detected_at $op ?"; $p[] = $f[$k] . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
        }
    }
    return [$w, $p];
}

/** Events of one room for one tab, newest first, with the registered item's name. */
function ms_room_alert_events(PDO $pdo, string $room, string $tab, array $filters, int $limit = 300): array
{
    [$fw, $fp] = ms_alert_filter_sql($filters);
    $where = array_merge(['d.room_id = ?', 'd.is_removed = 0', ms_alert_tab_where($tab)], $fw);
    $st = $pdo->prepare(
        "SELECT d.detection_id, d.room_id, d.camera_no, d.object_type, d.object_zone, d.status,
                d.validation_status, d.validated_at, d.verified_by, d.detected_at, d.updated_at,
                d.snapshot_path, d.snapshot_path_b, d.notes,
                (SELECT li.item_name FROM registered_lab_items li
                  WHERE li.room_id = d.room_id AND li.roi_label = d.object_zone
                  ORDER BY li.is_active DESC, (li.camera_no = d.camera_no) DESC LIMIT 1) AS item_name
           FROM detections d
          WHERE " . implode(' AND ', $where) . "
          ORDER BY d.detected_at DESC, d.detection_id DESC
          LIMIT " . max(1, min($limit, 1000))
    );
    $st->execute(array_merge([$room], $fp));
    return $st->fetchAll();
}

/** Row count per Alerts tab for one room, with the same filters applied (except the state filter). */
function ms_room_alert_tab_counts(PDO $pdo, string $room, array $filters): array
{
    unset($filters['state']);
    [$fw, $fp] = ms_alert_filter_sql($filters);
    $base = array_merge(['d.room_id = ?', 'd.is_removed = 0'], $fw);
    $out = [];
    foreach (['active', 'history', 'recovered', 'dismissed', 'archived'] as $tab) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM detections d WHERE " . implode(' AND ', array_merge($base, [ms_alert_tab_where($tab)])));
        $st->execute(array_merge([$room], $fp));
        $out[$tab] = (int)$st->fetchColumn();
    }
    return $out;
}

/** Unfiltered room figures for the summary line: open, awaiting review, dismissed in the last 7 days. */
function ms_room_alert_summary(PDO $pdo, string $room): array
{
    $st = $pdo->prepare(
        "SELECT SUM(d.status IN " . MS_OPEN_STATUSES . ") AS open_n,
                SUM(d.status <> 'dismissed' AND d.validation_status IN ('pending_review','needs_review')) AS review_n,
                SUM(" . ms_alert_tab_where('dismissed') . ") AS dismissed_n,
                SUM(d.status = 'recovered') AS recovered_n
           FROM detections d WHERE d.room_id = ? AND d.is_removed = 0"
    );
    $st->execute([$room]);
    $r = $st->fetch() ?: [];
    return ['open' => (int)($r['open_n'] ?? 0), 'review' => (int)($r['review_n'] ?? 0),
            'dismissed' => (int)($r['dismissed_n'] ?? 0), 'recovered' => (int)($r['recovered_n'] ?? 0)];
}

/** Which Alerts tab one event of a room is listed under, or null if it is not that room's. */
function ms_detection_alert_tab(PDO $pdo, string $room, int $detectionId): ?string
{
    foreach (['active', 'recovered', 'dismissed', 'archived'] as $tab) {
        $st = $pdo->prepare("SELECT 1 FROM detections d WHERE d.detection_id = ? AND d.room_id = ? AND d.is_removed = 0 AND " . ms_alert_tab_where($tab));
        $st->execute([$detectionId, $room]);
        if ($st->fetchColumn()) return $tab;
    }
    return null;
}

/** Every zone label seen in a room: registered zones plus any other label that has events. */
function ms_room_alert_zones(PDO $pdo, string $room): array
{
    $st = $pdo->prepare(
        "SELECT roi_label AS zone, MIN(camera_no) AS camera_no, MAX(item_name) AS item_name, 1 AS registered
           FROM registered_lab_items WHERE room_id = ? GROUP BY roi_label
         UNION
         SELECT d.object_zone, MIN(d.camera_no), NULL, 0
           FROM detections d
          WHERE d.room_id = ? AND d.is_removed = 0 AND d.object_zone IS NOT NULL AND d.object_zone <> ''
            AND d.object_zone NOT IN (SELECT roi_label FROM registered_lab_items WHERE room_id = ?)
          GROUP BY d.object_zone
         ORDER BY camera_no, zone"
    );
    $st->execute([$room, $room, $room]);
    return $st->fetchAll();
}

/** Latest test trials recorded in one room (newest first). */
function ms_room_trials(PDO $pdo, string $room, int $limit = 10): array
{
    try {
        $st = $pdo->prepare("SELECT trial_id, trial_timestamp, camera_no, roi_label, scenario, expected_state,
                                    detected_state, classification, response_sec, notes
                               FROM accuracy_trials WHERE room_id = ? ORDER BY trial_id DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute([$room]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/**
 * Write one admin action to monitoring_logs (System Logs reads this table).
 * Used by the setup endpoints: room added / edited / archived, baseline captured,
 * zones saved, detector started / stopped, snapshots cleared. Never throws: a
 * failed log line must not undo the action it describes.
 */
function ms_log_action(PDO $pdo, ?string $roomId, string $type, string $message): void
{
    try {
        $pdo->prepare("INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
                       VALUES (?, ?, ?, ?, NOW())")
            ->execute([$roomId ?: null, $type, $message, isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null]);
    } catch (Throwable $e) {
        error_log('[SPOT-IT] ms_log_action: ' . $e->getMessage());
    }
}

/**
 * Registered zones of one camera of a room (Camera Setup's list and the overlay
 * on that camera's live view). Boxes come from bounding_box JSON {x,y,w,h}.
 */
function ms_room_zones(PDO $pdo, string $room, int $camera): array
{
    $st = $pdo->prepare("SELECT roi_label, tier, bounding_box FROM registered_lab_items
                          WHERE room_id = ? AND camera_no = ? AND is_active = 1 ORDER BY roi_label");
    $st->execute([$room, $camera === 2 ? 2 : 1]);
    $out = [];
    foreach ($st as $row) {
        $b = json_decode((string)$row['bounding_box'], true) ?: [];
        $out[] = ['label' => $row['roi_label'], 'tier' => $row['tier'],
                  'x' => (int)($b['x'] ?? 0), 'y' => (int)($b['y'] ?? 0), 'w' => (int)($b['w'] ?? 0), 'h' => (int)($b['h'] ?? 0)];
    }
    return $out;
}

// ── Records (Analytics, System Logs, Audit Log) ─────────────────────────────
// Every event type written to monitoring_logs: [plain label, group, done by a person?].
// Groups: detection · review · lostfound · setup · accounts. A type not listed here
// still shows (group "other"), so a new log line is never hidden.
const MS_LOG_TYPES = [
    'detection'          => ['Item missing (detected)', 'detection', false],
    'detection_update'   => ['Missing item still reported', 'detection', false],
    'item_recovered'     => ['Item detected back (recovered)', 'detection', false],
    'mass_deviation'     => ['Many items missing at once: room paused', 'detection', false],
    'auto_escalation'    => ['Alert escalated by the timer', 'detection', false],
    'lighting_changed'   => ['Lights off: detection on hold', 'detection', false],
    'lighting_restored'  => ['Lights back on: detection resumed', 'detection', false],
    'status_update'      => ['Alert status changed', 'review', true],
    'validation_update'  => ['Alert reviewed', 'review', true],
    'surrender_recorded' => ['Hand-in recorded', 'lostfound', true],
    'claim_submitted'    => ['Claim submitted', 'lostfound', true],
    'claim_verified'     => ['Claim approved', 'lostfound', true],
    'claim_rejected'     => ['Claim rejected', 'lostfound', true],
    'claim_completed'    => ['Item claimed by its owner', 'lostfound', true],
    'listing_submitted'  => ['Found-item post submitted', 'lostfound', true],
    'post_moderated'     => ['Post reviewed', 'lostfound', true],
    'records_export'     => ['Records exported', 'lostfound', true],
    'room_added'         => ['Room added', 'setup', true],
    'room_edited'        => ['Room changed', 'setup', true],
    'room_archived'      => ['Room archived', 'setup', true],
    'room_enabled'       => ['Room put back in service', 'setup', true],
    'room_disabled'      => ['Room taken out of service', 'setup', true],
    'zones_saved'        => ['Zones saved', 'setup', true],
    'zones_cleared'      => ['Zones cleared', 'setup', true],
    'baseline_captured'  => ['Baseline captured', 'setup', true],
    'baseline_requested' => ['Baseline requested', 'setup', true],
    'detector_started'   => ['Detector started', 'setup', true],
    'detector_stopped'   => ['Detector stopped', 'setup', true],
    'monitoring_resumed' => ['Monitoring resumed after a mass deviation', 'setup', true],
    'user_login'         => ['Signed in', 'accounts', true],
    'user_registered'    => ['Account created', 'accounts', true],
    'email_verified'     => ['Email verified', 'accounts', true],
    'password_reset'     => ['Password reset', 'accounts', true],
    'password_changed'   => ['Password changed', 'accounts', true],
    'account_closed'     => ['Account closed by its owner', 'accounts', true],
    'account_admin'      => ['Account changed by an admin', 'accounts', true],
];
const MS_LOG_GROUPS = ['detection' => 'Detection', 'review' => 'Alert reviews', 'lostfound' => 'Lost & Found',
                       'setup' => 'Rooms & cameras', 'accounts' => 'Accounts', 'other' => 'Other'];

/** Plain label and group of one event type. */
function ms_log_type_info(string $type): array
{
    $t = MS_LOG_TYPES[$type] ?? null;
    return ['label' => $t[0] ?? ucfirst(str_replace('_', ' ', $type)), 'group' => $t[1] ?? 'other', 'person' => $t[2] ?? false];
}

/**
 * monitoring_logs rows, newest first. $f: group, room, q (search), people (only rows
 * with a person behind them, for the Audit Log), user (one person). $sinceId > 0
 * returns only newer rows (live updates).
 */
function ms_records_logs(PDO $pdo, array $f = [], int $limit = 200, int $sinceId = 0): array
{
    $w = ['1=1']; $p = [];
    $in = fn(array $v) => implode(',', array_fill(0, count($v), '?'));
    if (!empty($f['group'])) {
        if ($f['group'] === 'other') {
            $w[] = 'event_type NOT IN (' . $in(array_keys(MS_LOG_TYPES)) . ')';
            array_push($p, ...array_keys(MS_LOG_TYPES));
        } else {
            $types = array_keys(array_filter(MS_LOG_TYPES, fn($t) => $t[1] === $f['group']));
            if ($types) { $w[] = 'event_type IN (' . $in($types) . ')'; array_push($p, ...$types); }
        }
    }
    if (!empty($f['people'])) {
        $people = array_values(array_diff(array_keys(array_filter(MS_LOG_TYPES, fn($t) => $t[2])), ['user_login']));
        $w[] = 'triggered_by IS NOT NULL';
        $w[] = 'event_type IN (' . $in($people) . ')';
        array_push($p, ...$people);
    }
    if (!empty($f['user']))  { $w[] = 'triggered_by = ?'; $p[] = (int)$f['user']; }
    if (!empty($f['room']))  { $w[] = 'room_id = ?'; $p[] = $f['room']; }
    if (!empty($f['q']))     { $w[] = 'event_message LIKE ?'; $p[] = '%' . str_replace(['%', '_'], ['\%', '\_'], $f['q']) . '%'; }
    if ($sinceId > 0)        { $w[] = 'log_id > ?'; $p[] = $sinceId; }
    $st = $pdo->prepare(
        "SELECT log_id, room_id, event_type, event_message, triggered_by, logged_at
           FROM monitoring_logs WHERE " . implode(' AND ', $w) . "
          ORDER BY log_id DESC LIMIT " . max(1, min($limit, 500))
    );
    $st->execute($p);
    return $st->fetchAll();
}

/** Per-person action counts for the Audit Log (last $days days). */
function ms_records_people(PDO $pdo, int $days = 30): array
{
    $people = array_values(array_diff(array_keys(array_filter(MS_LOG_TYPES, fn($t) => $t[2])), ['user_login']));
    $ph = implode(',', array_fill(0, count($people), '?'));
    $st = $pdo->prepare(
        "SELECT triggered_by AS user_id, COUNT(*) n, MAX(logged_at) last_at
           FROM monitoring_logs
          WHERE triggered_by IS NOT NULL AND event_type IN ($ph) AND logged_at >= NOW() - INTERVAL ? DAY
          GROUP BY triggered_by ORDER BY n DESC"
    );
    $st->execute([...$people, $days]);
    return $st->fetchAll();
}

/** Monitoring figures for Analytics: now, this month, last 14 days, per room. */
function ms_records_monitor_stats(PDO $pdo): array
{
    $real = "d.is_removed = 0 AND d.room_id <> 'DESK'";
    $byDay = [];
    for ($i = 13; $i >= 0; $i--) $byDay[date('Y-m-d', strtotime("-$i day"))] = ['open' => 0, 'recovered' => 0, 'dismissed' => 0];
    $st = $pdo->query(
        "SELECT DATE(d.detected_at) day, d.status, COUNT(*) n FROM detections d
          WHERE $real AND d.detected_at >= CURDATE() - INTERVAL 13 DAY GROUP BY day, d.status"
    );
    foreach ($st as $r) {
        if (!isset($byDay[$r['day']])) continue;
        $k = in_array($r['status'], ['recovered', 'dismissed'], true) ? $r['status'] : 'open';
        $byDay[$r['day']][$k] += (int)$r['n'];
    }
    $m = $pdo->query(
        "SELECT COUNT(*) total,
                SUM(d.status IN " . MS_OPEN_STATUSES . ") open_n,
                SUM(d.status = 'recovered') recovered_n,
                SUM(d.status = 'dismissed') dismissed_n,
                AVG(CASE WHEN d.status IN ('recovered','dismissed') THEN TIMESTAMPDIFF(SECOND, d.detected_at, d.updated_at) END) avg_resolve_s
           FROM detections d
          WHERE $real AND d.detected_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
    )->fetch() ?: [];
    $rooms = $pdo->query(
        "SELECT d.room_id, COUNT(*) n, SUM(d.status IN " . MS_OPEN_STATUSES . ") open_n
           FROM detections d WHERE $real AND d.detected_at >= CURDATE() - INTERVAL 29 DAY
          GROUP BY d.room_id ORDER BY n DESC"
    )->fetchAll();
    $byCamera = $pdo->query(
        "SELECT d.camera_no, COUNT(*) n FROM detections d WHERE $real AND d.detected_at >= CURDATE() - INTERVAL 29 DAY GROUP BY d.camera_no"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'now'       => ms_overview_kpis($pdo),
        'month'     => ['total' => (int)($m['total'] ?? 0), 'open' => (int)($m['open_n'] ?? 0),
                        'recovered' => (int)($m['recovered_n'] ?? 0), 'dismissed' => (int)($m['dismissed_n'] ?? 0),
                        'avg_resolve_min' => isset($m['avg_resolve_s']) ? round((float)$m['avg_resolve_s'] / 60, 1) : null],
        'by_day'    => $byDay,
        'by_room'   => array_map(fn($r) => ['room' => $r['room_id'], 'n' => (int)$r['n'], 'open' => (int)$r['open_n']], $rooms),
        'by_camera' => ['1' => (int)($byCamera[1] ?? 0), '2' => (int)($byCamera[2] ?? 0)],
        'trials'    => ms_trial_accuracy($pdo, null, null, true),
    ];
}

/**
 * Audit Log figures: actions by people (sign-ins excluded) today, last 7 and 30
 * days, per group, and per person with a per-group breakdown (30 days).
 */
function ms_records_audit_stats(PDO $pdo): array
{
    $people = array_values(array_diff(array_keys(array_filter(MS_LOG_TYPES, fn($t) => $t[2])), ['user_login']));
    $ph = implode(',', array_fill(0, count($people), '?'));
    $st = $pdo->prepare(
        "SELECT triggered_by, event_type, COUNT(*) n, MAX(logged_at) last_at,
                SUM(logged_at >= CURDATE()) today_n, SUM(logged_at >= NOW() - INTERVAL 7 DAY) week_n
           FROM monitoring_logs
          WHERE triggered_by IS NOT NULL AND event_type IN ($ph) AND logged_at >= NOW() - INTERVAL 30 DAY
          GROUP BY triggered_by, event_type"
    );
    $st->execute($people);
    $out = ['today' => 0, 'week' => 0, 'month' => 0, 'groups' => [], 'people' => []];
    foreach ($st as $r) {
        $g = ms_log_type_info($r['event_type'])['group'];
        $n = (int)$r['n'];
        $out['today'] += (int)$r['today_n'];
        $out['week']  += (int)$r['week_n'];
        $out['month'] += $n;
        $out['groups'][$g] = ($out['groups'][$g] ?? 0) + $n;
        $u = (int)$r['triggered_by'];
        $p = $out['people'][$u] ?? ['id' => $u, 'n' => 0, 'last' => null, 'groups' => []];
        $p['n'] += $n;
        $p['groups'][$g] = ($p['groups'][$g] ?? 0) + $n;
        if ($p['last'] === null || $r['last_at'] > $p['last']) $p['last'] = $r['last_at'];
        $out['people'][$u] = $p;
    }
    arsort($out['groups']);
    $out['people'] = array_values($out['people']);
    usort($out['people'], fn($a, $b) => $b['n'] <=> $a['n']);
    return $out;
}
