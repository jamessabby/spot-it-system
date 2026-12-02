<?php
/**
 * S.P.O.T.-IT — Approve Claim (pending → verified)
 * auth/approve_claim.php
 *
 * POST { claim_id, note?, csrf_token }. Returns JSON. Admin/staff only.
 *
 * MICROSERVICES: writes spotit_lf_db.claims; audit → monitor DB; notification → auth DB.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}
ms_require_auth('../pages/login.php');
if (!in_array($_SESSION['user_role'] ?? '', ['staff', 'admin'], true)) {
    ms_json(['success' => false, 'message' => 'Staff or admin role required.'], 403);
}
spotit_require_csrf();

$claim_id  = (int)($_POST['claim_id'] ?? 0);
$note      = trim((string)($_POST['note'] ?? ''));
$actorId   = (int)$_SESSION['user_id'];
$actorName = $_SESSION['user_name'] ?? 'Staff';

if (!$claim_id) {
    ms_json(['success' => false, 'message' => 'claim_id is required.']);
}

// Conditional UPDATE: the status check and the write are one statement, so two
// staff clicking Approve at once cannot both "win", and a claim rejected in
// another tab a moment ago cannot be approved afterwards.
$upd = $lfPdo->prepare(
    "UPDATE claims
        SET status = 'verified',
            verified_by = ?,
            verification_notes = CONCAT(COALESCE(verification_notes,''), '\n[', NOW(), '] Approved by ', ?, ?)
      WHERE id = ? AND status = 'pending'"
);
$upd->execute([$actorId, $actorName, $note !== '' ? " — {$note}" : '', $claim_id]);

if ($upd->rowCount() !== 1) {
    $cur = $lfPdo->prepare("SELECT status FROM claims WHERE id = ?");
    $cur->execute([$claim_id]);
    $status = $cur->fetchColumn();
    ms_json(['success' => false, 'message' => $status === false
        ? 'Claim not found.'
        : "Only pending claims can be approved (this one is '{$status}')."]);
}

$row = $lfPdo->prepare(
    "SELECT c.user_id, r.item_description, r.room_id, r.detection_id
       FROM claims c LEFT JOIN recovered_items r ON r.recovery_id = c.recovery_id
      WHERE c.id = ?"
);
$row->execute([$claim_id]);
$info = $row->fetch() ?: [];
$itemDesc = $info['item_description'] ?? 'your item';

try {
    $monitorPdo->prepare(
        "INSERT INTO monitoring_logs (room_id, event_type, event_message, triggered_by, logged_at)
         VALUES (?, 'claim_verified', ?, ?, NOW())"
    )->execute([
        $info['room_id'] ?? null,
        "Claim #{$claim_id} APPROVED (awaiting handoff) by {$actorName} (user_id:{$actorId}). Item: {$itemDesc}",
        $actorId,
    ]);
} catch (Throwable $e) { /* non-critical */ }

if (!empty($info['user_id'])) {
    try {
        ms_notify(
            $authPdo, [(int)$info['user_id']], 'claim_verified',
            'Claim Approved — Bring Your ID',
            "Your claim for '{$itemDesc}' (Claim #{$claim_id}) was approved. " .
            "Bring your university ID to the Dispensing Room to collect it.",
            (int)($info['detection_id'] ?? 0), $info['room_id'] ?? '', $claim_id,
            'dashboard-student.php'
        );
    } catch (Throwable $e) { /* non-critical */ }
}

ms_json(['success' => true, 'claim_id' => $claim_id, 'new_status' => 'verified']);
