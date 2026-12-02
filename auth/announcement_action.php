<?php
/**
 * S.P.O.T.-IT — Announcement actions
 * auth/announcement_action.php
 *
 * POST { action, announcement_id, csrf_token, ...fields }. Returns JSON.
 *   read                         any signed-in user — records a read receipt
 *                                (migration 11) and counts a unique view
 *   pin | unpin                  admin
 *   update {title, content, category}   admin
 *   unpublish | republish        admin — "delete" hides instead of destroying
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}
ms_require_auth('../pages/login.php');
spotit_require_csrf();

$action  = (string)($_POST['action'] ?? '');
$annId   = (int)($_POST['announcement_id'] ?? 0);
$userId  = (int)$_SESSION['user_id'];
$isAdmin = in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true);
if (!$annId) ms_json(['success' => false, 'message' => 'announcement_id is required.']);

if ($action === 'read') {
    $ins = $communityPdo->prepare(
        "INSERT IGNORE INTO announcement_reads (announcement_id, user_id)
         SELECT announcement_id, ? FROM announcements WHERE announcement_id = ? AND is_published = 1"
    );
    $ins->execute([$userId, $annId]);
    // view_count = unique STUDENT readers (admins open announcements to manage them).
    if ($ins->rowCount() === 1 && !$isAdmin) {
        $communityPdo->prepare("UPDATE announcements SET view_count = view_count + 1 WHERE announcement_id = ?")
                     ->execute([$annId]);
    }
    // Opening the announcement also clears its bell item. The
    // notification stores no announcement id, so it is matched by the exact
    // title create_announcement.php wrote ("New Announcement: <title>").
    try {
        $t = $communityPdo->prepare("SELECT title FROM announcements WHERE announcement_id = ?");
        $t->execute([$annId]);
        if (($title = $t->fetchColumn()) !== false) {
            $authPdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW()
                                WHERE user_id = ? AND type = 'new_announcement' AND is_read = 0 AND title = ?")
                    ->execute([$userId, 'New Announcement: ' . $title]);
        }
    } catch (Throwable $e) { /* non-critical */ }
    ms_json(['success' => true]);
}

if (!$isAdmin) ms_json(['success' => false, 'message' => 'Admin role required.'], 403);

$cats = ['laboratory_advisory', 'lost_and_found', 'claiming_schedule', 'maintenance', 'system_update', 'general'];
switch ($action) {
    case 'pin':
    case 'unpin':
        $st = $communityPdo->prepare("UPDATE announcements SET is_pinned = ? WHERE announcement_id = ?");
        $st->execute([$action === 'pin' ? 1 : 0, $annId]);
        break;
    case 'unpublish':
    case 'republish':
        $st = $communityPdo->prepare("UPDATE announcements SET is_published = ? WHERE announcement_id = ?");
        $st->execute([$action === 'republish' ? 1 : 0, $annId]);
        break;
    case 'update':
        $title   = trim((string)($_POST['title'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        $cat     = in_array($_POST['category'] ?? '', $cats, true) ? $_POST['category'] : 'general';
        if ($title === '' || $content === '') ms_json(['success' => false, 'message' => 'Title and content are required.']);
        $st = $communityPdo->prepare("UPDATE announcements SET title = ?, content = ?, category = ? WHERE announcement_id = ?");
        $st->execute([mb_substr($title, 0, 300), $content, $cat, $annId]);
        break;
    default:
        ms_json(['success' => false, 'message' => 'Unknown action.']);
}
ms_json(['success' => true, 'action' => $action]);
