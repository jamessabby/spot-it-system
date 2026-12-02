<?php
/**
 * S.P.O.T.-IT — Detector switch
 * auth/detector_process.php
 *
 * GET  ?room_id=X                  -> status of the room's detector(s)
 * POST room_id=X, action=start|stop -> start / stop them (admin + CSRF)
 *
 * A two-camera room starts and stops BOTH detectors together (LEFT and RIGHT
 * each run their own main.py, as before). The mechanics and the safety rules
 * are in auth/detector_launcher.php.
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/detector_launcher.php';

header('Content-Type: application/json; charset=utf-8');
if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    ms_json(['success' => false, 'message' => 'Admins only.'], 403);
}

$roomId = strtoupper(trim((string)($_REQUEST['room_id'] ?? '')));
if (!preg_match('/^[A-Z0-9_]{1,20}$/', $roomId) || $roomId === 'DESK') {
    ms_json(['success' => false, 'message' => 'Unknown room.'], 400);
}
$st = $monitorPdo->prepare("SELECT room_id, camera_count, camera_ip, camera2_ip, is_enabled FROM rooms WHERE room_id = ? AND is_active = 1 LIMIT 1");
$st->execute([$roomId]);
$room = $st->fetch();
if (!$room) ms_json(['success' => false, 'message' => 'Unknown room.'], 404);
$twoCams = (int)$room['camera_count'] === 2;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => true, 'status' => detector_room_status($roomId, $twoCams ? 2 : 1)]);
}

spotit_require_csrf();
$action = (string)($_POST['action'] ?? '');
if (!in_array($action, ['start', 'stop'], true)) ms_json(['success' => false, 'message' => 'Unknown action.'], 400);

if ($action === 'start') {
    if (!(int)$room['is_enabled']) ms_json(['success' => false, 'message' => "{$roomId} is out of service. Put it back in service first."]);
    if (!detector_can_launch()) {
        ms_json(['success' => false, 'message' => 'On the hosted site the detector runs as a service on the lab PC; it cannot be started from here.']);
    }
    if (trim((string)$room['camera_ip']) === '') ms_json(['success' => false, 'message' => "{$roomId} has no camera address yet. Add it in Room Setup."]);
}

// main.py posts back to this same site.
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base   = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/auth/x.php')), '/');
$apiUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base . '/ingest_detection.php';

$results = [];
$cameras = [1];
if ($twoCams && ($action === 'stop' || trim((string)$room['camera2_ip']) !== '')) $cameras[] = 2;
if ($action === 'start' && $twoCams && trim((string)$room['camera2_ip']) === '') {
    $results[] = ['ok' => false, 'message' => 'RIGHT camera has no address yet (Room Setup), so only LEFT was started.'];
}
foreach ($cameras as $cam) {
    // Session lock released while we wait on Windows, so the user's other tabs keep working.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $results[] = $action === 'start'
        ? detector_start($roomId, $cam, $apiUrl, $twoCams)
        : detector_stop($roomId, $cam, $twoCams);
}

$ok = (bool)array_filter($results, fn($r) => $r['ok']);
if ($ok) ms_log_action($monitorPdo, $roomId, $action === 'start' ? 'detector_started' : 'detector_stopped',
    'Detector ' . ($action === 'start' ? 'started' : 'stopped') . " for {$roomId}" . ' by ' . ($_SESSION['user_name'] ?? 'admin') . '.');
ms_json([
    'success' => $ok,
    'message' => implode(' ', array_column($results, 'message')),
    'status'  => detector_room_status($roomId, $twoCams ? 2 : 1),
]);
