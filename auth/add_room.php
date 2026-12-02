<?php
/**
 * S.P.O.T.-IT — Add Room Handler
 * auth/add_room.php
 *
 * POST { room_id, room_name, camera_count (1|2), camera_ip/user/pass,
 *        camera2_ip/user/pass, csrf_token }. Admin-only. Returns JSON.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
ms_require_role('admin', '../pages/login.php');
spotit_require_csrf();

$roomId = strtoupper(trim((string)($_POST['room_id'] ?? '')));
[$d, $err] = ms_room_form_input($monitorPdo, $_POST, $roomId, true);
if ($err) ms_json(['success' => false, 'message' => $err]);
$c1 = $d['cams'][1]; $c2 = $d['cams'][2];
$v = fn($s) => $s !== '' ? $s : null;

try {
    $st = $monitorPdo->prepare("SELECT is_active FROM rooms WHERE room_id = ? LIMIT 1");
    $st->execute([$roomId]);
    $existing = $st->fetch();
    $vals = [$d['name'], $d['floor'], $d['count'], $v($c1['ip']), $v($c1['user']), $v($c1['pass']),
             $v($c2['ip']), $v($c2['user']), $v($c2['pass'])];

    if ($existing && $existing['is_active']) ms_json(['success' => false, 'message' => "Room {$roomId} already exists."]);
    if ($existing) {
        // A soft-deleted room with this code: bring it back with the new settings.
        $monitorPdo->prepare(
            "UPDATE rooms SET room_name = ?, floor = ?, room_type = NULL, camera_count = ?,
                    camera_ip = ?, camera_user = ?, camera_pass = ?, camera2_ip = ?, camera2_user = ?, camera2_pass = ?,
                    is_active = 1, is_enabled = 1, monitoring_status = 'inactive'
              WHERE room_id = ?"
        )->execute([...$vals, $roomId]);
        ms_log_action($monitorPdo, $roomId, 'room_added', "Room {$roomId} restored from the archive" . ' by ' . ($_SESSION['user_name'] ?? 'admin') . '.');
        ms_json(['success' => true, 'message' => "Room {$roomId} restored with the new settings."]);
    }
    $monitorPdo->prepare(
        "INSERT INTO rooms (room_id, room_name, floor, room_type, camera_count, camera_ip, camera_user, camera_pass,
                            camera2_ip, camera2_user, camera2_pass, baseline_count, monitoring_status, is_active)
         VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 0, 'inactive', 1)"
    )->execute([$roomId, ...$vals]);
    ms_log_action($monitorPdo, $roomId, 'room_added', "Room {$roomId} added ({$d['floor']}, {$d['count']} camera" . ((int)$d['count'] === 2 ? 's' : '') . ")" . ' by ' . ($_SESSION['user_name'] ?? 'admin') . '.');
    ms_json(['success' => true, 'message' => "Room {$roomId} added ({$d['floor']})."]);
} catch (PDOException $e) {
    error_log('[SPOT-IT] add_room: ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not save the room.'], 500);
}
