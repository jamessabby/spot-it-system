<?php
/**
 * S.P.O.T.-IT — Moderate a post (Lost & Found listings and Social Feed posts)
 * auth/moderate_post.php   POST { post_id, action, note?, csrf_token } → JSON. Admin only.
 *
 * Nothing is deleted: every action changes a status column, so a mistake can be
 * undone and the history stays auditable (monitoring_logs 'post_moderated').
 *
 *   approve          pending | rejected | archived → approved   "Your post has been approved"
 *   reject           pending → rejected (note required)         "…rejected for not following the format" etc.
 *   archive          approved | rejected → archived             "Your post has been archived"
 *   receive          approved found-item listing → archived, and a claimable
 *                    spotit_lf_db.recovered_items row is created with the
 *                    listing's photo (the finder dropped it at the Dispensing Room)
 *   remove           any visible post → is_removed = 1 (note required)
 *                    "Your post has been deleted due to: …"; its open reports are upheld
 *   dismiss_reports  open reports on a post → dismissed (false reports); post untouched
 *
 * MICROSERVICES: community DB (posts, reports), lost & found DB (receive),
 * monitor DB (audit log), auth DB (notifications).
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
if (!in_array($_SESSION['user_role'] ?? '', ['staff', 'admin'], true)) {
    ms_json(['success' => false, 'message' => 'Admin role required.'], 403);
}
spotit_require_csrf();

$postId    = (int)($_POST['post_id'] ?? 0);
$action    = (string)($_POST['action'] ?? '');
$note      = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 300);
$actorId   = (int)$_SESSION['user_id'];
$actorName = $_SESSION['user_name'] ?? 'Admin';

$rules = [
    'approve' => [['pending', 'rejected', 'archived'], 'approved'],
    'reject'  => [['pending'],                         'rejected'],
    'archive' => [['approved', 'rejected'],            'archived'],
    'receive' => [['approved'],                        'archived'],
];
if (!$postId || !(isset($rules[$action]) || in_array($action, ['remove', 'dismiss_reports'], true))) {
    ms_json(['success' => false, 'message' => 'post_id and a valid action are required.']);
}
if (in_array($action, ['reject', 'remove'], true) && $note === '') {
    ms_json(['success' => false, 'message' => 'Give the author a reason.']);
}

$get = $communityPdo->prepare("SELECT * FROM forum_posts WHERE post_id = ? LIMIT 1");
$get->execute([$postId]);
$post = $get->fetch();
if (!$post || ($post['is_removed'] && $action !== 'dismiss_reports')) ms_json(['success' => false, 'message' => 'Post not found.'], 404);

$isListing = in_array($post['category'], ['found_item', 'lost_and_found'], true);
$label     = $isListing ? 'Lost & Found post' : 'post';
$short     = mb_strimwidth($isListing ? $post['title'] : preg_replace('/\s+/', ' ', $post['content']), 0, 60, '…');
$where     = $isListing ? 'lost-thread.php?tab=listings' : 'forum.php?post=' . $postId;
$audit = function (string $msg) use ($monitorPdo, $actorId) {
    try {
        $monitorPdo->prepare("INSERT INTO monitoring_logs (event_type, event_message, triggered_by, logged_at)
                              VALUES ('post_moderated', ?, ?, NOW())")->execute([$msg, $actorId]);
    } catch (Throwable $e) { /* non-critical */ }
};
$notify = function (string $type, string $title, string $body, string $url) use ($authPdo, $post, $actorId) {
    if ((int)$post['user_id'] === $actorId) return;   // no notification about your own action
    try { ms_notify($authPdo, [(int)$post['user_id']], $type, $title, $body, 0, '', 0, $url); }
    catch (Throwable $e) { /* non-critical */ }
};

// ── Reports ─────────────────────────────────────────────────────────────────
if ($action === 'dismiss_reports') {
    $st = $communityPdo->prepare("UPDATE forum_reports SET status = 'dismissed', reviewed_by = ?, reviewed_at = NOW()
                                   WHERE post_id = ? AND status = 'open'");
    $st->execute([$actorId, $postId]);
    $audit("Reports on post #{$postId} dismissed by {$actorName} ({$st->rowCount()})");
    ms_json(['success' => true, 'post_id' => $postId, 'dismissed' => $st->rowCount()]);
}

// ── Take a post down ────────────────────────────────────────────────────────
if ($action === 'remove') {
    $st = $communityPdo->prepare("UPDATE forum_posts SET is_removed = 1, moderated_by = ?, moderated_at = NOW(), moderation_note = ?
                                   WHERE post_id = ? AND is_removed = 0");
    $st->execute([$actorId, $note, $postId]);
    $communityPdo->prepare("UPDATE forum_reports SET status = 'upheld', reviewed_by = ?, reviewed_at = NOW()
                             WHERE post_id = ? AND status = 'open'")->execute([$actorId, $postId]);
    $audit("Post #{$postId} '{$short}' taken down by {$actorName}: {$note}");
    $notify('post_removed', "Your {$label} has been deleted",
            "\"{$short}\" was deleted due to: {$note}", 'my-posts.php');
    ms_json(['success' => true, 'post_id' => $postId, 'new_status' => 'removed']);
}

// ── Status transitions ──────────────────────────────────────────────────────
[$from, $to] = $rules[$action];
if (in_array($action, ['approve', 'reject', 'receive'], true) && !$isListing) {
    ms_json(['success' => false, 'message' => 'Only Lost & Found posts are reviewed this way.']);
}
if ($action === 'receive' && $post['received_recovery_id']) {
    ms_json(['success' => false, 'message' => 'This item was already received at the Dispensing Room.']);
}

$in  = implode(',', array_fill(0, count($from), '?'));
// Status check and write in one statement: two admins acting at once cannot
// both apply a transition from the same starting state.
$upd = $communityPdo->prepare(
    "UPDATE forum_posts
        SET moderation_status = ?, moderated_by = ?, moderated_at = NOW(),
            moderation_note = COALESCE(NULLIF(?, ''), moderation_note)
      WHERE post_id = ? AND is_removed = 0 AND moderation_status IN ($in)"
);
$upd->execute(array_merge([$to, $actorId, $note, $postId], $from));
if ($upd->rowCount() !== 1) {
    ms_json(['success' => false, 'message' => "This post is '{$post['moderation_status']}', so it cannot be {$action}d."]);
}

$recoveryId = null;
if ($action === 'receive') {
    // The finder brought the item: it becomes an ordinary Dispensing Room item,
    // claimable through the existing claim flow, with the listing photo as its picture.
    $snap = null;
    if ($post['image1']) {
        $src = __DIR__ . '/../uploads/listings/' . basename($post['image1']);
        $name = 'listing_' . $postId . '_' . bin2hex(random_bytes(4)) . '.' . pathinfo($src, PATHINFO_EXTENSION);
        if (is_file($src) && @copy($src, rtrim(SNAPSHOT_PATH, '/\\') . '/' . $name)) $snap = $name;
    }
    try {
        $lfPdo->beginTransaction();
        $lfPdo->prepare(
            "INSERT INTO recovered_items
               (room_id, item_description, item_type, item_tier, found_location, snapshot_path,
                recovered_at, recovered_by, source, status, notes)
             VALUES (?, ?, ?, 'tier2', ?, ?, NOW(), ?, 'manual_surrender', 'recovered', ?)"
        )->execute([
            $post['item_location'] ?: 'SURRENDER', $post['content'], mb_substr($post['title'], 0, 100),
            trim(($post['item_location'] ?? '') . ' · ' . ($post['item_floor'] ?? ''), ' ·'), $snap, $actorId,
            "From Lost & Found post #{$postId} by {$post['author_name']}",
        ]);
        $recoveryId = (int)$lfPdo->lastInsertId();
        $lfPdo->prepare(
            "INSERT INTO surrender_logs (recovery_id, surrendered_by, item_description, room_id,
                                         staff_accepted_by, surrendered_at, source)
             VALUES (?, ?, ?, ?, ?, NOW(), ?)"
        )->execute([$recoveryId, $post['author_name'], $post['content'], $post['item_location'] ?: 'SURRENDER',
                    $actorId, ($post['author_role'] === 'student' ? 'student' : 'staff')]);
        $lfPdo->commit();
        $communityPdo->prepare("UPDATE forum_posts SET received_recovery_id = ? WHERE post_id = ?")->execute([$recoveryId, $postId]);
    } catch (Throwable $e) {
        if ($lfPdo->inTransaction()) $lfPdo->rollBack();
        // Put the listing back so staff can retry; nothing half-done is left behind.
        $communityPdo->prepare("UPDATE forum_posts SET moderation_status = 'approved' WHERE post_id = ?")->execute([$postId]);
        ms_json(['success' => false, 'message' => 'Could not record the item at the Dispensing Room. Please try again.'], 500);
    }
}

$audit("Post #{$postId} '{$short}' → {$to} ({$action}) by {$actorName}" . ($note ? " ({$note})" : ''));

match ($action) {
    'approve' => $notify('post_approved', 'Your post has been approved',
                         "\"{$short}\" is now visible in Lost & Found.", 'lost-thread.php?tab=listings'),
    'reject'  => $notify('post_rejected', 'Your post has been rejected',
                         "\"{$short}\" was rejected: {$note}. You can fix it and send it again from My Posts.", 'my-posts.php'),
    'archive' => $notify('post_archived', 'Your post has been archived',
                         "\"{$short}\" was archived" . ($note ? ": {$note}" : '.'), 'my-posts.php'),
    'receive' => $notify('post_archived', 'Item received — your post has been archived',
                         "Thank you! \"{$short}\" is now at the Dispensing Room, where its owner can claim it.", 'lost-thread.php?tab=items'),
};

ms_json(['success' => true, 'post_id' => $postId, 'new_status' => $to, 'recovery_id' => $recoveryId]);
