<?php
/**
 * S.P.O.T.-IT — Student-to-student handoff of a Lost & Found listing
 * auth/listing_handoff.php        (migration 12)
 *
 * POST { action, csrf_token, ... }. Returns JSON. Signed-in users only.
 *   request  { post_id, message }  someone else's approved listing:
 *                                  "This is mine" (found_item) / "I found this" (lost_and_found)
 *   accept   { id }   poster only, while requested
 *   decline  { id }   poster only, while requested
 *   cancel   { id }   either party, while requested/accepted
 *   confirm  { id }   either party, while accepted — "handed over" / "received".
 *                     When BOTH have confirmed: completed, and the listing is
 *                     archived (moderation_status) so it leaves the board.
 * The other party gets a notification at every step. Nothing is deleted.
 * MICROSERVICES: community db (handoffs, listing); auth db (notifications only,
 * through ms_notify()).
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/../services/community/db.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$pdo    = getCommunityDB();
$me     = (int)$_SESSION['user_id'];
$myName = (string)($_SESSION['user_name'] ?? 'A student');
$action = (string)($_POST['action'] ?? '');
$notify = function (int $uid, string $type, string $title, string $body) use ($authPdo) {
    try { ms_notify($authPdo, [$uid], $type, $title, $body, 0, '', 0, 'my-claims.php'); } catch (Throwable $e) {}
};

if ($action === 'request') {
    $postId  = (int)($_POST['post_id'] ?? 0);
    $message = trim((string)($_POST['message'] ?? ''));
    if (mb_strlen($message) < 10 || mb_strlen($message) > 1000) {
        ms_json(['success' => false, 'message' => 'Describe the item in 10 to 1000 characters so the poster can tell it is a match.']);
    }
    $st = $pdo->prepare("SELECT post_id, user_id, author_name, title, category FROM forum_posts
                          WHERE post_id = ? AND is_removed = 0 AND moderation_status = 'approved'
                            AND category IN ('found_item','lost_and_found') LIMIT 1");
    $st->execute([$postId]);
    $post = $st->fetch();
    if (!$post) ms_json(['success' => false, 'message' => 'That listing is no longer open.'], 404);
    if ((int)$post['user_id'] === $me) ms_json(['success' => false, 'message' => 'This is your own listing.']);
    if (in_array($postId, cm_user_open_handoff_posts($pdo, $me), true)) {
        ms_json(['success' => false, 'message' => 'You already have an open request on this listing. Follow it under My Claims.']);
    }
    $pdo->prepare("INSERT INTO listing_handoffs (post_id, poster_id, requester_id, requester_name, poster_name, message)
                   VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$postId, (int)$post['user_id'], $me, $myName, $post['author_name'], $message]);
    $what = $post['category'] === 'found_item' ? 'says the item is theirs' : 'says they found your item';
    $notify((int)$post['user_id'], 'handoff_request', 'New response to your listing',
            $myName . ' ' . $what . ': "' . $post['title'] . '". Accept or decline under My Claims.');
    ms_json(['success' => true, 'message' => 'Request sent. The poster will accept or decline it — follow it under My Claims.']);
}

$id = (int)($_POST['id'] ?? 0);
$st = $pdo->prepare("SELECT h.*, p.title FROM listing_handoffs h JOIN forum_posts p ON p.post_id = h.post_id WHERE h.id = ? LIMIT 1");
$st->execute([$id]);
$h = $st->fetch();
if (!$h) ms_json(['success' => false, 'message' => 'Request not found.'], 404);
$isPoster    = (int)$h['poster_id'] === $me;
$isRequester = (int)$h['requester_id'] === $me;
if (!$isPoster && !$isRequester) ms_json(['success' => false, 'message' => 'This request is not yours.'], 403);
$other = $isPoster ? (int)$h['requester_id'] : (int)$h['poster_id'];
$title = '"' . $h['title'] . '"';

// Conditional UPDATEs: a double click or two open tabs cannot apply a step twice.
switch ($action) {
    case 'accept':
    case 'decline':
        if (!$isPoster) ms_json(['success' => false, 'message' => 'Only the poster can do that.'], 403);
        $to = $action === 'accept' ? 'accepted' : 'declined';
        $u = $pdo->prepare("UPDATE listing_handoffs SET status = ? WHERE id = ? AND status = 'requested'");
        $u->execute([$to, $id]);
        if (!$u->rowCount()) ms_json(['success' => false, 'message' => 'This request was already answered.']);
        if ($to === 'accepted') {
            $notify($other, 'handoff_accepted', 'Request accepted',
                    $h['poster_name'] . ' accepted your request on ' . $title . '. Meet at the Dispensing Room, then both of you confirm in My Claims.');
            ms_json(['success' => true, 'message' => 'Accepted. Meet at the Dispensing Room, then both confirm.']);
        }
        $notify($other, 'handoff_declined', 'Request declined', $h['poster_name'] . ' declined your request on ' . $title . '.');
        ms_json(['success' => true, 'message' => 'Declined.']);

    case 'cancel':
        $u = $pdo->prepare("UPDATE listing_handoffs SET status = 'cancelled' WHERE id = ? AND status IN ('requested','accepted')");
        $u->execute([$id]);
        if (!$u->rowCount()) ms_json(['success' => false, 'message' => 'This request is already closed.']);
        $notify($other, 'handoff_cancelled', 'Handoff cancelled', $myName . ' cancelled the handoff for ' . $title . '.');
        ms_json(['success' => true, 'message' => 'Cancelled.']);

    case 'confirm':
        $col = $isPoster ? 'poster_confirmed_at' : 'requester_confirmed_at';   // fixed whitelist, not input
        $u = $pdo->prepare("UPDATE listing_handoffs SET {$col} = NOW() WHERE id = ? AND status = 'accepted' AND {$col} IS NULL");
        $u->execute([$id]);
        if (!$u->rowCount()) ms_json(['success' => false, 'message' => 'Nothing to confirm on this request.']);
        $done = $pdo->prepare("UPDATE listing_handoffs SET status = 'completed'
                                WHERE id = ? AND status = 'accepted'
                                  AND poster_confirmed_at IS NOT NULL AND requester_confirmed_at IS NOT NULL");
        $done->execute([$id]);
        if ($done->rowCount()) {
            $pdo->prepare("UPDATE forum_posts SET moderation_status = 'archived', moderation_note = ?, moderated_at = NOW()
                            WHERE post_id = ? AND moderation_status = 'approved'")
                ->execute(['Handed over (handoff #' . $id . ')', (int)$h['post_id']]);
            $notify($other, 'handoff_completed', 'Handoff complete',
                    'Both of you confirmed the handover of ' . $title . '. The listing is now closed.');
            ms_json(['success' => true, 'message' => 'Both sides confirmed. Handoff complete and the listing is closed.']);
        }
        $notify($other, 'handoff_confirmed', 'Confirm the handover',
                $myName . ' confirmed the handover of ' . $title . '. Confirm on your side in My Claims to finish.');
        ms_json(['success' => true, 'message' => 'Confirmed. Waiting for the other person to confirm too.']);
}
ms_json(['success' => false, 'message' => 'Unknown action.'], 400);
