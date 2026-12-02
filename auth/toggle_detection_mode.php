<?php
/**
 * auth/toggle_detection_mode.php
 * Handles toggling active room_id, tracking_mode ('registered' | 'unregistered'),
 * mode ('testing' | 'production'), and timer_mode ('testing_speed' | 'production_speed').
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if (($_SESSION['user_role'] ?? '') !== 'admin' && ($_SESSION['user_role'] ?? '') !== 'staff') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

spotit_require_csrf();

$mode_file = __DIR__ . '/../data/detection_mode.json';
$current   = [];
if (file_exists($mode_file)) {
    $current = json_decode(file_get_contents($mode_file), true) ?? [];
}

$room_id       = trim($_POST['room_id']       ?? '');
$tracking_mode = trim($_POST['tracking_mode'] ?? '');
$mode          = trim($_POST['mode']          ?? '');
$timer_mode    = trim($_POST['timer_mode']     ?? '');
$pipeline      = trim($_POST['pipeline']       ?? '');

if ($room_id !== '') {
    $room_id = strtoupper($room_id);

    // Refuse to aim the detector at a room an admin has taken out of service.
    // DESK is the local sandbox and has no rooms row of its own to check.
    if ($room_id !== 'DESK') {
        $roomStmt = $monitorPdo->prepare(
            "SELECT room_name, is_enabled FROM rooms WHERE room_id = ? AND is_active = 1 LIMIT 1"
        );
        $roomStmt->execute([$room_id]);
        $roomRow = $roomStmt->fetch();
        if ($roomRow && !(int)$roomRow['is_enabled']) {
            echo json_encode([
                'success' => false,
                'message' => "Room {$room_id} is disabled. Enable it on Room Setup before monitoring it."
            ]);
            exit;
        }
    }

    $current['room_id'] = $room_id;
}

if ($tracking_mode && in_array($tracking_mode, ['registered', 'unregistered'], true)) {
    $current['tracking_mode'] = $tracking_mode;
}

if ($mode && in_array($mode, ['testing', 'production'], true)) {
    $current['mode'] = $mode;
}

if ($timer_mode && in_array($timer_mode, ['testing_speed', 'production_speed'], true)) {
    $current['timer_mode'] = $timer_mode;
}

// Detection pipeline: 'gatekeeper' (classical + MobileNetV2 presence gate) or
// 'classical' (pre-ML baseline, template match only). main.py picks this up on
// its existing mtime poll — no restart. See CLAUDE.md §3a and
// docs/AB_ACCURACY_PROTOCOL.md for what the comparison is meant to show.
if ($pipeline && in_array($pipeline, ['gatekeeper', 'classical', 'yolo'], true)) {
    $current['pipeline'] = $pipeline;
}

$current['updated_at'] = date('Y-m-d H:i:s');

if (file_put_contents($mode_file, json_encode($current, JSON_PRETTY_PRINT)) !== false) {
    echo json_encode([
        'success'       => true, 
        'room_id'       => $current['room_id'] ?? 'DESK',
        'mode'          => $current['mode'] ?? 'testing',
        'tracking_mode' => $current['tracking_mode'] ?? 'registered',
        'timer_mode'    => $current['timer_mode'] ?? 'testing_speed',
        'pipeline'      => $current['pipeline'] ?? 'gatekeeper'
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update detection_mode.json']);
}
