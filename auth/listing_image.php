<?php
/**
 * S.P.O.T.-IT — Serve a Lost & Found listing photo (migration 19)
 * auth/listing_image.php?f=<file name>
 *
 * uploads/listings/ denies direct requests, so this is the only way to see a
 * listing photo. Rules:
 *   - signed in, always;
 *   - approved (or archived) listing → any signed-in user;
 *   - pending / rejected listing     → its author and admins only;
 *   - removed listing                → admins only.
 * Only bare generated names are accepted, so no path can escape the folder.
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/listing_media.php';

if (empty($_SESSION['user_id'])) { http_response_code(403); exit; }

$f = (string)($_GET['f'] ?? '');
if (!preg_match('/^lst_\d{8}_[a-f0-9]{16}\.(jpg|png|webp)$/', $f)) { http_response_code(404); exit; }

$st = $communityPdo->prepare(
    "SELECT user_id, moderation_status, is_removed FROM forum_posts WHERE image1 = ? OR image2 = ? LIMIT 1"
);
$st->execute([$f, $f]);
$post = $st->fetch();
if (!$post) { http_response_code(404); exit; }

$isAdmin = in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true);
$isOwner = (int)$post['user_id'] === (int)$_SESSION['user_id'];
$public  = !$post['is_removed'] && in_array($post['moderation_status'], ['approved', 'archived'], true);
if (!$isAdmin && !($public || ($isOwner && !$post['is_removed']))) { http_response_code(403); exit; }

$path = LISTING_MEDIA_DIR . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }

$mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)];
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');   // file names never change content
readfile($path);
