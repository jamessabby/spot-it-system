<?php
/**
 * S.P.O.T.-IT — Archive (delete) a room
 * auth/delete_room.php
 *
 * POST, admin + CSRF. "Delete" in Room Setup ARCHIVES the room: it leaves every
 * list of rooms in service (is_active = 0), stops being watched and releases its
 * camera addresses (is_enabled = 0, monitoring_status = 'inactive'). Its detection
 * history, registered zones and logs are KEPT, because they are the records of
 * what the system detected. The room is listed under Room Cameras -> Archived,
 * and adding a room with the same code later restores it (auth/add_room.php).
 */
require_once __DIR__ . '/service_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}

ms_require_auth('../pages/login.php');
ms_require_role('admin', '../pages/login.php');
spotit_require_csrf();

$roomId = strtoupper(trim((string)($_POST['room_id'] ?? '')));
if (!preg_match('/^[A-Z0-9_]{1,20}$/', $roomId) || $roomId === 'DESK') {
    ms_json(['success' => false, 'message' => 'Room ID is required.']);
}

try {
    $st = $monitorPdo->prepare(
        "UPDATE rooms SET is_active = 0, is_enabled = 0, monitoring_status = 'inactive'
          WHERE room_id = ? AND is_active = 1"
    );
    $st->execute([$roomId]);
    if ($st->rowCount() === 0) ms_json(['success' => false, 'message' => 'Room not found.']);

    ms_log_action($monitorPdo, $roomId, 'room_archived',
        "Room {$roomId} archived by " . ($_SESSION['user_name'] ?? 'admin') . '. Its detection history and logs are kept.');
    ms_json(['success' => true, 'message' => "Room {$roomId} archived. Its history is kept."]);
} catch (PDOException $e) {
    error_log('[SPOT-IT] delete_room: ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not archive the room. Try again.']);
}
