<?php
/**
 * S.P.O.T.-IT — Social Feed helpers shared by pages/forum.php and auth/feed_posts.php.
 * Helpers only, no endpoint. Uses service_bootstrap.php's PDOs passed in by the caller.
 */

/** Add the live detection status to detection-linked posts. */
function feed_decorate(array $posts, PDO $monitorPdo): array {
    $states = [];
    $ids = array_filter(array_column($posts, 'detection_id'));
    if ($ids) { try { $states = ms_detection_status_map($monitorPdo, $ids); } catch (Throwable $e) {} }
    foreach ($posts as &$p) {
        $s = $p['detection_id'] ? ($states[(int)$p['detection_id']] ?? null) : null;
        $p['detection_status'] = $s['status_label'] ?? ($p['detection_id'] ? 'Detected' : null);
        $p['detection_closed'] = (bool)($s['closed'] ?? false);
        foreach (['id', 'user_id', 'upvotes', 'downvotes', 'comments', 'my_vote', 'i_reported', 'locked', 'auto'] as $k) $p[$k] = (int)$p[$k];
    }
    unset($p);
    return $posts;
}
