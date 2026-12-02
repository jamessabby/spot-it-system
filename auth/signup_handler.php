<?php
/**
 * S.P.O.T.-IT — Signup Handler
 * auth/signup_handler.php
 *
 * POST endpoint. Returns JSON.
 * MICROSERVICES: Writes to spotit_auth_db and spotit_user_db only.
 */
require_once __DIR__ . '/service_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}

// ── 0. CSRF + CAPTCHA ────────────────────────────────────────────────────────
// Both are verified on the server (config/security.php), not only shown on the form.
if (!spotit_csrf_verify($_POST['csrf_token'] ?? null)) {
    ms_json([
        'success' => false,
        'csrf_invalid' => true,
        'message' => 'Your session expired. Please reload the page and try again.',
    ], 403);   // 403, not 419: 419 is a Laravel convention, not an IANA code,
               // and Apache rewrites unknown codes to a bare 500 on the wire —
               // which would log a rejected CSRF token as a server fault.
}

// ── 0b. Cloudflare Turnstile Verification ─────────────────────────────────────
$turnstileResponse = $_POST['cf-turnstile-response'] ?? '';
$clientIp          = $_SERVER['REMOTE_ADDR'] ?? '';

if (empty($turnstileResponse)) {
    ms_json([
        'success'        => false,
        'captcha_failed' => true,
        'message'        => 'Please complete the Cloudflare security verification.',
    ]);
}

$turnstileSecret = defined('CF_TURNSTILE_SECRET_KEY') ? CF_TURNSTILE_SECRET_KEY : '';

$ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'secret'   => $turnstileSecret,
    'response' => $turnstileResponse,
    'remoteip' => $clientIp,
]));
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$cfRawResult = curl_exec($ch);
$cfHttpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$cfResult = json_decode($cfRawResult, true);
if ($cfRawResult === false || $cfHttpCode !== 200 || !is_array($cfResult) || empty($cfResult['success'])) {
    ms_json([
        'success'        => false,
        'captcha_failed' => true,
        'message'        => 'Security verification failed. Please try again.',
    ]);
}

// ── 1. Collect & sanitize inputs ─────────────────────────────────────────────
$full_name = trim($_POST['full_name'] ?? '');
$email     = strtolower(trim($_POST['email']     ?? ''));
$id_number = spotit_normalize_student_id((string)($_POST['id_number'] ?? ''));
$password  = $_POST['password']  ?? '';
$confirm   = $_POST['confirm_password'] ?? '';

// Self-registration is ALWAYS 'student'. login_handler.php turns a 'staff' role
// into an admin session (CLAUDE.md §2), so accepting a submitted role would let
// anyone sign themselves up into the admin dashboard. The submitted value is ignored
// rather than validated, so re-adding a picker to the form cannot silently
// re-open this. Staff and admin are provisioned by an existing admin, which is
// what CLAUDE.md §2 said all along.
$role = 'student';

// ── 2. Validation ─────────────────────────────────────────────────────────────
if (!$full_name || !$email || !$id_number || !$password || !$confirm) {
    ms_json(['success' => false, 'message' => 'All fields are required.']);
}

if (!ms_is_dlsud_email($email)) {
    ms_json(['success' => false, 'message' => 'Only @dlsud.edu.ph email addresses are accepted.']);
}

// Same five rules as the checklist on the page and as reset_password.php.
// Previously only length was checked here.
if ($problem = spotit_password_problem($password)) {
    ms_json(['success' => false, 'message' => $problem]);
}

if ($password !== $confirm) {
    ms_json(['success' => false, 'message' => 'Passwords do not match.']);
}

// 9-digit student number (config/security.php)
if ($problem = spotit_student_id_problem($id_number)) {
    ms_json(['success' => false, 'field' => 'id_number', 'message' => $problem]);
}

// ── 2b. Microsoft-verified signup ────────────────────────────────────────────
// microsoft_callback.php does not create accounts; it stores the verified
// identity in the SESSION and sends the user here. We trust it only when the
// submitted email equals that session value (the email field is read-only on
// the page, but the server is what enforces it). Nothing about Microsoft is
// read from POST, so a forged form field cannot claim a Microsoft identity.
$msPrefill = $_SESSION['ms_prefill'] ?? null;
$viaMicrosoft = is_array($msPrefill)
    && ($msPrefill['expires'] ?? 0) >= time()
    && !empty($msPrefill['microsoft_id'])
    && hash_equals((string)$msPrefill['email'], $email);

// ── 3. Check if email already exists ─────────────────────────────────────────
$stmt = $authPdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
$stmt->execute([$email]);
if ($stmt->fetch()) {
    ms_json(['success' => false, 'message' => 'An account with this email already exists. Please sign in instead.']);
}

// ── 4. Check if ID number already registered ─────────────────────────────────
$stmt = $authPdo->prepare("SELECT id FROM users WHERE id_number = ? LIMIT 1");
$stmt->execute([$id_number]);
if ($stmt->fetch()) {
    ms_json(['success' => false, 'message' => 'This university ID is already linked to an existing account.']);
}

// ── 5. Hash password ──────────────────────────────────────────────────────────
$password_hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

// ── 6. Insert into auth DB ────────────────────────────────────────────────────
try {
    $authPdo->beginTransaction();

    // email_verified = 0. is_active stays 1: 'inactive' is the admin's
    // disable switch and carries its own message ("contact an administrator"),
    // which is the wrong thing to tell someone who just needs to click a link.
    // The two states are separate on purpose and login_handler checks both.
    // A Microsoft-verified signup has already proven ownership of the
    // mailbox, so it is stored verified and linked; a manual one is not.
    $authPdo->prepare(
        "INSERT INTO users (full_name, email, id_number, password_hash, role, auth_provider, microsoft_id,
                            is_active, email_verified, email_verified_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, NOW())"
    )->execute([
        $full_name, $email, $id_number, $password_hash, $role,
        $viaMicrosoft ? 'microsoft' : 'manual',
        $viaMicrosoft ? $msPrefill['microsoft_id'] : null,
        $viaMicrosoft ? 1 : 0,
        $viaMicrosoft ? date('Y-m-d H:i:s') : null,
    ]);

    $new_user_id = (int)$authPdo->lastInsertId();

    $authPdo->commit();
} catch (PDOException $e) {
    $authPdo->rollBack();
    ms_json(['success' => false, 'message' => 'Registration failed. Please try again.', 'detail' => $e->getMessage()], 500);
}

// ── 7. Create user profile in user DB (non-blocking) ─────────────────────────
try {
    $userPdo->prepare(
        "INSERT INTO user_profiles (user_id, name, email, role, created_at)
         VALUES (?, ?, ?, ?, NOW())"
    )->execute([$new_user_id, $full_name, $email, $role]);
} catch (Throwable $e) {
    // Non-critical — profile can be created later
    error_log('[S.P.O.T.-IT] User profile creation failed for user_id=' . $new_user_id . ': ' . $e->getMessage());
}

// ── 8. Log registration in monitoring logs (non-blocking) ─────────────────────
try {
    $monitorPdo->prepare(
        "INSERT INTO monitoring_logs (event_type, event_message, triggered_by, logged_at)
         VALUES ('user_registered', ?, ?, NOW())"
    )->execute(["New {$role} registered: {$email}", $new_user_id ?: null]);
} catch (Throwable $e) { /* non-critical */ }

// ── 9a. Microsoft path: no confirmation email needed, sign in now ────────────
if ($viaMicrosoft) {
    unset($_SESSION['ms_prefill']);
    ms_set_session(['id' => $new_user_id, 'role' => $role, 'full_name' => $full_name, 'email' => $email]);
    ms_json([
        'success'  => true,
        'message'  => 'Account created and linked to your Microsoft sign-in.',
        'redirect' => 'dashboard-student.php',
    ]);
}

// ── 9. Send the verification link ─────────────────────────────────────────────
// The account exists either way. If mail fails we say so plainly and point at
// the resend button rather than pretending the email is on its way — the old
// forgot-password page's habit of claiming success is exactly what made it
// useless (BUGS.md §1).
require_once __DIR__ . '/account_mail.php';
$mail = spotit_send_verification_email($authPdo, $new_user_id, $email, $full_name);

if (!$mail['ok']) {
    ms_json([
        'success'      => true,
        'mail_failed'  => true,
        'needs_verify' => true,
        'message'      => 'Account created, but we could not send the confirmation email. '
                        . 'Use "Resend confirmation" on the sign-in page.',
        'redirect'     => 'login.php?registered=1&mail_failed=1',
    ]);
}

ms_json([
    'success'      => true,
    'needs_verify' => true,
    'message'      => 'Account created. Check your DLSU-D email for the confirmation link.',
    'redirect'     => 'login.php?registered=1',
]);
