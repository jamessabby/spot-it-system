<?php
/**
 * S.P.O.T.-IT — Edit Room Handler
 * auth/edit_room.php
 *
 * POST { room_id, room_name, camera_count (1|2), camera_ip/user/pass,
 *        camera2_ip/user/pass, csrf_token }. Admin-only. Returns JSON.
 * The room code cannot change. The floor is re-derived from the code when it
 * follows the MLH301 / MLB205 convention; a legacy code (e.g. ROOM_1) keeps its
 * stored floor. A blank password keeps the stored one; choosing 1 camera
 * clears camera 2. Validation: ms_room_form_input() (shared with add_room.php).
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true)) {
    ms_json(['success' => false, 'message' => 'Unauthorized. Admin role required.'], 403);
}
spotit_require_csrf();

$roomId = strtoupper(trim((string)($_POST['room_id'] ?? '')));
$st = $monitorPdo->prepare("SELECT floor FROM rooms WHERE room_id = ? AND is_active = 1 LIMIT 1");
$st->execute([$roomId]);
$row = $st->fetch();
if (!$row) ms_json(['success' => false, 'message' => 'Room not found.'], 404);

[$d, $err] = ms_room_form_input($monitorPdo, $_POST, $roomId, false);
if ($err) ms_json(['success' => false, 'message' => $err]);
$c1 = $d['cams'][1]; $c2 = $d['cams'][2];
$v = fn($s) => $s !== '' ? $s : null;

$sets = ['room_name = ?', 'floor = ?', 'room_type = NULL', 'camera_count = ?', 'camera_ip = ?', 'camera_user = ?', 'camera2_ip = ?', 'camera2_user = ?'];
$args = [$d['name'], $d['floor'] ?? $row['floor'], $d['count'], $v($c1['ip']), $v($c1['user']), $v($c2['ip']), $v($c2['user'])];
if ($c1['pass'] !== '') { $sets[] = 'camera_pass = ?';  $args[] = $c1['pass']; }
if ($c2['clear'])       { $sets[] = 'camera2_pass = NULL'; }
elseif ($c2['pass'] !== '') { $sets[] = 'camera2_pass = ?'; $args[] = $c2['pass']; }
$args[] = $roomId;

try {
    $monitorPdo->prepare('UPDATE rooms SET ' . implode(', ', $sets) . ' WHERE room_id = ?')->execute($args);
    ms_log_action($monitorPdo, $roomId, 'room_edited', "Room {$roomId} settings changed" . ' by ' . ($_SESSION['user_name'] ?? 'admin') . '.');
    ms_json(['success' => true, 'message' => "Room {$roomId} saved."]);
} catch (PDOException $e) {
    error_log('[SPOT-IT] edit_room: ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not save the room.'], 500);
}
