<?php
/**
 * S.P.O.T.-IT — Profile photo
 * auth/upload_avatar.php
 *
 * POST multipart { avatar: file, csrf_token }      -> set the signed-in user's photo
 * POST            { action: 'remove', csrf_token } -> remove it
 * Returns JSON { success, url }.
 *
 * The browser already shrinks the picture to a 256 px JPEG before sending it
 * (this PHP build has no GD, so the server cannot resize). The server still
 * trusts nothing: size cap, real MIME type from the file bytes (finfo), and
 * getimagesize() must agree it is an image of sane dimensions. The file gets a
 * random server-chosen name, so the uploader controls neither name nor
 * extension; uploads/.htaccess refuses to execute anything in this tree.
 * Stored in user_profiles.profile_pic (column already in the schema).
 * MICROSERVICES: user db only.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId = (int)$_SESSION['user_id'];
$dir    = __DIR__ . '/../uploads/avatars/';
if (!is_dir($dir)) @mkdir($dir, 0755, true);

$cur = $userPdo->prepare("SELECT profile_pic FROM user_profiles WHERE user_id = ? LIMIT 1");
$cur->execute([$userId]);
$old = (string)($cur->fetchColumn() ?: '');
$unlinkOld = function () use ($old, $dir) {
    $name = basename($old);
    if ($name !== '' && preg_match('/^u\d+_[a-f0-9]{16}\.(jpg|png|webp)$/', $name) && is_file($dir . $name)) @unlink($dir . $name);
};

if (($_POST['action'] ?? '') === 'remove') {
    $userPdo->prepare("UPDATE user_profiles SET profile_pic = NULL WHERE user_id = ?")->execute([$userId]);
    $unlinkOld();
    $_SESSION['user_avatar'] = null;
    ms_json(['success' => true, 'url' => null, 'message' => 'Photo removed.']);
}

$f = $_FILES['avatar'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    ms_json(['success' => false, 'message' => 'No photo received. Please choose an image again.']);
}
if ($f['size'] > 1024 * 1024) ms_json(['success' => false, 'message' => 'That photo is too large (max 1 MB after resizing).']);

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
$ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
$info = @getimagesize($f['tmp_name']);
if (!$ext || !$info || $info[0] < 32 || $info[1] < 32 || $info[0] > 2048 || $info[1] > 2048) {
    ms_json(['success' => false, 'message' => 'Use a JPEG, PNG or WebP image.']);
}

$name = 'u' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
if (!move_uploaded_file($f['tmp_name'], $dir . $name)) ms_json(['success' => false, 'message' => 'Could not save the photo.'], 500);

$path = 'uploads/avatars/' . $name;
$userPdo->prepare(
    "INSERT INTO user_profiles (user_id, name, email, role, profile_pic) VALUES (?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE profile_pic = VALUES(profile_pic)"
)->execute([$userId, $_SESSION['user_name'] ?? null, $_SESSION['user_email'] ?? null, $_SESSION['user_role'] ?? 'student', $path]);
$unlinkOld();
$_SESSION['user_avatar'] = $path;

ms_json(['success' => true, 'url' => '../' . $path, 'message' => 'Photo updated.']);
