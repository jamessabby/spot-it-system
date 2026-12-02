<?php
/**
 * S.P.O.T.-IT — User Management actions
 * auth/manage_user.php   POST { user_id, action, reason?, csrf_token } → JSON
 *
 * Actions (migration 21):
 *   archive       cannot sign in; everything kept; reversible (restore)
 *   ban           cannot sign in; reason required; reversible (restore)
 *   restore       back to active
 *   delete        erase personal data (name, email, ID, password, Microsoft
 *                 link, profile, photo). The row stays: claims, posts and
 *                 notifications in other service databases point at its id,
 *                 and who collected which item is an audit record (§3c).
 *                 Not reversible.
 *   make_admin / make_student   change the role
 *
 * Rules, checked here (not only in the page): admin only + CSRF; never your
 * own account; never the last active admin (archive, ban, delete, demote).
 * is_active is kept equal to (account_status = 'active'), so the existing
 * sign-in checks apply. Archive / ban / delete also add the id to the revoked
 * list (config/env.php), which signs the person out on their next request.
 *
 * MICROSERVICES: auth db (users), user db (user_profiles, on delete),
 * monitor db (monitoring_logs, the audit trail) — same as delete_account.php.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true)) ms_json(['success' => false, 'message' => 'Admin role required.'], 403);
spotit_require_csrf();

$actorId   = (int)$_SESSION['user_id'];
$actorName = $_SESSION['user_name'] ?? 'Admin';
$targetId  = (int)($_POST['user_id'] ?? 0);
$action    = (string)($_POST['action'] ?? '');
$reason    = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);

$allowed = ['archive', 'ban', 'restore', 'delete', 'make_admin', 'make_student'];
if (!$targetId || !in_array($action, $allowed, true)) ms_json(['success' => false, 'message' => 'Unknown action.'], 400);
if ($targetId === $actorId) ms_json(['success' => false, 'message' => 'You cannot change your own account here.']);

$u = am_user($authPdo, $targetId);
if (!$u) ms_json(['success' => false, 'message' => 'Account not found.'], 404);
if ($u['account_status'] === 'deleted') ms_json(['success' => false, 'message' => 'This account was deleted; nothing more can be done with it.']);

$isAdmin = in_array($u['role'], ['admin', 'staff'], true);
$removesAdmin = $isAdmin && $u['account_status'] === 'active'
             && in_array($action, ['archive', 'ban', 'delete', 'make_student'], true);
if ($removesAdmin && am_active_admin_count($authPdo) <= 1) {
    ms_json(['success' => false, 'message' => 'This is the only active admin. Make another admin first.']);
}

$setStatus = function (string $status, ?string $why) use ($authPdo, $targetId, $actorId) {
    $authPdo->prepare("UPDATE users SET account_status = ?, is_active = ?, status_reason = ?, status_by = ?, status_at = NOW() WHERE id = ?")
            ->execute([$status, $status === 'active' ? 1 : 0, $why, $actorId, $targetId]);
};

switch ($action) {
    case 'archive':
        if ($u['account_status'] === 'archived') ms_json(['success' => false, 'message' => 'Already archived.']);
        $setStatus('archived', $reason ?: null);
        spotit_set_revoked($targetId, true);
        $msg = "{$u['full_name']} is archived and can no longer sign in.";
        break;
    case 'ban':
        if ($reason === '') ms_json(['success' => false, 'field' => 'reason', 'message' => 'Give a reason for the ban.']);
        if ($u['account_status'] === 'banned') ms_json(['success' => false, 'message' => 'Already banned.']);
        $setStatus('banned', $reason);
        spotit_set_revoked($targetId, true);
        $msg = "{$u['full_name']} is banned.";
        break;
    case 'restore':
        if ($u['account_status'] === 'active') ms_json(['success' => false, 'message' => 'Already active.']);
        $setStatus('active', null);
        spotit_set_revoked($targetId, false);
        $msg = "{$u['full_name']} can sign in again.";
        break;
    case 'delete':
        // Erase the personal data; keep the row for the records that point at it.
        $authPdo->prepare(
            "UPDATE users SET full_name = 'Deleted user', email = ?, id_number = NULL, password_hash = NULL,
                    microsoft_id = NULL, avatar = NULL, verification_token = NULL, role = 'student',
                    account_status = 'deleted', is_active = 0, status_reason = ?, status_by = ?, status_at = NOW()
              WHERE id = ?"
        )->execute(["deleted-{$targetId}@removed.invalid", $reason ?: null, $actorId, $targetId]);
        try {
            $p = $userPdo->prepare("SELECT profile_pic FROM user_profiles WHERE user_id = ? LIMIT 1");
            $p->execute([$targetId]);
            $pic = basename((string)($p->fetchColumn() ?: ''));
            if ($pic !== '' && preg_match('/^u\d+_[a-f0-9]{16}\.(jpg|png|webp)$/', $pic)) @unlink(__DIR__ . '/../uploads/avatars/' . $pic);
            $userPdo->prepare("UPDATE user_profiles SET phone = NULL, course = NULL, year_level = NULL, profile_pic = NULL WHERE user_id = ?")
                    ->execute([$targetId]);
        } catch (Throwable $e) { error_log('[SPOT-IT] manage_user delete profile cleanup: ' . $e->getMessage()); }
        spotit_set_revoked($targetId, true);
        $msg = 'The account was deleted and its personal data erased.';
        break;
    case 'make_admin':
    case 'make_student':
        $toAdmin = $action === 'make_admin';
        if ($toAdmin === $isAdmin) ms_json(['success' => false, 'message' => $toAdmin ? 'Already an admin.' : 'Already a student.']);
        $authPdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$toAdmin ? 'admin' : 'student', $targetId]);
        // Signed out once, so their next sign-in carries the new role (a demoted
        // admin loses the admin pages at once). Sign-in clears the revoked entry.
        spotit_set_revoked($targetId, true);
        $msg = $toAdmin ? "{$u['full_name']} is now an admin (from their next sign-in)."
                        : "{$u['full_name']} is now a student and has been signed out.";
        break;
}

try {
    $monitorPdo->prepare("INSERT INTO monitoring_logs (event_type, event_message, triggered_by, logged_at) VALUES ('account_admin', ?, ?, NOW())")
               ->execute(["User #{$targetId}: {$action} by {$actorName} (ID:{$actorId})" . ($reason !== '' ? " · reason: {$reason}" : ''), $actorId]);
} catch (Throwable $e) { /* non-critical */ }

$fresh = $authPdo->prepare("SELECT id, role, account_status, status_reason FROM users WHERE id = ?");
$fresh->execute([$targetId]);
ms_json(['success' => true, 'message' => $msg, 'user' => $fresh->fetch()]);
