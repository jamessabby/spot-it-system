<?php
/**
 * S.P.O.T.-IT — Update own profile
 * auth/update_profile.php
 *
 * POST { full_name, id_number, phone, course, year_level, csrf_token }. Returns JSON.
 * Signed-in user, own account only (user id comes from the session, never
 * from the form). Email and role are not editable here.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId = (int)$_SESSION['user_id'];
$name   = trim((string)($_POST['full_name'] ?? ''));
$idNum  = spotit_normalize_student_id((string)($_POST['id_number'] ?? ''));
$phone  = mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 50);
$course = mb_substr(trim((string)($_POST['course'] ?? '')), 0, 100);
$year   = mb_substr(trim((string)($_POST['year_level'] ?? '')), 0, 20);

if ($name === '' || mb_strlen($name) > 200) {
    ms_json(['success' => false, 'field' => 'full_name', 'message' => 'Enter your full name (up to 200 characters).']);
}
if ($idNum !== '' && ($problem = spotit_student_id_problem($idNum))) {
    ms_json(['success' => false, 'field' => 'id_number', 'message' => $problem]);
}
if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
    ms_json(['success' => false, 'field' => 'phone', 'message' => 'Contact number can only contain digits, spaces, + - ( ).']);
}
if ($idNum !== '') {
    $dup = $authPdo->prepare("SELECT id FROM users WHERE id_number = ? AND id <> ? LIMIT 1");
    $dup->execute([$idNum, $userId]);
    if ($dup->fetch()) {
        ms_json(['success' => false, 'field' => 'id_number', 'message' => 'That student number is already linked to another account.']);
    }
}

try {
    $authPdo->prepare("UPDATE users SET full_name = ?, id_number = ? WHERE id = ?")
            ->execute([$name, $idNum !== '' ? $idNum : null, $userId]);
} catch (Throwable $e) {
    ms_json(['success' => false, 'message' => 'Could not save your profile.'], 500);
}

try {
    // Upsert: older Microsoft-created accounts may have no profile row.
    $userPdo->prepare(
        "INSERT INTO user_profiles (user_id, name, email, phone, course, year_level, role)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone),
                                 course = VALUES(course), year_level = VALUES(year_level)"
    )->execute([$userId, $name, $_SESSION['user_email'] ?? null, $phone ?: null, $course ?: null, $year ?: null,
                $_SESSION['user_role'] ?? 'student']);
} catch (Throwable $e) {
    error_log('[SPOT-IT] update_profile: user_profiles upsert failed: ' . $e->getMessage());
}

$_SESSION['user_name'] = $name;   // sidebar and account menu read this
ms_json(['success' => true, 'message' => 'Profile saved.']);
