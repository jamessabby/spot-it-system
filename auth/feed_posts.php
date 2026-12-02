<?php
/**
 * S.P.O.T.-IT — Social Feed posts as JSON
 * auth/feed_posts.php   GET → JSON
 *
 *   before=ID   older posts (the "Load more" button), 20 at a time
 *   after=ID    newer posts (the "N new posts" banner)
 *   mine=1      only the viewer's own posts
 *
 * Each post carries the viewer's own vote and report state, and — for posts
 * linked to a CCTV detection — that event's CURRENT status (not the status
 * at the time of posting). pages/forum.php renders posts with the same
 * function whether they came with the page or from here.
 *
 * MICROSERVICES: community DB; detection status via ms_detection_status_map().
 */
require_once __DIR__ . '/service_bootstrap.php';
require_once __DIR__ . '/feed_helpers.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])) ms_json(['success' => false, 'message' => 'Sign in again.'], 401);
$viewer = (int)$_SESSION['user_id'];
session_write_close();

$before = (int)($_GET['before'] ?? 0);
$after  = (int)($_GET['after'] ?? 0);
$mine   = ($_GET['mine'] ?? '') === '1';

if ($after > 0) {
    // Newer than what is on screen: fetch the newest page and keep only those.
    $posts = array_values(array_filter(cm_feed_posts($communityPdo, $viewer, 50, 0, $mine), fn($p) => (int)$p['id'] > $after));
} else {
    $posts = cm_feed_posts($communityPdo, $viewer, 20, $before, $mine);
}

ms_json(['success' => true, 'posts' => feed_decorate($posts, $monitorPdo), 'more' => count($posts) === 20 && !$after]);
