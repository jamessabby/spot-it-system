<?php
/**
 * S.P.O.T.-IT — Social Feed live updates
 * auth/feed_live.php   GET → JSON
 *
 *   ids=12,11,9          posts on screen      → their votes, comment counts, taken-down flag
 *   open=12:340,9:0      threads opened       → comments newer than the given comment id
 *                        (and which of the thread's comments were removed meanwhile)
 *   newest=12            newest post on screen → how many newer posts others made
 *
 * The feed polls this every few seconds while the tab is visible, so reactions
 * and comments from other people appear without reloading. Polling (rather
 * than WebSockets) is deliberate: it works on plain XAMPP/Apache and shared
 * hosting (Hostinger), where no long-lived socket server can run, and one small
 * indexed query per poll is cheap at a lab's scale.
 *
 * MICROSERVICES: reads spotit_community_db only.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])) ms_json(['success' => false, 'message' => 'Sign in again.'], 401);
$viewer = (int)$_SESSION['user_id'];
session_write_close();   // polls must not queue behind other requests of this session

$ids = array_slice(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))), 0, 100);

$open = [];
foreach (array_slice(explode(',', (string)($_GET['open'] ?? '')), 0, 20) as $pair) {
    [$pid, $since] = array_pad(explode(':', $pair, 2), 2, 0);
    if ((int)$pid > 0) $open[(int)$pid] = max(0, (int)$since);
}

$out = ['success' => true, 'posts' => cm_feed_live($communityPdo, array_merge($ids, array_keys($open))),
        'comments' => (object)[], 'removed_comments' => (object)[], 'newer' => 0];

if ($open) {
    $comments = [];
    $removed  = [];
    $rm = $communityPdo->prepare("SELECT comment_id FROM forum_comments WHERE post_id = ? AND is_removed = 1");
    foreach ($open as $pid => $since) {
        $state = $out['posts'][$pid] ?? null;
        if (!$state || $state['removed']) continue;
        $new = array_values(array_filter(cm_feed_comments($communityPdo, $pid, $since), fn($c) => !$c['is_removed']));
        if ($new) $comments[$pid] = $new;
        $rm->execute([$pid]);
        $gone = array_map('intval', $rm->fetchAll(PDO::FETCH_COLUMN));
        if ($gone) $removed[$pid] = $gone;
    }
    $out['comments'] = (object)$comments;
    $out['removed_comments'] = (object)$removed;
}

$newest = (int)($_GET['newest'] ?? 0);
if ($newest > 0) $out['newer'] = cm_feed_newer_count($communityPdo, $newest, $viewer);

ms_json($out);
