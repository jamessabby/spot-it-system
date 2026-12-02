<?php
/**
 * S.P.O.T.-IT — Save ROIs Handler
 * auth/save_rois.php
 *
 * POST endpoint. Saves ROI inspection zones for a specified room.
 * Updates JSON configuration files and registered_lab_items in spotit_monitor_db.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$role = $_SESSION['user_role'] ?? '';
if (!in_array($role, ['admin', 'staff'], true)) {
    ms_json(['success' => false, 'message' => 'Unauthorized access.'], 403);
}

spotit_require_csrf();

$roomId   = strtoupper(trim($_POST['room_id'] ?? 'DESK'));
$roisJson = $_POST['rois'] ?? '';
require_once __DIR__ . '/detector_state.php';

// ── Which camera ─────────────────────────────────────────────────
// Two-camera rooms: camera 1 = LEFT, camera 2 = RIGHT. Each camera has its own
// ROI file (data/rois/<ROOM>.json / <ROOM>_CAM02.json) and its own rows in
// registered_lab_items (camera_no), so saving one side never touches the other.
// Labels get the side prefix L_ / R_, which keeps every zone label unique in
// the room — the designated-camera rule that prevents duplicate events.
// One-camera rooms behave exactly as before: no prefix, whole room replaced.
$camera = detector_camera_param();
$camStmt = $monitorPdo->prepare("SELECT camera_count FROM rooms WHERE room_id = ? LIMIT 1");
$camStmt->execute([$roomId]);
$twoCams = (int)($camStmt->fetchColumn() ?: 1) === 2;
if ($camera === 2 && !$twoCams) {
    ms_json(['success' => false, 'message' => "{$roomId} is set to 1 camera. Set it to 2 cameras in Room Setup first."]);
}
$fileKey = detector_key($roomId, $camera);
$sidePrefix = $twoCams ? ($camera === 2 ? 'R_' : 'L_') : '';

$rois = json_decode($roisJson, true);
if (!is_array($rois)) {
    ms_json(['success' => false, 'message' => 'Invalid ROI payload structure.']);
}

// The ROI editors draw on {ROOM}_baseline.jpg at its native size, so that image's
// dimensions ARE the coordinate space of these boxes. Stamping them onto every
// ROI lets main.py refuse to judge a live frame of a different size (a camera
// resolution change or a silent stream2 fallback) instead of silently comparing
// the wrong pixels. If the baseline is missing, the stamp is omitted and main.py
// treats the file as legacy — it never guesses a size.
$frameW = $frameH = null;
$baselineFile = detector_baseline_copy_file($fileKey);
if (is_file($baselineFile) && ($dims = @getimagesize($baselineFile))) {
    [$frameW, $frameH] = [(int)$dims[0], (int)$dims[1]];
}

// Format Python ROI payload
$pyRois = [];
foreach ($rois as $r) {
    $label = trim($r['label'] ?? 'object');
    if ($sidePrefix !== '') {
        // Re-prefix: a zone copied or renamed from the other side keeps one prefix.
        $label = $sidePrefix . preg_replace('/^([LR]_)+/i', '', $label);   // all repeated prefixes (L_L_x -> L_x)
    }
    $entry = [
        'label' => $label,
        'tier'  => trim($r['tier'] ?? 'tier1'),
        'x'     => (int)($r['x'] ?? 0),
        'y'     => (int)($r['y'] ?? 0),
        'w'     => (int)($r['w'] ?? 50),
        'h'     => (int)($r['h'] ?? 50)
    ];
    if ($frameW && $frameH) {
        $entry['frame_w'] = $frameW;
        $entry['frame_h'] = $frameH;
    }
    $pyRois[] = $entry;
}

// 1. Write to per-room JSON file for Python main.py detector
$targetJson = __DIR__ . "/../data/rois/{$fileKey}.json";
if (@file_put_contents($targetJson, json_encode($pyRois, JSON_PRETTY_PRINT)) === false) {
    ms_json(['success' => false, 'message' => "Failed to write ROI configuration file: data/rois/{$fileKey}.json"]);
}

// 2. Database Sync: registered_lab_items & rooms table
try {
    // Auto-heal: Ensure room_id exists in rooms table to satisfy FK constraint
    $checkRoom = $monitorPdo->prepare("SELECT COUNT(*) FROM rooms WHERE room_id = ?");
    $checkRoom->execute([$roomId]);
    if (!$checkRoom->fetchColumn()) {
        $monitorPdo->prepare("
            INSERT INTO rooms (room_id, room_name, floor, room_type, camera_count, camera_ip, camera_user, camera_pass, baseline_count, monitoring_status, is_active)
            VALUES (?, ?, '1st Floor', 'Lab', 1, ?, ?, ?, 0, 'active', 1)
        ")->execute([
            $roomId,
            $roomId === 'DESK' ? 'Sandbox Desk' : "Room {$roomId}",
            DESK_CAMERA_IP, DESK_CAMERA_USER, DESK_CAMERA_PASS,
        ]);
    }

    $monitorPdo->beginTransaction();

    // Clear previous ROI registrations for this room
    // Two cameras: replace only this camera's zones. One camera: the whole room,
    // exactly as before.
    if ($twoCams) {
        $monitorPdo->prepare("DELETE FROM registered_lab_items WHERE room_id = ? AND camera_no = ?")->execute([$roomId, $camera]);
    } else {
        $monitorPdo->prepare("DELETE FROM registered_lab_items WHERE room_id = ?")->execute([$roomId]);
    }

    // Insert newly registered ROI items
    $insertStmt = $monitorPdo->prepare("
        INSERT INTO registered_lab_items (room_id, item_name, roi_label, camera_no, expected_count, tier, bounding_box, registered_by, registered_at)
        VALUES (?, ?, ?, ?, 1, ?, ?, ?, NOW())
    ");

    $registeredBy = $_SESSION['user_id'] ?? null;

    foreach ($pyRois as $r) {
        $label = $r['label'];
        $tier  = in_array($r['tier'], ['tier1', 'tier2', 'tier3', 'tier4'], true) ? $r['tier'] : 'tier1';
        $bbox  = json_encode(['x' => $r['x'], 'y' => $r['y'], 'w' => $r['w'], 'h' => $r['h']]);

        $insertStmt->execute([
            $roomId,
            ucwords(str_replace('_', ' ', $label)),
            $label,
            $camera,
            $tier,
            $bbox,
            $registeredBy
        ]);
    }

    // Update baseline count and calibration timestamp in rooms table
    $updateRoom = $monitorPdo->prepare("
        UPDATE rooms 
        SET baseline_count = ?, monitoring_status = 'active', last_calibrated = NOW()
        WHERE room_id = ?
    ");
    // Baseline count = every registered zone in the room, both cameras.
    $cnt = $monitorPdo->prepare("SELECT COUNT(*) FROM registered_lab_items WHERE room_id = ?");
    $cnt->execute([$roomId]);
    $updateRoom->execute([(int)$cnt->fetchColumn(), $roomId]);

    $monitorPdo->commit();

    // 3. Write dynamic reload signal to detection_mode.json so main.py immediately reloads
    $dmFile = __DIR__ . '/../data/detection_mode.json';
    if (file_exists($dmFile)) {
        $dm = json_decode(file_get_contents($dmFile), true) ?: [];
        $dm['reset_rois'] = true;
        $dm['reset_paused'] = true;
        $dm = detector_tag_signal($dm, 'reset', $roomId);
        $dm['updated_at'] = date('Y-m-d H:i:s');
        @file_put_contents($dmFile, json_encode($dm, JSON_PRETTY_PRINT));
    }

    ms_log_action($monitorPdo, $roomId, 'zones_saved', count($pyRois) . " zone(s) saved for {$roomId} camera {$camera}" . ' by ' . ($_SESSION['user_name'] ?? 'admin') . '.');
    ms_json(['success' => true, 'message' => $twoCams
        ? 'Camera ' . $camera . ' (' . detector_camera_side($camera) . ') zones saved.'
        : 'ROI configurations saved successfully.']);

} catch (Throwable $e) {
    if ($monitorPdo->inTransaction()) {
        $monitorPdo->rollBack();
    }
    ms_json(['success' => false, 'message' => 'Database error: ' . $e->getMessage()], 500);
}
