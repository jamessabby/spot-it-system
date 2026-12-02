<?php
/**
 * S.P.O.T.-IT — Microsoft OAuth Callback (Step 2: Token Exchange)
 * auth/microsoft_callback.php
 *
 * MICROSERVICES: Reads/writes spotit_auth_db only.
 * Validates @dlsud.edu.ph domain before creating or signing in user.
 */
require_once __DIR__ . '/service_bootstrap.php';

$redirect_fail = '../pages/login.php?error=';

/**
 * Why a Microsoft sign-in failed, one line in logs/oauth.log.
 * Never the code, token, secret or full profile: the step, the HTTP status,
 * the curl error, and at most the email domain.
 */
function ms_oauth_log(string $step, string $detail = ''): void
{
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents($dir . '/oauth.log',
        date('Y-m-d H:i:s') . "  {$step}" . ($detail !== '' ? "  {$detail}" : '') . "\n", FILE_APPEND | LOCK_EX);
}

/** Claims of the id_token Microsoft returned with the access token (no network call). */
function ms_id_token_claims(?string $jwt): array
{
    $parts = explode('.', (string)$jwt);
    if (count($parts) !== 3) return [];
    $json = base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4));
    $claims = json_decode((string)$json, true);
    return is_array($claims) ? $claims : [];
}

// ── 1. State / CSRF check ────────────────────────────────────────────────────
$state = $_GET['state'] ?? '';
if (!$state || $state !== ($_SESSION['ms_oauth_state'] ?? '')) {
    unset($_SESSION['ms_oauth_state']);
    ms_oauth_log('state_mismatch', 'session expired, or the sign-in was started in another tab');
    header("Location: {$redirect_fail}oauth_expired"); exit();
}
unset($_SESSION['ms_oauth_state']);

// ── 2. Check for authorization errors ────────────────────────────────────────
if (isset($_GET['error'])) {
    ms_oauth_log('microsoft_error', preg_replace('/[^a-z_]/', '', (string)$_GET['error']));
    header("Location: {$redirect_fail}oauth_failed"); exit();
}

$code = $_GET['code'] ?? '';
if (!$code) {
    header("Location: {$redirect_fail}oauth_failed"); exit();
}

// ── 3. Exchange code for token ───────────────────────────────────────────────
$tokenUrl = "https://login.microsoftonline.com/" . MS_TENANT_ID . "/oauth2/v2.0/token";

$tokenParams = [
    'client_id'     => MS_CLIENT_ID,
    'client_secret' => MS_CLIENT_SECRET,
    'code'          => $code,
    'redirect_uri'  => MS_REDIRECT_URI,
    'grant_type'    => 'authorization_code',
    'scope'         => MS_SCOPES,
];

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query($tokenParams),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_TIMEOUT        => 20,
]);
$tokenResponse = curl_exec($ch);
$httpCode      = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr       = curl_error($ch);
curl_close($ch);

if ($httpCode !== 200 || !$tokenResponse) {
    $msErr = json_decode((string)$tokenResponse, true)['error'] ?? '';
    ms_oauth_log('token_exchange_failed', "http={$httpCode} " . ($curlErr ?: $msErr));
    header("Location: {$redirect_fail}" . ($httpCode === 0 ? 'oauth_network' : 'oauth_failed')); exit();
}

$tokenData = json_decode($tokenResponse, true);
if (empty($tokenData['access_token'])) {
    ms_oauth_log('token_missing');
    header("Location: {$redirect_fail}oauth_failed"); exit();
}

$accessToken = $tokenData['access_token'];

// ── 4. Who signed in ─────────────────────────────────────────────────────────
// First from the id_token that came back WITH the access token:
// the openid/email/profile scopes put the email, name and user id in it, so no
// second request is needed. It was received straight from Microsoft's token
// endpoint over HTTPS in exchange for this app's secret (OpenID Connect allows
// trusting it on that basis); we still check it was issued to THIS app.
// Microsoft Graph is now only a fallback. Before, Graph was the only source,
// with a 10 s limit: on a slow connection it timed out, the email came back
// empty and the user was told "Only @dlsud.edu.ph accounts are allowed".
$claims = ms_id_token_claims($tokenData['id_token'] ?? null);
if (($claims['aud'] ?? '') !== MS_CLIENT_ID) $claims = [];
// 'email' is the same mailbox address Graph calls "mail" (what accounts were
// created with). 'preferred_username' is the login name (UPN), which can differ
// from it, so it is only a last resort further down.
$msEmail = strtolower(trim((string)($claims['email'] ?? '')));
$msName  = (string)($claims['name'] ?? '');
$msId    = (string)($claims['oid'] ?? '');   // same value Graph returns as "id"

if ($msEmail === '' || $msId === '') {
    $profile = null;
    for ($try = 1; $try <= 2 && !$profile; $try++) {          // one retry
        $ch = curl_init('https://graph.microsoft.com/v1.0/me?$select=id,displayName,mail,userPrincipalName');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$accessToken}"],
            CURLOPT_TIMEOUT        => 15,
        ]);
        $profileResponse = curl_exec($ch);
        $gCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $gErr  = curl_error($ch);
        curl_close($ch);
        $p = $gCode === 200 ? json_decode((string)$profileResponse, true) : null;
        if (is_array($p) && !empty($p['id'])) $profile = $p;
        else ms_oauth_log('graph_failed', "try={$try} http={$gCode} {$gErr}");
    }
    if ($profile) {
        $msEmail = $msEmail ?: strtolower(trim($profile['mail'] ?? $profile['userPrincipalName'] ?? ''));
        $msName  = $msName  ?: (string)($profile['displayName'] ?? '');
        $msId    = $msId    ?: (string)$profile['id'];
    }
}
// Graph unreachable and no 'email' claim: the login name is still a verified
// identity from Microsoft; existing accounts are also matched by Microsoft id below.
if ($msEmail === '') $msEmail = strtolower(trim((string)($claims['preferred_username'] ?? '')));
if ($msName === '') $msName = 'DLSU-D User';

// Could not find out who signed in: a connection problem, not a wrong account.
if ($msEmail === '') {
    ms_oauth_log('no_email', 'neither the id_token nor Microsoft Graph gave an email');
    header("Location: {$redirect_fail}oauth_network"); exit();
}

// ── 5. Domain enforcement ────────────────────────────────────────────────────
if (!ms_is_dlsud_email($msEmail)) {
    ms_oauth_log('invalid_domain', 'domain=' . substr(strrchr($msEmail, '@') ?: '', 0, 80));
    // Shown once on the login page, so the user sees WHICH account they picked.
    $_SESSION['ms_rejected_email'] = $msEmail;
    header("Location: {$redirect_fail}invalid_domain"); exit();
}

// ── 6. Find existing user (new users go to signup) ────────────────────────────────────────
$stmt = $authPdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
$stmt->execute([$msEmail]);
$user = $stmt->fetch();
// Same person, address read in a different form (mail vs login name): the
// Microsoft account id saved at sign-up identifies them regardless.
if (!$user && $msId !== '') {
    $stmt = $authPdo->prepare("SELECT * FROM users WHERE microsoft_id = ? LIMIT 1");
    $stmt->execute([$msId]);
    $user = $stmt->fetch();
}

if (!$user) {
    // NO AUTO-REGISTRATION. A first-time DLSU-D Microsoft sign-in only PRE-FILLS
    // the signup form with the verified identity; signup_handler.php creates the
    // account once the user has supplied their university ID (the claiming flow
    // relies on it) and
    // the ID and a password that meets the rules.
    //
    // The prefill lives in the server session, never in the URL or a hidden
    // field the browser could edit: signup_handler.php trusts microsoft_id and
    // marks the email verified ONLY when the submitted email equals this
    // session value. Expires after 15 minutes.
    $parts = preg_split('/\s+/', trim($msName), 2);
    $_SESSION['ms_prefill'] = [
        'full_name'    => trim($msName),
        'first_name'   => $parts[0] ?? '',
        'last_name'    => $parts[1] ?? '',
        'email'        => $msEmail,
        'microsoft_id' => $msId,
        'expires'      => time() + 900,
    ];
    header('Location: ../pages/signup.php?via=microsoft'); exit();
}

// ── 7. Active check ──────────────────────────────────────────────────────────
if (!$user['is_active']) {
    $why = ($user['account_status'] ?? '') === 'banned' ? 'account_banned' : (($user['account_status'] ?? '') === 'archived' ? 'account_archived' : 'account_inactive');
    header("Location: {$redirect_fail}{$why}"); exit();
}

// ── 8. Set session and redirect ───────────────────────────────────────────────
// Staff is treated as admin for UI/routing purposes (no separate staff
// dashboard/nav) — the DB role value is left untouched, only the session
// and redirect are normalized. See CLAUDE.md §2 for why.
$sessionUser = $user;
if ($sessionUser['role'] === 'staff') {
    $sessionUser['role'] = 'admin';
}
ms_set_session($sessionUser);

// Update microsoft_id if changed
if (($user['microsoft_id'] ?? '') !== $msId && $msId) {
    $authPdo->prepare("UPDATE users SET microsoft_id = ? WHERE id = ?")
            ->execute([$msId, $user['id']]);
}

// Same last_login_at write as login_handler.php, so the column means the same
// thing regardless of which door the user came through.
try {
    $authPdo->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")
            ->execute([$user['id']]);
} catch (Throwable $e) { /* non-critical */ }

$redirect = match($sessionUser['role']) {
    'admin'  => '../pages/dashboard-admin.php',
    default  => '../pages/dashboard-student.php',
};

header("Location: {$redirect}"); exit();