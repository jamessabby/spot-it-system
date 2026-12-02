<?php
/**
 * auth/reset_recalibration.php
 * Signal main.py to unpause monitoring after a mass deviation.
 *
 * Nothing is deleted: the room's open pending/potential alerts are closed as
 * 'dismissed' with a note, the mass-deviation log lines stay, and one
 * 'monitoring_resumed' line records who resumed monitoring.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

// Early validation
$userRole = $_SESSION['user_role'] ?? '';
$userId   = (int)($_SESSION['user_id'] ?? 0);
session_write_close();

if ($userRole !== 'admin' && $userRole !== 'staff') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

spotit_require_csrf();

$roomId = strtoupper(trim($_POST['room_id'] ?? 'DESK'));
if (!$roomId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'room_id required']);
    exit;
}

// Signal main.py to unpause via detection_mode.json (no DB lock contention)
$mode_file = __DIR__ . '/../data/detection_mode.json';

// Early exit if config file doesn't exist
if (!file_exists($mode_file)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Config file not found']);
    exit;
}

try {
    // 1. Close (not delete) the room's open alerts from the mass deviation: they stay
    //    in Alerts -> Dismissed with the reason.
    $closed = $monitorPdo->prepare(
        "UPDATE detections
            SET status = 'dismissed', verified_by = ?, updated_at = NOW(),
                notes = CONCAT(COALESCE(notes, ''), CASE WHEN notes IS NULL OR notes = '' THEN '' ELSE ' | ' END,
                               'Closed when monitoring resumed after a mass deviation.')
          WHERE room_id = ? AND status IN ('pending', 'potential')"
    );
    $closed->execute([$userId ?: null, $roomId]);
    $nClosed = $closed->rowCount();

    // 2. Record who resumed monitoring (the mass-deviation log lines are kept).
    $monitorPdo->prepare(
        "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
         VALUES (?, 'monitoring_resumed', ?, ?, NOW())"
    )->execute([$roomId, "Monitoring resumed after a mass deviation; {$nClosed} open alert(s) closed as dismissed.", $userId ?: null]);

    // 3. Mark the room active again.
    $monitorPdo->prepare(
        "UPDATE rooms SET monitoring_status = 'active' WHERE room_id = ?"
    )->execute([$roomId]);

    // 4. Signal main.py to unpause and reset its in-memory state.
    $current = json_decode(file_get_contents($mode_file), true) ?? [];
    $current['reset_paused'] = true;
    $current['reset_timestamp'] = time();
    require_once __DIR__ . '/detector_state.php';
    $current = detector_tag_signal($current, 'reset', $roomId);
    $current['updated_at'] = date('Y-m-d H:i:s');
    file_put_contents($mode_file, json_encode($current, JSON_PRETTY_PRINT));

    echo json_encode([
        'success' => true,
        'message' => "Monitoring resumed for room '$roomId'. {$nClosed} open alert(s) moved to Dismissed; nothing was deleted."
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
