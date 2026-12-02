<?php
/**
 * auth/get_room_status.php
 * GET endpoint. Accepts room_id via parameter (defaults to active room in detection_mode.json).
 * Returns real-time room status, baseline/live counts, active deviations, and room logs.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

// No auth check existed here at all — any anonymous request could poll live
// room/detection state. Admin-only, matching the Room Monitor/Inventory pages
// that call this.
if (!in_array($_SESSION['user_role'] ?? '', ['staff', 'admin'], true)) {
    ms_json(['success' => false, 'message' => 'Unauthorized'], 403);
}

// Release session lock early for high-frequency polling requests
session_write_close();

try {
    // Determine target room_id
    $mode_file = __DIR__ . '/../data/detection_mode.json';
    $mdata = [];
    if (file_exists($mode_file)) {
        $mdata = json_decode(file_get_contents($mode_file), true) ?: [];
    }

    $roomId = strtoupper(trim($_GET['room_id'] ?? $mdata['room_id'] ?? 'DESK'));

    // Fetch room record from spotit_monitor_db
    $stmt = $monitorPdo->prepare("SELECT * FROM rooms WHERE room_id = ? LIMIT 1");
    $stmt->execute([$roomId]);
    $room = $stmt->fetch();

    if (!$room && $roomId !== 'DESK') {
        // Fallback: fetch first room in DB if specified room doesn't exist yet
        $stmt = $monitorPdo->query("SELECT * FROM rooms ORDER BY room_id ASC LIMIT 1");
        $room = $stmt->fetch();
        if ($room) {
            $roomId = $room['room_id'];
        }
    }

    $baselineCount = $room ? (int)$room['baseline_count'] : 0;
    
    // Check if rois.json is loaded for this room
    $roi_file = __DIR__ . '/../data/rois/DESK.json';
    if ($roomId === 'DESK' && file_exists($roi_file)) {
        $rois = json_decode(file_get_contents($roi_file), true);
        if (is_array($rois) && count($rois) > 0) {
            $baselineCount = count($rois);
        }
    }

    $trackingMode = $mdata['tracking_mode'] ?? 'registered';
    $isProduction = ($mdata['mode'] ?? 'testing') === 'production';
    $timerMode    = $mdata['timer_mode'] ?? 'testing_speed';

    // Read-only. Alerts are closed by the detector itself (ingest_detection.php
    // action=item_recovered: confirmed back for RECOVER_CONFIRM_SEC, with a log line and
    // the "item back" Snapshot B) or by staff. This endpoint used to close every open
    // alert whose zone was not "missing" in the live state file at the moment of a poll,
    // which includes OCCLUDED (a hand or a person over the empty spot): alerts closed
    // seconds after opening, with no log and no snapshot (MLH304 field test, 2026-12-01).

    // 2. Fetch active detections for the room
    $detStmt = $monitorPdo->prepare("
        SELECT * FROM detections 
        WHERE room_id = ? AND status IN ('pending', 'potential', 'confirmed_missing') AND is_removed = 0 
        ORDER BY detection_id DESC
    ");
    $detStmt->execute([$roomId]);
    $activeDets = $detStmt->fetchAll();

    $missingCount = count($activeDets);
    if ($trackingMode === 'unregistered' && !$isProduction) {
        $liveCount = $missingCount;
    } else {
        $liveCount = max(0, $baselineCount - $missingCount);
    }
    $activeDeviation = !empty($activeDets) ? $activeDets[0] : null;

    // 3. Measured accuracy = this room's recorded test trials only.
    // Live detections are never counted as results: only recorded trials are a
    // measurement. No trials -> accuracy null ("no trials yet").
    $camCount = (int)($room['camera_count'] ?? 1) === 2 ? 2 : 1;
    $trialsAll = ms_trial_accuracy($monitorPdo, $roomId);
    [$tp, $tn, $fp, $fn] = [$trialsAll['TP'], $trialsAll['TN'], $trialsAll['FP'], $trialsAll['FN']];
    $totalTrials = $trialsAll['total'];
    $accuracy  = $trialsAll['accuracy'];
    $precision = ($tp + $fp) > 0 ? round(($tp / ($tp + $fp)) * 100, 1) : null;
    $recall    = ($tp + $fn) > 0 ? round(($tp / ($tp + $fn)) * 100, 1) : null;
    $f1        = ($precision && $recall) ? round(2 * (($precision * $recall) / ($precision + $recall)), 1) : null;
    $trialsByCamera = [];
    if ($camCount === 2) {
        foreach ([1, 2] as $cn) $trialsByCamera[$cn] = ms_trial_accuracy($monitorPdo, $roomId, $cn);
    }

    // 4. Fetch room detection logs
    $logStmt = $monitorPdo->prepare("
        SELECT *, TIMESTAMPDIFF(SECOND, detected_at, COALESCE(updated_at, NOW())) as duration_seconds 
        FROM detections 
        WHERE room_id = ? 
        ORDER BY detection_id DESC 
        LIMIT 50
    ");
    $logStmt->execute([$roomId]);
    $logs = $logStmt->fetchAll();
    // Which camera raised each event (detections.camera_no, migration 14).
    foreach ($logs as &$lg) {
        $cn = (int)($lg['camera_no'] ?? 1) === 2 ? 2 : 1;
        $lg['camera_no']    = $cn;
        $lg['camera_side']  = $camCount === 2 ? ($cn === 2 ? 'RIGHT' : 'LEFT') : null;
        $lg['camera_label'] = $camCount === 2 ? ($cn === 2 ? 'CAM02 · RIGHT' : 'CAM01 · LEFT') : null;
    }
    unset($lg);

    // 5. Fetch all rooms list for the dropdown
    $allRoomsStmt = $monitorPdo->query("SELECT room_id, room_name, baseline_count, monitoring_status FROM rooms ORDER BY room_id ASC");
    $allRooms = $allRoomsStmt ? $allRoomsStmt->fetchAll() : [];

    ms_json([
        'success'           => true,
        'room_id'           => $roomId,
        'room_name'         => $room['room_name'] ?? $roomId,
        'floor_level'       => $room['floor'] ?? 'Ground Floor',
        'status'            => $missingCount > 0 ? 'DEVIATION' : 'NORMAL',
        // Phase 1B: the administrative pause axis, kept distinct from camera/
        // detector connectivity (which the page gets separately from
        // detector_heartbeat.php). Already in $room — no extra query.
        'monitoring_status' => $room['monitoring_status'] ?? 'active',
        'baseline_count'    => $baselineCount,
        'live_count'        => $liveCount,
        'missing_count'     => $missingCount,
        'tracking_mode'     => $trackingMode,
        'is_production'     => $isProduction,
        'timer_mode'        => $timerMode,
        'active_deviation'  => $activeDeviation,
        'accuracy'          => $accuracy,
        'precision'         => $precision,
        'recall'            => $recall,
        'f1_score'          => $f1,
        'matrix'            => ['tp' => $tp, 'tn' => $tn, 'fp' => $fp, 'fn' => $fn, 'total' => $totalTrials],
        'trials_by_camera'  => $trialsByCamera,
        'trials_recent'     => ms_room_trials($monitorPdo, $roomId, 8),
        'camera_count'      => $camCount,
        'logs'              => $logs,
        'all_rooms'         => $allRooms
    ]);

} catch (Throwable $e) {
    ms_json(['success' => false, 'message' => 'Error fetching room status: ' . $e->getMessage()], 500);
}
