<?php
/**
 * S.P.O.T.-IT — Social Feed: remove a comment
 * auth/forum_remove_comment.php
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/../services/community/db.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$pdo       = getCommunityDB();
$userId    = (int)$_SESSION['user_id'];
$isMod     = in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true);
$commentId = (int)($_POST['comment_id'] ?? 0);

$st = $pdo->prepare("SELECT comment_id, post_id, user_id, is_removed FROM forum_comments WHERE comment_id = ? LIMIT 1");
$st->execute([$commentId]);
$c = $st->fetch();
if (!$c) ms_json(['success' => false, 'message' => 'Comment not found.'], 404);
if ((int)$c['user_id'] !== $userId && !$isMod) {
    ms_json(['success' => false, 'message' => 'You can only remove your own comments.'], 403);
}
if ($c['is_removed']) ms_json(['success' => true, 'message' => 'Comment already removed.']);

$upd = $pdo->prepare("UPDATE forum_comments SET is_removed = 1 WHERE comment_id = ? AND is_removed = 0");
$upd->execute([$commentId]);
// Keep the post's comment counter honest: the live feed shows it.
if ($upd->rowCount() === 1) {
    $pdo->prepare("UPDATE forum_posts SET comment_count = GREATEST(0, comment_count - 1) WHERE post_id = ?")->execute([(int)$c['post_id']]);
}
ms_json(['success' => true, 'message' => 'Comment removed.']);
