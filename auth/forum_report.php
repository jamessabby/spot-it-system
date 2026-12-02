<?php
/**
 * S.P.O.T.-IT — Report a Social Feed post (migration 19)
 * auth/forum_report.php   POST { post_id, reason, details?, csrf_token } → JSON
 *
 * Any signed-in user may report someone else's post once. Reports do not hide
 * the post by themselves — an admin reviews them on the Social Feed's
 * "Reported" tab and either takes the post down or dismisses the reports
 * (auth/moderate_post.php: remove / dismiss_reports). Admins are notified of
 * the first report on a post, not of every report after it.
 *
 * MICROSERVICES: spotit_community_db.forum_reports; notification → auth DB.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ms_json(['success' => false, 'message' => 'Method not allowed.'], 405);
ms_require_auth('../pages/login.php');
spotit_require_csrf();

const REPORT_REASONS = [
    'spam'          => 'Spam or advertising',
    'harassment'    => 'Harassment or bullying',
    'false_info'    => 'False or misleading information',
    'inappropriate' => 'Inappropriate content',
    'personal_info' => 'Shares someone\'s personal information',
    'other'         => 'Something else',
];

$userId  = (int)$_SESSION['user_id'];
$postId  = (int)($_POST['post_id'] ?? 0);
$reason  = (string)($_POST['reason'] ?? '');
$details = mb_substr(trim((string)($_POST['details'] ?? '')), 0, 500);

if (!$postId || !isset(REPORT_REASONS[$reason])) ms_json(['success' => false, 'message' => 'Choose a reason for the report.']);
if ($reason === 'other' && mb_strlen($details) < 5) ms_json(['success' => false, 'message' => 'Tell the admins what is wrong with this post.']);

$st = $communityPdo->prepare("SELECT user_id, content, is_removed, moderation_status FROM forum_posts WHERE post_id = ? LIMIT 1");
$st->execute([$postId]);
$post = $st->fetch();
if (!$post || $post['is_removed'] || $post['moderation_status'] !== 'approved') ms_json(['success' => false, 'message' => 'Post not found.'], 404);
if ((int)$post['user_id'] === $userId) ms_json(['success' => false, 'message' => 'You cannot report your own post.']);

try {
    $communityPdo->prepare(
        "INSERT INTO forum_reports (post_id, reporter_id, reporter_name, reason, details) VALUES (?, ?, ?, ?, ?)"
    )->execute([$postId, $userId, $_SESSION['user_name'] ?? 'User', $reason, $details ?: null]);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') ms_json(['success' => false, 'message' => 'You already reported this post. The admins will review it.']);
    ms_json(['success' => false, 'message' => 'Could not send the report. Please try again.'], 500);
}

// First open report on this post → tell the admins once.
$n = $communityPdo->prepare("SELECT COUNT(*) FROM forum_reports WHERE post_id = ? AND status = 'open'");
$n->execute([$postId]);
if ((int)$n->fetchColumn() === 1) {
    try {
        $admins = $authPdo->query("SELECT id FROM users WHERE role IN ('admin','staff') AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        ms_notify($authPdo, $admins, 'post_reported', 'A post was reported',
            REPORT_REASONS[$reason] . ': "' . mb_strimwidth(preg_replace('/\s+/', ' ', $post['content']), 0, 60, '…') . '"',
            0, '', 0, 'forum.php?tab=reported');
    } catch (Throwable $e) { /* non-critical */ }
}

ms_json(['success' => true, 'message' => 'Thanks — the admins will review this post.']);
