<?php
/**
 * S.P.O.T.-IT — Clear one camera's zones
 * auth/reset_room_state.php   POST room_id, camera (1|2), CSRF, admin only
 *
 * Camera Setup's "Clear zones": removes the registered zones of ONE camera
 * (registered_lab_items rows with that camera_no, and its data/rois file), so the
 * admin can draw them again. Detection history and logs are KEPT: they are the
 * record of what the system detected. The action itself is logged.
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/detector_state.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'POST required'], 405);
if (($_SESSION['user_role'] ?? '') !== 'admin') ms_json(['success' => false, 'message' => 'Admin role required'], 403);
spotit_require_csrf();

$roomId = strtoupper(trim((string)($_POST['room_id'] ?? '')));
if (!preg_match('/^[A-Z0-9_]{1,20}$/', $roomId) || $roomId === 'DESK') ms_json(['success' => false, 'message' => 'Invalid room_id.'], 400);
$camera = (int)($_POST['camera'] ?? 1) === 2 ? 2 : 1;
$key    = detector_key($roomId, $camera);

try {
    $del = $monitorPdo->prepare("DELETE FROM registered_lab_items WHERE room_id = ? AND camera_no = ?");
    $del->execute([$roomId, $camera]);
    $removed = $del->rowCount();

    $left = $monitorPdo->prepare("SELECT COUNT(*) FROM registered_lab_items WHERE room_id = ? AND is_active = 1");
    $left->execute([$roomId]);
    $monitorPdo->prepare("UPDATE rooms SET baseline_count = ? WHERE room_id = ?")->execute([(int)$left->fetchColumn(), $roomId]);

    @file_put_contents(detector_roi_file($key), json_encode([], JSON_PRETTY_PRINT));

    // Tell that room's detector to reload its zones.
    $modeFile = detector_mode_file();
    $mode = is_file($modeFile) ? (json_decode((string)file_get_contents($modeFile), true) ?: []) : [];
    $mode['reset_rois'] = true;
    $mode['reset_paused'] = true;
    $mode['reset_timestamp'] = time();
    $mode = detector_tag_signal($mode, 'reset', $roomId);
    $mode['updated_at'] = date('Y-m-d H:i:s');
    @file_put_contents($modeFile, json_encode($mode, JSON_PRETTY_PRINT));

    ms_log_action($monitorPdo, $roomId, 'zones_cleared',
        "{$removed} zone(s) of {$roomId} camera {$camera} cleared by " . ($_SESSION['user_name'] ?? 'admin') . '. Detection history kept.');
    ms_json(['success' => true, 'message' => "{$removed} zone" . ($removed === 1 ? '' : 's') . ' cleared. Detection history is kept.']);
} catch (Throwable $e) {
    error_log('[SPOT-IT] reset_room_state: ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not clear the zones. Try again.'], 500);
}
