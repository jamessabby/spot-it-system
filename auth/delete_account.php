<?php
/**
 * S.P.O.T.-IT — Delete (close) own account
 * auth/delete_account.php
 *
 * POST { password, csrf_token }. Returns JSON { success, redirect }.
 * The user retypes their current password (accounts that never had one —
 * legacy Microsoft-only sign-ups — type their email address instead).
 *
 * What "delete" means here, and why it is not a DELETE:
 *   - users.is_active = 0  -> sign-in and Microsoft sign-in refuse the account
 *     (both already answer "account inactive").
 *   - personal profile data is cleared (phone, course, year, photo file).
 *   - claims, handoffs and posts STAY: who collected which item is an audit
 *     record the lab keeps (CLAUDE.md §3c: archive, do not delete).
 * An admin can reactivate the account from User Management. The last active
 * admin cannot close their own account (the system would have no admin).
 * MICROSERVICES: auth db (users), user db (user_profiles), monitor db (log).
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId = (int)$_SESSION['user_id'];
$given  = (string)($_POST['password'] ?? '');

$st = $authPdo->prepare("SELECT email, password_hash, role FROM users WHERE id = ? AND is_active = 1 LIMIT 1");
$st->execute([$userId]);
$u = $st->fetch();
if (!$u) ms_json(['success' => false, 'message' => 'Account not found.'], 404);

$ok = $u['password_hash']
    ? password_verify($given, $u['password_hash'])
    : hash_equals(strtolower($u['email']), strtolower(trim($given)));
if (!$ok) {
    ms_json(['success' => false, 'field' => 'password',
             'message' => $u['password_hash'] ? 'That password is not correct.' : 'Type your email address exactly to confirm.']);
}

if (in_array($u['role'], ['admin', 'staff'], true)) {
    $n = (int)$authPdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1 AND role IN ('admin','staff')")->fetchColumn();
    if ($n <= 1) ms_json(['success' => false, 'message' => 'You are the only active admin. Make another admin first.']);
}

$authPdo->prepare("UPDATE users SET is_active = 0, account_status = 'archived', status_reason = 'Closed by its owner', status_by = ?, status_at = NOW() WHERE id = ?")
        ->execute([$userId, $userId]);

try {
    $p = $userPdo->prepare("SELECT profile_pic FROM user_profiles WHERE user_id = ? LIMIT 1");
    $p->execute([$userId]);
    $pic = basename((string)($p->fetchColumn() ?: ''));
    if ($pic !== '' && preg_match('/^u\d+_[a-f0-9]{16}\.(jpg|png|webp)$/', $pic)) @unlink(__DIR__ . '/../uploads/avatars/' . $pic);
    $userPdo->prepare("UPDATE user_profiles SET phone = NULL, course = NULL, year_level = NULL, profile_pic = NULL WHERE user_id = ?")
            ->execute([$userId]);
} catch (Throwable $e) { error_log('[SPOT-IT] delete_account profile cleanup: ' . $e->getMessage()); }

try {
    $monitorPdo->prepare("INSERT INTO monitoring_logs (event_type, event_message, triggered_by, logged_at) VALUES ('account_closed', ?, ?, NOW())")
               ->execute(['Account closed by its owner, user_id:' . $userId, $userId]);
} catch (Throwable $e) { /* non-critical */ }

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $c = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $c['path'], $c['domain'], $c['secure'], $c['httponly']);
}
session_destroy();
ms_json(['success' => true, 'redirect' => 'login.php?closed=1']);
