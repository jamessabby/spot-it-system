<?php
/**
 * S.P.O.T.-IT — Change own password
 * auth/change_password.php
 *
 * POST { current_password, password, confirm_password, csrf_token }. Returns JSON.
 * Same rules as sign-up and reset (spotit_password_problem). The current
 * password is required whenever the account has one; an account that has
 * never had a password (legacy Microsoft-only signup) may set one directly,
 * because the user is already signed in through Microsoft.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId  = (int)$_SESSION['user_id'];
$current = (string)($_POST['current_password'] ?? '');
$new     = (string)($_POST['password'] ?? '');
$confirm = (string)($_POST['confirm_password'] ?? '');

$st = $authPdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1");
$st->execute([$userId]);
$hash = $st->fetchColumn();
if ($hash === false) ms_json(['success' => false, 'message' => 'Account not found.'], 404);

if ($hash) {
    if ($current === '' || !password_verify($current, $hash)) {
        ms_json(['success' => false, 'field' => 'current_password', 'message' => 'Your current password is not correct.']);
    }
}
if ($problem = spotit_password_problem($new)) {
    ms_json(['success' => false, 'field' => 'password', 'message' => $problem]);
}
if ($new !== $confirm) {
    ms_json(['success' => false, 'field' => 'confirm_password', 'message' => 'Passwords do not match.']);
}
if ($hash && password_verify($new, $hash)) {
    ms_json(['success' => false, 'field' => 'password', 'message' => 'Choose a password different from your current one.']);
}

$authPdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
        ->execute([password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), $userId]);
try {
    $monitorPdo->prepare("INSERT INTO monitoring_logs (event_type, event_message, triggered_by, logged_at) VALUES ('password_changed', ?, ?, NOW())")
               ->execute(['Password changed by user_id:' . $userId, $userId]);
} catch (Throwable $e) { /* non-critical */ }

ms_json(['success' => true, 'message' => 'Password updated.']);
