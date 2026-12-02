<?php
/**
 * S.P.O.T.-IT — Detection Ingest Endpoint
 * auth/ingest_detection.php
 *
 * POST endpoint called exclusively by the Python/OpenCV module.
 * Secured by SPOTIT_DETECTION_KEY.
 *
 * Previous fixes retained: G1 duplicate suppression, G2 monitoring_logs.
 * MICROSERVICES: Writes to spotit_monitor_db only.
 */
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../services/monitoring/db.php';
require_once __DIR__ . '/snapshot_naming.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit();
}

// ── API key auth ──────────────────────────────────────────────────────────────
// Use the constant resolved by config/env.php rather than reading getenv() again
// here: env.php also honours config/env.local.php, which is where the production
// key actually lives. Reading the raw environment would silently ignore it and
// leave this endpoint accepting the shipped placeholder key.
define('DETECTION_API_KEY', SPOTIT_DETECTION_KEY);
$provided_key = trim($_POST['api_key'] ?? $_SERVER['HTTP_X_SPOTIT_KEY'] ?? '');
if (!hash_equals(DETECTION_API_KEY, $provided_key)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit();
}

// ── Action-based Routing (Snapshot B / Mass Deviation) ────────────────────────
$action = trim($_POST['action'] ?? '');

if ($action === 'snapshot_b') {
    $detection_id = (int)($_POST['detection_id'] ?? 0);
    if (!$detection_id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'detection_id is required for snapshot_b.']);
        exit();
    }

    $snapshot_path_b = null;
    if (!empty($_FILES['snapshot']['tmp_name']) && is_uploaded_file($_FILES['snapshot']['tmp_name'])) {
        $ext      = pathinfo($_FILES['snapshot']['name'], PATHINFO_EXTENSION) ?: 'jpg';
        $filename = date('Ymd_His') . '_' . $detection_id . '_b_' . uniqid() . '.' . $ext;
        $dest     = SNAPSHOT_PATH . $filename;

        if (move_uploaded_file($_FILES['snapshot']['tmp_name'], $dest)) {
            $snapshot_path_b = $filename;
        }
    }

    if (!$snapshot_path_b) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Failed to upload snapshot B.']);
        exit();
    }

    try {
        $monitorPdo = getMonitorDB();
        
        // Update the detection record with snapshot B
        $stmt = $monitorPdo->prepare("UPDATE detections SET snapshot_path_b = ?, status = 'confirmed_missing' WHERE detection_id = ?");
        $stmt->execute([$snapshot_path_b, $detection_id]);

        // Get details for logging
        $stmtDetails = $monitorPdo->prepare("SELECT room_id, object_zone FROM detections WHERE detection_id = ?");
        $stmtDetails->execute([$detection_id]);
        $details = $stmtDetails->fetch();
        $room_id = $details ? $details['room_id'] : 'UNKNOWN';
        $object_zone = $details ? $details['object_zone'] : 'UNKNOWN';

        // Log it
        $monitorPdo->prepare(
            "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
             VALUES (?, 'detection_update', ?, 0, NOW())"
        )->execute([
            $room_id,
            "Snapshot B (secondary interaction) uploaded for Detection #{$detection_id} in {$object_zone}"
        ]);

        echo json_encode([
            'success'      => true,
            'message'      => 'Snapshot B uploaded successfully.',
            'detection_id' => $detection_id
        ]);
        exit();
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error.', 'detail' => $e->getMessage()]);
        exit();
    }
}

if ($action === 'item_recovered') {
    $room_id     = trim($_POST['room_id'] ?? 'DESK');
    $object_zone = trim($_POST['object_zone'] ?? '');
    
    if ($object_zone) {
        try {
            $monitorPdo = getMonitorDB();
            $camNo = (int)($_POST['camera_no'] ?? 1) === 2 ? 2 : 1;
            // The detector may send the frame of the item back in its zone
            //. It becomes the event's Snapshot B ("item back"),
            // replacing an earlier interaction frame. Same private file-name
            // pattern as Snapshot B ({date}_{id}_b_*), so uploads/.htaccess
            // keeps it behind auth/snapshot.php. No picture = old behaviour.
            $open = $monitorPdo->prepare(
                "SELECT detection_id FROM detections
                  WHERE room_id = ? AND object_zone = ? AND camera_no = ? AND status IN ('pending', 'potential', 'confirmed_missing')
                  ORDER BY detection_id DESC LIMIT 1"
            );
            $open->execute([$room_id, $object_zone, $camNo]);
            $openId = (int)$open->fetchColumn();
            $recoveredSnap = null;
            if ($openId && !empty($_FILES['snapshot']['tmp_name']) && is_uploaded_file($_FILES['snapshot']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['snapshot']['name'], PATHINFO_EXTENSION) ?: 'jpg');
                if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) $ext = 'jpg';
                $fn = date('Ymd_His') . '_' . $openId . '_b_' . uniqid() . '.' . $ext;
                if (move_uploaded_file($_FILES['snapshot']['tmp_name'], SNAPSHOT_PATH . $fn)) $recoveredSnap = $fn;
            }
            $stmt = $monitorPdo->prepare("
                UPDATE detections
                SET status = 'recovered', updated_at = NOW(),
                    snapshot_path_b = COALESCE(?, snapshot_path_b)
                WHERE room_id = ? AND object_zone = ? AND camera_no = ? AND status IN ('pending', 'potential', 'confirmed_missing')
            ");
            $stmt->execute([$recoveredSnap, $room_id, $object_zone, $camNo]);

            // Only when an open event was actually resolved (no log for a repeat report).
            if ($stmt->rowCount() > 0) {
                $monitorPdo->prepare(
                    "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
                     VALUES (?, 'item_recovered', ?, 0, NOW())"
                )->execute([$room_id, "Item '{$object_zone}' automatically detected as physically restored on camera feed."]);
            }
        } catch (Throwable $e) {
            // Ignore DB errors
        }
    }

    echo json_encode(['success' => true, 'message' => 'Item auto-marked as recovered']);
    exit();
}

if ($action === 'escalate_status') {
    $detection_id = (int)($_POST['detection_id'] ?? 0);
    $status       = trim($_POST['status'] ?? 'confirmed_missing');
    if ($detection_id) {
        try {
            $monitorPdo = getMonitorDB();
            $stmt = $monitorPdo->prepare("UPDATE detections SET status = ?, updated_at = NOW() WHERE detection_id = ?");
            $stmt->execute([$status, $detection_id]);
        } catch (Throwable $e) {
            // Ignore DB errors
        }
    }
    echo json_encode(['success' => true]);
    exit();
}

// Lights off / back on, per camera (main.py update_lights_state). Detection on
// that camera is on hold while the light is off; this only records it.
if ($action === 'lighting') {
    $room_id = preg_match('/^[A-Z0-9_]{1,20}$/', $r = strtoupper(trim($_POST['room_id'] ?? ''))) ? $r : '';
    $off     = ($_POST['state'] ?? '') === 'off';
    $camNo   = (int)($_POST['camera_no'] ?? 1) === 2 ? 2 : 1;
    $shift   = number_format((float)($_POST['shift'] ?? 0), 2);
    if ($room_id !== '') {
        try {
            $side = $camNo === 2 ? 'camera 2 / RIGHT' : 'camera 1 / LEFT';
            $msg  = $off
                ? "Lights off or lighting changed on {$side} (shift {$shift}): detection on hold."
                : "Lighting back to normal on {$side} (shift {$shift}): detection resumed.";
            getMonitorDB()->prepare(
                "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
                 VALUES (?, ?, ?, 0, NOW())"
            )->execute([$room_id, $off ? 'lighting_changed' : 'lighting_restored', $msg]);
        } catch (Throwable $e) {
            // A log failure must never disturb the detector.
        }
    }
    echo json_encode(['success' => true]);
    exit();
}

if ($action === 'mass_deviation') {
    $room_id = trim($_POST['room_id'] ?? '');
    if (!$room_id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'room_id is required for mass_deviation.']);
        exit();
    }

    try {
        $monitorPdo = getMonitorDB();
        
        // Pause monitoring for the room
        $stmt = $monitorPdo->prepare("UPDATE rooms SET monitoring_status = 'inactive' WHERE room_id = ?");
        $stmt->execute([$room_id]);

        // Log mass-deviation alert
        $monitorPdo->prepare(
            "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
             VALUES (?, 'mass_deviation', 'Mass deviation detected. Room monitoring paused. Recalibration required.', 0, NOW())"
        )->execute([$room_id]);

        echo json_encode([
            'success' => true,
            'message' => 'Room monitoring paused due to mass deviation.'
        ]);
        exit();
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error.', 'detail' => $e->getMessage()]);
        exit();
    }
}

// ── Inputs ────────────────────────────────────────────────────────────────────
$room_id        = trim($_POST['room_id']         ?? '');
$object_type    = trim($_POST['object_type']     ?? '');
$object_zone    = trim($_POST['object_zone']     ?? '');
$baseline_count = (int)($_POST['baseline_count'] ?? 0);
$live_count     = (int)($_POST['live_count']     ?? 0);
// Which camera raised it (migration 14). Camera 1's detector does
// not send this field at all, so its events are stored exactly as before (1).
$camera_no      = (int)($_POST['camera_no'] ?? 1) === 2 ? 2 : 1;

if (!$room_id || !$object_zone) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'room_id and object_zone are required.']);
    exit();
}

$deviation = $live_count - $baseline_count;
// Every new detection waits for a person: staff verify it or mark it a false alarm.
$validation_status = 'pending_review';

// ── G1: Strict Duplicate suppression per object zone ──────────────────────────
try {
    $monitorPdo = getMonitorDB();
    // Match any active detection for this zone (within 24h) OR recent dismissed alert within 15 min.
    // Recovered items are considered resolved and will create a new detection row when removed again.
    $existing = $monitorPdo->prepare(
        "SELECT detection_id, status FROM detections
         WHERE room_id = ? AND object_zone = ? AND camera_no = ?
           AND (
             (status IN ('pending','potential','confirmed_missing') AND detected_at >= NOW() - INTERVAL 24 HOUR)
             OR (status = 'dismissed' AND detected_at >= NOW() - INTERVAL 15 MINUTE)
           )
         ORDER BY detection_id DESC LIMIT 1"
    );
    $existing->execute([$room_id, $object_zone, $camera_no]);
    $dup = $existing->fetch();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'DB error during duplicate check.']);
    exit();
}

// ── Save snapshot under a unique per-event name ───────────────────────────────
// Used to "preserve" the name main.py sent ({label}_registered_N.jpg /
// {label}_snapshot_A.jpg) verbatim. main.py reuses that same name for every
// event on that ROI, so this was silently overwriting an earlier event's
// evidence on disk the next time the same zone fired — the DB kept a detection
// row pointing at a file that had since become a different event's pixels
// (CLAUDE.md "Evidence caveat"). Every upload now gets its own name;
// the name main.py sent is discarded after extension validation. main.py's own
// local filenames (used for its progression-sequence file reuse, see
// save_snapshot() / registered_seq_count) are untouched — this only changes the
// name the file is persisted under server-side.
$snapshot_path = null;
if (!empty($_FILES['snapshot']['tmp_name']) && is_uploaded_file($_FILES['snapshot']['tmp_name'])) {
    $filename = spotit_unique_snapshot_filename($room_id, $object_zone, $_FILES['snapshot']['name']);
    $dest = SNAPSHOT_PATH . $filename;
    if (move_uploaded_file($_FILES['snapshot']['tmp_name'], $dest)) {
        $snapshot_path = $filename;
    }
}

try {
    if ($dup) {
        // UPDATE existing detection row (prevent duplicate notifications)
        $monitorPdo->prepare(
            "UPDATE detections SET
               status              = 'confirmed_missing',
               live_count          = ?,
               baseline_count      = ?,
               snapshot_path       = COALESCE(?, snapshot_path),
               updated_at          = NOW()
             WHERE detection_id = ?"
        )->execute([
            $live_count, $baseline_count,
            $snapshot_path,
            $dup['detection_id'],
        ]);
        $detection_id = $dup['detection_id'];
        $action = 'updated';
    } else {
        // INSERT new
        $monitorPdo->prepare(
            "INSERT INTO detections
               (room_id, object_type, object_zone, camera_no, detected_at,
                snapshot_path, baseline_count, live_count,
                validation_status, status)
             VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, ?, 'pending')"
        )->execute([
            $room_id, $object_type, $object_zone, $camera_no,
            $snapshot_path, $baseline_count, $live_count,
            $validation_status,
        ]);
        $detection_id = (int)$monitorPdo->lastInsertId();
        $action = 'inserted';
    }

    // One log line per real change: a new event, or an open one
    // escalating to confirmed_missing. A repeated report of an item that is
    // already confirmed missing updates the row but adds no identical log line.
    if ($action === 'inserted' || ($dup['status'] ?? '') !== 'confirmed_missing') {
        $monitorPdo->prepare(
            "INSERT INTO monitoring_logs
               (room_id, event_type, event_message, triggered_by, logged_at)
             VALUES (?, 'detection', ?, 0, NOW())"
        )->execute([
            $room_id,
            "Detection #{$detection_id} [{$action}]: {$object_zone}" . ($camera_no === 2 ? ' (camera 2 / RIGHT)' : '') . " deviation={$deviation}"
        ]);
    }

    // ── G3: Create in-app notification immediately for all admins and staff ──────
    if ($action === 'inserted') {
        try {
            require_once __DIR__ . '/../services/auth/db.php';
            $authPdo = getAuthDB();
            
            $usersStmt = $authPdo->prepare("SELECT id FROM users WHERE role IN ('admin', 'staff') AND is_active = 1");
            $usersStmt->execute();
            $targetUsers = $usersStmt->fetchAll();
            
            $notifStmt = $authPdo->prepare(
                "INSERT INTO notifications 
                   (user_id, type, title, body, detection_id, room_id, is_read, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, NOW())"
            );
            
            $notifTitle = "New Deviation Detected — {$object_zone}";
            $notifBody  = "Item in {$room_id} has been reported missing.";
            $notifType  = 'potential_lost';
            
            foreach ($targetUsers as $u) {
                $notifStmt->execute([
                    $u['id'], 
                    $notifType, 
                    $notifTitle, 
                    $notifBody, 
                    $detection_id, 
                    $room_id
                ]);
            }
        } catch (Throwable $notifEx) {
            // Fail silently so a notification database issue doesn't crash the camera stream ingest
        }
    }

    echo json_encode([
        'success'           => true,
        'action'            => $action,
        'detection_id'      => $detection_id,
        'deviation'         => $deviation,
        'validation_status' => $validation_status,
        'stage'             => ms_detection_stage(date('Y-m-d H:i:s')),
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error during detection save.',
        'detail'  => $e->getMessage(),
    ]);
}
