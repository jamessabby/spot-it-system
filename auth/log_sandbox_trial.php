<?php
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}

ms_require_auth('../pages/login.php');

if (!in_array($_SESSION['user_role'] ?? '', ['staff', 'admin'], true)) {
    ms_json(['success' => false, 'message' => 'Unauthorized.'], 403);
}

spotit_require_csrf();

$action = $_POST['action'] ?? '';

if ($action === 'clear') {
    // Sandbox only. This was TRUNCATE TABLE: one click in the Desk
    // Sandbox would also have erased every lab trial (the Chapter 4 evidence).
    try {
        $monitorPdo->query("DELETE FROM accuracy_trials WHERE room_id IS NULL OR room_id = 'DESK'");
        ms_json(['success' => true, 'message' => 'Sandbox trial logs cleared (lab trials kept).']);
    } catch (PDOException $e) {
        ms_json(['success' => false, 'message' => 'Failed to clear logs.']);
    }
}

$expected = $_POST['expected'] ?? '';
$detected = $_POST['detected'] ?? '';
$notes = trim($_POST['notes'] ?? '');
// Optional attribution (migration 18). The Desk Sandbox sends none of these, so
// its trials are stored exactly as before (NULL = sandbox).
$roomId   = strtoupper(trim((string)($_POST['room_id'] ?? '')));
$roomId   = preg_match('/^[A-Z0-9_]{1,20}$/', $roomId) ? $roomId : null;
$cameraNo = in_array((int)($_POST['camera_no'] ?? 0), [1, 2], true) ? (int)$_POST['camera_no'] : null;
$roiLabel = mb_substr(trim((string)($_POST['roi_label'] ?? '')), 0, 150) ?: null;
$scenarios = ['removal', 'return', 'occlusion_present', 'occlusion_removed', 'nudge', 'no_change', 'other'];
$scenario = in_array($_POST['scenario'] ?? '', $scenarios, true) ? $_POST['scenario'] : null;
$respSec  = isset($_POST['response_sec']) && $_POST['response_sec'] !== '' && is_numeric($_POST['response_sec'])
          ? max(0, min(9999, round((float)$_POST['response_sec'], 2))) : null;
$notes    = mb_substr($notes, 0, 300);

if (!in_array($expected, ['present', 'absent'], true) || !in_array($detected, ['present', 'absent'], true)) {
    ms_json(['success' => false, 'message' => 'Invalid classification parameters.']);
}

// Classification mapping:
// Positive: Absent (missing/deviation event occurred)
// Negative: Present (normal)
if ($expected === 'absent' && $detected === 'absent') {
    $classification = 'TP';
} elseif ($expected === 'present' && $detected === 'absent') {
    $classification = 'FP';
} elseif ($expected === 'present' && $detected === 'present') {
    $classification = 'TN';
} else { // expected === 'absent' && detected === 'present'
    $classification = 'FN';
}

try {
    $stmt = $monitorPdo->prepare("
        INSERT INTO accuracy_trials (room_id, camera_no, roi_label, scenario, expected_state, detected_state,
                                     classification, response_sec, notes, trial_timestamp)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $stmt->execute([$roomId, $cameraNo, $roiLabel, $scenario, $expected, $detected, $classification, $respSec, $notes]);
    ms_json(['success' => true, 'message' => 'Trial logged successfully.', 'classification' => $classification]);
} catch (PDOException $e) {
    ms_json(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
