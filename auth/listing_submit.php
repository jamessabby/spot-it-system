<?php
/**
 * S.P.O.T.-IT — Create or resubmit a Lost & Found listing (migration 19)
 * auth/listing_submit.php   POST multipart, JSON reply.
 *
 * A listing is a FOUND item report:
 *   - a student found something in a lab or lecture room and, instead of going
 *     to the Dispensing Room right away, posts it and says when they will bring
 *     it there (dropoff_at). Their post waits for admin approval.
 *   - an admin posts a housekeeper's find; usually the item is already at the
 *     Dispensing Room (at_dispensing = 1). Admin posts are published at once.
 *
 * Fields: title (what it is), details (free text), room (room code, e.g.
 * MLH305 — the floor is derived from it), seen_at, dropoff_at (students) or
 * at_dispensing (admins), photos[] (1–2 images).
 *
 * post_id given = the author fixes their own pending or rejected listing and
 * sends it back for review (new photos optional; without them the old ones stay).
 *
 * MICROSERVICES: writes spotit_community_db.forum_posts; notifies admins
 * through the auth DB (ms_notify).
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/listing_media.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$userId   = (int)$_SESSION['user_id'];
$userName = $_SESSION['user_name'] ?? 'User';
$role     = $_SESSION['user_role'] ?? 'student';
$isAdmin  = in_array($role, ['admin', 'staff'], true);
$editId   = (int)($_POST['post_id'] ?? 0);

$title   = trim(preg_replace('/\s+/', ' ', (string)($_POST['title'] ?? '')));
$details = trim((string)($_POST['details'] ?? ''));
$room    = strtoupper(preg_replace('/\s+/', '', (string)($_POST['room'] ?? '')));

if ($title === '' || mb_strlen($title) > 120)   ms_json(['success' => false, 'message' => 'Say what the item is (up to 120 characters).']);
if (mb_strlen($details) < 10)                    ms_json(['success' => false, 'message' => 'Describe the item in a few words (at least 10 characters).']);
if (mb_strlen($details) > 2000)                  ms_json(['success' => false, 'message' => 'Details are too long (max 2000 characters).']);

$parsed = ms_parse_room_code($room);
if (!$parsed) {
    ms_json(['success' => false, 'message' => 'Enter the room code like MLH305 or MLB102 (building, H or B, floor, room number).']);
}
$floor = $parsed['floor_label'];

$tz  = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $tz);
$parseTime = function (string $v) use ($tz): ?DateTimeImmutable {
    $v = trim($v);
    if ($v === '') return null;
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v, $tz) ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, $tz);
    return $d ?: null;
};
$seenAt = $parseTime((string)($_POST['seen_at'] ?? ''));
if (!$seenAt)                                        ms_json(['success' => false, 'message' => 'Say when you saw the item.']);
if ($seenAt > $now->modify('+5 minutes'))            ms_json(['success' => false, 'message' => 'The time you saw the item cannot be in the future.']);
if ($seenAt < $now->modify('-30 days'))              ms_json(['success' => false, 'message' => 'The time you saw the item is more than 30 days ago.']);

$atDispensing = $isAdmin && !empty($_POST['at_dispensing']) ? 1 : 0;
$dropoffAt = null;
if (!$atDispensing) {
    $dropoffAt = $parseTime((string)($_POST['dropoff_at'] ?? ''));
    if (!$dropoffAt)                                 ms_json(['success' => false, 'message' => 'Say when you will bring the item to the Dispensing Room.']);
    if ($dropoffAt < $seenAt)                        ms_json(['success' => false, 'message' => 'The drop-off time must be after the time you saw the item.']);
    if ($dropoffAt < $now->modify('-10 minutes'))    ms_json(['success' => false, 'message' => 'The drop-off time is already past. Choose a time from now on.']);
    if ($dropoffAt > $now->modify('+7 days'))        ms_json(['success' => false, 'message' => 'Bring the item within 7 days. Choose an earlier drop-off time.']);
}

// ── Editing one's own listing: only while it is pending or rejected ─────────
$old = null;
if ($editId) {
    $st = $communityPdo->prepare("SELECT user_id, moderation_status, image1, image2, is_removed FROM forum_posts
                                   WHERE post_id = ? AND category IN ('found_item','lost_and_found') LIMIT 1");
    $st->execute([$editId]);
    $old = $st->fetch();
    if (!$old || $old['is_removed'])                     ms_json(['success' => false, 'message' => 'Listing not found.'], 404);
    if ((int)$old['user_id'] !== $userId)                ms_json(['success' => false, 'message' => 'You can only edit your own listing.'], 403);
    if (!in_array($old['moderation_status'], ['pending', 'rejected'], true)) {
        ms_json(['success' => false, 'message' => 'This listing is already ' . $old['moderation_status'] . ' and can no longer be edited.']);
    }
}

$hasNewPhotos = !empty($_FILES['photos']) && array_filter((array)($_FILES['photos']['error'] ?? []), fn($e) => $e !== UPLOAD_ERR_NO_FILE);
[$photos, $err] = ($editId && !$hasNewPhotos) ? [[$old['image1'], $old['image2']], null]
                                               : listing_store_photos($_FILES['photos'] ?? [], 1, LISTING_MAX_PHOTOS);
if ($err) ms_json(['success' => false, 'message' => $err]);
[$img1, $img2] = [$photos[0] ?? null, $photos[1] ?? null];

$status = $isAdmin ? 'approved' : 'pending';
$fmt = fn(?DateTimeImmutable $d) => $d ? $d->format('Y-m-d H:i:s') : null;

try {
    if ($editId) {
        $communityPdo->prepare(
            "UPDATE forum_posts SET title = ?, content = ?, item_location = ?, item_floor = ?, seen_at = ?,
                    dropoff_at = ?, at_dispensing = ?, image1 = ?, image2 = ?,
                    moderation_status = ?, moderated_by = NULL, moderated_at = NULL
              WHERE post_id = ? AND user_id = ?"
        )->execute([$title, $details, $room, $floor, $fmt($seenAt), $fmt($dropoffAt), $atDispensing,
                    $img1, $img2, $status, $editId, $userId]);
        if ($hasNewPhotos) listing_delete_photos(array_diff([$old['image1'], $old['image2']], [$img1, $img2]));
        $postId = $editId;
    } else {
        $communityPdo->prepare(
            "INSERT INTO forum_posts
               (user_id, author_name, author_role, title, content, category, moderation_status,
                item_location, item_floor, seen_at, dropoff_at, at_dispensing, image1, image2,
                moderated_by, moderated_at, created_at)
             VALUES (?, ?, ?, ?, ?, 'found_item', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        )->execute([$userId, $userName, $role, $title, $details, $status,
                    $room, $floor, $fmt($seenAt), $fmt($dropoffAt), $atDispensing, $img1, $img2,
                    $isAdmin ? $userId : null, $isAdmin ? $now->format('Y-m-d H:i:s') : null]);
        $postId = (int)$communityPdo->lastInsertId();
    }
} catch (Throwable $e) {
    if (!$editId || $hasNewPhotos) listing_delete_photos([$img1, $img2]);
    ms_json(['success' => false, 'message' => 'Could not save the listing. Please try again.'], 500);
}

ms_log_action($monitorPdo, preg_match('/^[A-Z0-9_]{1,20}$/', $room) ? $room : null, 'listing_submitted',
    ($editId ? 'Found-item post resubmitted' : 'Found-item post submitted') . " by {$userName}: \"{$title}\" (" . ($status === 'pending' ? 'waiting for review' : 'published') . ').');

// Tell the admins there is something to review (students only).
if ($status === 'pending') {
    try {
        $admins = $authPdo->query("SELECT id FROM users WHERE role IN ('admin','staff') AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        ms_notify($authPdo, $admins, 'listing_review',
            $editId ? 'Lost & Found post resubmitted' : 'New Lost & Found post to review',
            "{$userName}: \"{$title}\" — found in {$room}.", 0, $room, 0, 'lost-thread.php?tab=review');
    } catch (Throwable $e) { /* non-critical */ }
}

ms_json([
    'success'    => true,
    'post_id'    => $postId,
    'moderation' => $status,
    'message'    => $status === 'pending'
        ? ($editId ? 'Sent back for review.' : 'Sent for review. Staff check it before it appears in Lost & Found.')
        : 'Posted to Lost & Found.',
]);
