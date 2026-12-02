<?php
/**
 * S.P.O.T.-IT — Social Feed: create a post
 * auth/forum_submit_post.php   POST { content, category?, csrf_token } → JSON
 *
 * Found-item listings are NOT created here any more: they need a room, times and
 * photos and go through admin review — auth/listing_submit.php.
 * Admin-only: detection_thread (links a post to a CCTV event).
 * lost_item (migration 20): a student's lost item, with the last room they left it in
 * (room = a code containing MLB or MLH, e.g. MLB101) or room_unknown = 1. Stored in
 * item_location ('UNKNOWN' when they do not remember) so the room's Alerts page lists it.
 *
 * Returns the new post in the same shape the feed renders, so the page can show
 * it immediately without a reload.
 *
 * MICROSERVICES: spotit_community_db.forum_posts only.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId   = (int)$_SESSION['user_id'];
$userRole = $_SESSION['user_role'] ?? 'student';
$userName = $_SESSION['user_name'] ?? 'User';
$isAdmin  = in_array($userRole, ['admin', 'staff'], true);

$content  = trim(str_replace("\r\n", "\n", (string)($_POST['content'] ?? '')));
$category = (string)($_POST['category'] ?? 'general');

if (in_array($category, ['found_item', 'lost_and_found'], true)) {
    ms_json(['success' => false, 'message' => 'Found an item? Post it in Lost & Found with a photo, so staff can review it.']);
}
if (!in_array($category, ['general', 'question', 'detection_thread', 'lost_item'], true)) $category = 'general';

// Lost item: the last room, or "I don't remember". Only codes of the two CEAT
// buildings are accepted (MLB / MLH); spaces are ignored, letters uppercased.
$itemLocation = null;
if ($category === 'lost_item') {
    if (!empty($_POST['room_unknown'])) {
        $itemLocation = 'UNKNOWN';
    } else {
        $room = strtoupper(preg_replace('/\s+/', '', (string)($_POST['room'] ?? '')));
        if ($room === '') ms_json(['success' => false, 'message' => 'Enter the last room you left it in, or tick "I don\'t remember".']);
        if (!preg_match('/^ML[BH][0-9]{0,4}$/', $room)) ms_json(['success' => false, 'message' => 'Enter a CEAT room code with MLB or MLH, e.g. MLB101.']);
        $itemLocation = $room;
    }
}
if ($category === 'detection_thread' && !$isAdmin) $category = 'general';

$content = preg_replace("/\n{3,}/", "\n\n", $content);
if (mb_strlen($content) < 2)    ms_json(['success' => false, 'message' => 'Write something first.']);
if (mb_strlen($content) > 3000) ms_json(['success' => false, 'message' => 'Posts can be up to 3000 characters.']);

// Light flood guard: at most 5 posts a minute per person.
$recent = $communityPdo->prepare("SELECT COUNT(*) FROM forum_posts WHERE user_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE");
$recent->execute([$userId]);
if ((int)$recent->fetchColumn() >= 5) ms_json(['success' => false, 'message' => 'You are posting very fast. Wait a minute and try again.']);

$firstLine = trim(strtok($content, "\n"));
$title     = mb_strimwidth($firstLine !== '' ? $firstLine : $content, 0, 120, '…');

$detectionId = $isAdmin ? ((int)($_POST['detection_id'] ?? 0) ?: null) : null;
$detRoom     = $isAdmin ? (mb_substr(trim((string)($_POST['detection_room'] ?? '')), 0, 30) ?: null) : null;
$detItem     = $isAdmin ? (mb_substr(trim((string)($_POST['detection_item'] ?? '')), 0, 150) ?: null) : null;

try {
    $communityPdo->prepare(
        "INSERT INTO forum_posts
           (user_id, author_name, author_role, title, content, category,
            detection_id, detection_room, detection_item, is_auto_generated,
            moderation_status, item_location, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'approved', ?, NOW())"
    )->execute([$userId, $userName, $userRole, $title, $content, $category, $detectionId, $detRoom, $detItem, $itemLocation]);
    $postId = (int)$communityPdo->lastInsertId();
} catch (Throwable $e) {
    ms_json(['success' => false, 'message' => 'Could not publish the post. Please try again.'], 500);
}

ms_json([
    'success' => true,
    'post_id' => $postId,
    'message' => 'Posted.',
    'post'    => [
        'id' => $postId, 'user_id' => $userId, 'author' => $userName, 'role' => $userRole,
        'category' => $category, 'content' => $content, 'created_at' => date('Y-m-d H:i:s'),
        'upvotes' => 0, 'downvotes' => 0, 'comments' => 0, 'my_vote' => 0, 'i_reported' => 0,
        'locked' => 0, 'detection_id' => $detectionId, 'detection_room' => $detRoom, 'detection_item' => $detItem,
        'item_location' => $itemLocation,
    ],
]);
