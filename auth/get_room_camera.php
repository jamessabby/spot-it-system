<?php
/**
 * S.P.O.T.-IT — Get Room Camera Config Endpoint
 * auth/get_room_camera.php
 *
 * GET: Returns camera configurations (ip, user, pass, and RTSP URL) for a specified room.
 * Accessible by Python daemon (API Key auth) or Admin session.
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/detector_state.php';
header('Content-Type: application/json; charset=utf-8');

$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '';
$isValidKey = false;
if ($apiKey !== '') {
    // The configured key (env.php -> env.local.php), same as every other detector
    // endpoint. Reading getenv() directly ignored env.local.php's real key.
    $expectedKey = SPOTIT_DETECTION_KEY;
    $isValidKey = hash_equals($expectedKey, $apiKey);
}

if (!$isValidKey && !in_array($_SESSION['user_role'] ?? '', ['staff', 'admin'], true)) {
    ms_json(['success' => false, 'message' => 'Unauthorized'], 403);
}

// Camera 2: asked for as camera=2, or with the camera-2 key
// "<ROOM>_CAM02". Without either, this answers exactly as before (camera 1).
[$roomId, $camera] = detector_parse_key($_GET['room_id'] ?? '');
if ($camera === 1) $camera = detector_camera_param();
if ($roomId === '') {
    ms_json(['success' => false, 'message' => 'room_id required'], 400);
}

try {
    $stmt = $monitorPdo->prepare("SELECT camera_ip, camera_user, camera_pass, camera2_ip, camera2_user, camera2_pass,
                                         camera_count, is_enabled FROM rooms WHERE room_id = ? LIMIT 1");
    $stmt->execute([$roomId]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($room && $camera === 2) {
        // Camera 2 exists only while the room is set to 2 cameras.
        $two = (int)$room['camera_count'] === 2;
        $room['camera_ip']   = $two ? $room['camera2_ip'] : null;
        $room['camera_user'] = $room['camera2_user'];
        $room['camera_pass'] = $room['camera2_pass'];
    }

    if (!$room) {
        ms_json(['success' => false, 'message' => 'Room not found'], 404);
    }

    // A disabled room has released its camera. This is the gate that actually
    // stops main.py monitoring a parked room: it reports configured=false, which
    // main.py already handles by dropping to STANDBY rather than crashing.
    // Reported as success:true so the detector treats it as "nothing to watch"
    // instead of a transport failure it should retry.
    if (!(int)($room['is_enabled'] ?? 1)) {
        ms_json([
            'success'    => true,
            'configured' => false,
            'disabled'   => true,
            'message'    => 'Room is disabled. Its camera has been released for reassignment.'
        ]);
    }

    if (empty($room['camera_ip'])) {
        ms_json([
            'success' => true,
            'configured' => false,
            'message' => 'No camera configured for this room.'
        ]);
    } else {
        $ip = $room['camera_ip'];
        $user = $room['camera_user'] ?: 'admin';
        $pass = $room['camera_pass'] ?: '';
        $quality = (($_GET['quality'] ?? '') === 'low') ? 'stream2' : 'stream1';
        
        $rtspUrl = "rtsp://{$user}:{$pass}@{$ip}:554/{$quality}";
        ms_json([
            'success' => true,
            'configured' => true,
            'ip' => $ip,
            'user' => $user,
            'pass' => $pass,
            'rtsp_url' => $rtspUrl
        ]);
    }
} catch (Throwable $e) {
    ms_json(['success' => false, 'message' => 'DB error: ' . $e->getMessage()], 500);
}
