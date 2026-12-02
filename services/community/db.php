<?php
/**
 * S.P.O.T.-IT — Community Service DB
 * Database: spotit_community_db
 * Tables:   announcements, forum_posts, forum_comments, forum_votes
 *
 * MICROSERVICES: This file only connects to spotit_community_db.
 */
require_once __DIR__ . '/../../config/env.php';

function getCommunityDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . COMMUNITY_DB_NAME . ";charset=utf8mb4",
                COMMUNITY_DB_USER,
                COMMUNITY_DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Community DB connection failed']);
            exit();
        }
    }
    return $pdo;
}

// ── Social Feed ─────────────────────────────────────────────────
// pages/forum.php is now the "Social Feed" both roles share. It shows forum
// posts plus a strip of the latest announcements. Announcements are READ from
// their own table and link to announcements.php; they are never copied into
// forum_posts, so nothing appears twice and nothing has two sources of truth.

/** Columns every feed query returns (posts are aliased p). */
const CM_FEED_COLS = "p.post_id AS id, p.user_id, p.category, p.title, p.content, p.author_name AS author,
                p.author_role AS role, p.created_at, p.upvotes, p.downvotes, p.comment_count AS comments,
                p.is_auto_generated AS auto, p.is_locked AS locked,
                p.detection_id, p.detection_room, p.detection_item, p.detection_snap, p.item_location";

/**
 * Social Feed posts, newest first.
 * Each row carries the viewer's own vote (my_vote: 1, -1 or 0) and whether
 * they already reported it, so the page can paint its buttons without a
 * second request. Listings (found_item / lost_and_found) live in Lost & Found.
 * $beforeId pages backwards ("Load more"); $mine limits to the viewer's posts.
 */
function cm_feed_posts(PDO $pdo, int $viewerId, int $limit = 20, int $beforeId = 0, bool $mine = false): array {
    $where = "p.is_removed = 0 AND p.moderation_status = 'approved'
              AND p.category NOT IN ('found_item', 'lost_and_found')";
    $args  = [$viewerId, $viewerId];
    if ($beforeId > 0) { $where .= " AND p.post_id < ?"; $args[] = $beforeId; }
    if ($mine)         { $where .= " AND p.user_id = ?"; $args[] = $viewerId; }
    $st = $pdo->prepare(
        "SELECT " . CM_FEED_COLS . ",
                COALESCE(v.vote_type, 0) AS my_vote, (r.report_id IS NOT NULL) AS i_reported
           FROM forum_posts p
           LEFT JOIN forum_votes v   ON v.post_id = p.post_id AND v.user_id = ? AND v.comment_id IS NULL
           LEFT JOIN forum_reports r ON r.post_id = p.post_id AND r.reporter_id = ?
          WHERE {$where}
          ORDER BY p.post_id DESC LIMIT " . max(1, min($limit, 50))
    );
    $st->execute($args);
    return $st->fetchAll();
}

/** One feed post (for ?post= deep links from notifications), or false. */
function cm_feed_post(PDO $pdo, int $postId, int $viewerId) {
    $st = $pdo->prepare(
        "SELECT " . CM_FEED_COLS . ", p.is_removed, p.moderation_status, p.moderation_note,
                COALESCE(v.vote_type, 0) AS my_vote, (r.report_id IS NOT NULL) AS i_reported
           FROM forum_posts p
           LEFT JOIN forum_votes v   ON v.post_id = p.post_id AND v.user_id = ? AND v.comment_id IS NULL
           LEFT JOIN forum_reports r ON r.post_id = p.post_id AND r.reporter_id = ?
          WHERE p.post_id = ? AND p.category NOT IN ('found_item', 'lost_and_found') LIMIT 1"
    );
    $st->execute([$viewerId, $viewerId, $postId]);
    return $st->fetch();
}

/**
 * Comments of one post, oldest first, flat (the news feed shows one level).
 * $sinceId > 0 returns only newer comments — what the live poll asks for.
 * Removed comments are returned flagged so an open thread can blank them.
 */
function cm_feed_comments(PDO $pdo, int $postId, int $sinceId = 0): array {
    $st = $pdo->prepare(
        "SELECT comment_id AS id, user_id, author_name AS author, author_role AS role,
                content AS text, created_at, is_removed
           FROM forum_comments
          WHERE post_id = ? AND comment_id > ?
          ORDER BY comment_id ASC LIMIT 200"
    );
    $st->execute([$postId, $sinceId]);
    return $st->fetchAll();
}

/**
 * Live state for the posts on screen (polled every few seconds by the feed):
 * votes, comment count and whether the post was taken down meanwhile.
 * Keyed by post id. Unknown ids are simply absent.
 */
function cm_feed_live(PDO $pdo, array $postIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));
    if (!$ids) return [];
    $ids = array_slice($ids, 0, 100);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st  = $pdo->prepare(
        "SELECT post_id, upvotes, downvotes, comment_count, is_removed, is_locked,
                moderation_status
           FROM forum_posts WHERE post_id IN ($in)"
    );
    $st->execute($ids);
    $out = [];
    foreach ($st as $r) {
        $out[(int)$r['post_id']] = [
            'up'       => (int)$r['upvotes'],
            'down'     => (int)$r['downvotes'],
            'comments' => (int)$r['comment_count'],
            'removed'  => (int)$r['is_removed'] === 1 || $r['moderation_status'] !== 'approved',
            'locked'   => (int)$r['is_locked'] === 1,
        ];
    }
    return $out;
}

/** Newest visible feed post id (the feed shows "N new posts" above it). */
function cm_feed_newer_count(PDO $pdo, int $afterId, int $viewerId): int {
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM forum_posts
          WHERE post_id > ? AND user_id <> ? AND is_removed = 0 AND moderation_status = 'approved'
            AND category NOT IN ('found_item', 'lost_and_found')"
    );
    $st->execute([$afterId, $viewerId]);
    return (int)$st->fetchColumn();
}

// ── Reports (migration 19) ───────────────────────────────────────────────────

/** Posts with open reports, most-reported first, each with its reasons. */
function cm_open_reports(PDO $pdo): array {
    $rows = $pdo->query(
        "SELECT p.post_id AS id, p.user_id, p.author_name AS author, p.author_role AS role,
                p.content, p.created_at, p.upvotes, p.downvotes, p.comment_count AS comments,
                COUNT(r.report_id) AS report_count, MIN(r.created_at) AS first_report
           FROM forum_reports r
           JOIN forum_posts p ON p.post_id = r.post_id
          WHERE r.status = 'open' AND p.is_removed = 0
          GROUP BY p.post_id
          ORDER BY report_count DESC, first_report ASC"
    )->fetchAll();
    if (!$rows) return [];
    $ids = array_column($rows, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st  = $pdo->prepare(
        "SELECT post_id, reporter_name, reason, details, created_at
           FROM forum_reports WHERE status = 'open' AND post_id IN ($in) ORDER BY created_at ASC"
    );
    $st->execute($ids);
    $byPost = [];
    foreach ($st as $r) $byPost[(int)$r['post_id']][] = $r;
    foreach ($rows as &$row) $row['reports'] = $byPost[(int)$row['id']] ?? [];
    unset($row);
    return $rows;
}

/** Number of posts with at least one open report (sidebar / tab badge). */
function cm_open_report_count(PDO $pdo): int {
    try {
        return (int)$pdo->query(
            "SELECT COUNT(DISTINCT r.post_id) FROM forum_reports r
               JOIN forum_posts p ON p.post_id = r.post_id
              WHERE r.status = 'open' AND p.is_removed = 0"
        )->fetchColumn();
    } catch (Throwable $e) { return 0; }   // table missing before migration 19
}

/** Latest published announcements, pinned first. */
function cm_latest_announcements(PDO $pdo, int $limit = 3): array {
    return $pdo->query(
        "SELECT announcement_id AS id, title, category, is_pinned AS pinned, created_at
           FROM announcements WHERE is_published = 1
          ORDER BY is_pinned DESC, created_at DESC LIMIT " . max(1, min($limit, 10))
    )->fetchAll();
}

/** Totals for the feed sidebar. */
function cm_feed_stats(PDO $pdo): array {
    return [
        'posts'      => (int)$pdo->query("SELECT COUNT(*) FROM forum_posts WHERE is_removed = 0")->fetchColumn(),
        'comments'   => (int)$pdo->query("SELECT COUNT(*) FROM forum_comments")->fetchColumn(),
        'upvotes'    => (int)$pdo->query("SELECT IFNULL(SUM(upvotes),0) FROM forum_posts WHERE is_removed = 0")->fetchColumn(),
        'detections' => (int)$pdo->query("SELECT COUNT(*) FROM forum_posts WHERE category = 'detection_thread' AND is_removed = 0")->fetchColumn(),
    ];
}

// ── Lost & Found item listings (migration 10) ────────────────────
// Student "I found / I lost something" posts. Same table as the feed, told
// apart by category; only 'approved' ones are public.
const CM_LISTING_CATEGORIES = "('found_item','lost_and_found')";

/** Columns of a listing card (migration 19 adds floor, times, photos). */
const CM_LISTING_COLS = "post_id AS id, user_id, author_name, author_role, category, title, content,
                item_location, item_floor, seen_at, dropoff_at, at_dispensing, image1, image2,
                received_recovery_id, moderation_status, moderation_note, moderated_at, created_at";

/** One listing (any status) or false. */
function cm_listing(PDO $pdo, int $postId) {
    $st = $pdo->prepare("SELECT " . CM_LISTING_COLS . ", is_removed FROM forum_posts
                          WHERE post_id = ? AND category IN " . CM_LISTING_CATEGORIES . " LIMIT 1");
    $st->execute([$postId]);
    return $st->fetch();
}

/** Listings with the given moderation status, newest first. */
function cm_listings(PDO $pdo, string $status = 'approved', int $limit = 200): array {
    $st = $pdo->prepare(
        "SELECT " . CM_LISTING_COLS . "
           FROM forum_posts
          WHERE is_removed = 0 AND category IN " . CM_LISTING_CATEGORIES . " AND moderation_status = ?
          ORDER BY created_at DESC LIMIT " . max(1, min($limit, 500))
    );
    $st->execute([$status]);
    return $st->fetchAll();
}

/**
 * Published Lost & Found reports that name one room and are still open
 * (approved = on the board; an archived one was received or closed). For the
 * Alerts room page, which shows them beside the CCTV events without mixing them in.
 */
function cm_room_open_listings(PDO $pdo, string $room, int $limit = 20): array {
    $st = $pdo->prepare(
        "SELECT " . CM_LISTING_COLS . "
           FROM forum_posts
          WHERE is_removed = 0 AND category IN " . CM_LISTING_CATEGORIES . "
            AND moderation_status = 'approved' AND item_location = ?
          ORDER BY created_at DESC LIMIT " . max(1, min($limit, 100))
    );
    $st->execute([$room]);
    return $st->fetchAll();
}

/**
 * Students' "Lost item" Social Feed posts (migration 20) that name one room as
 * the last place the item was left, from the last $days days, newest first.
 * They have no found/closed state, hence the time window.
 */
function cm_room_lost_reports(PDO $pdo, string $room, int $days = 30, int $limit = 20): array {
    $st = $pdo->prepare(
        "SELECT post_id AS id, author_name, title, created_at
           FROM forum_posts
          WHERE is_removed = 0 AND moderation_status = 'approved' AND category = 'lost_item'
            AND item_location = ? AND created_at >= NOW() - INTERVAL " . max(1, min($days, 365)) . " DAY
          ORDER BY created_at DESC LIMIT " . max(1, min($limit, 100))
    );
    $st->execute([$room]);
    return $st->fetchAll();
}

/** ['pending'=>n,'approved'=>n,'rejected'=>n,'archived'=>n] for listings. */
function cm_listing_counts(PDO $pdo): array {
    $out = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'archived' => 0];
    $rows = $pdo->query(
        "SELECT moderation_status, COUNT(*) n FROM forum_posts
          WHERE is_removed = 0 AND category IN " . CM_LISTING_CATEGORIES . "
          GROUP BY moderation_status"
    )->fetchAll();
    foreach ($rows as $r) $out[$r['moderation_status']] = (int)$r['n'];
    return $out;
}

/**
 * A user's own posts (listings + feed) for My Posts.
 * Includes posts an ADMIN took down (is_removed = 1 with a moderation note), so
 * the author can see why; posts the author deleted themselves are left out.
 */
function cm_user_posts(PDO $pdo, int $userId): array {
    $st = $pdo->prepare(
        "SELECT post_id, title, content, category, item_location, item_floor, seen_at, dropoff_at, at_dispensing,
                image1, image2, received_recovery_id, created_at, upvotes, downvotes, comment_count,
                is_locked, is_removed, moderation_status, moderation_note, moderated_at
           FROM forum_posts
          WHERE user_id = ? AND (is_removed = 0 OR (moderated_by IS NOT NULL AND moderated_by <> user_id AND moderation_note IS NOT NULL))
          ORDER BY created_at DESC"
    );
    $st->execute([$userId]);
    return $st->fetchAll();
}

// ── Announcements ───────────────────────────────────────────────
/** Announcements, pinned first. $all includes unpublished ones (admin view). */
function cm_announcements(PDO $pdo, bool $all = false): array {
    return $pdo->query(
        "SELECT announcement_id AS id, author_name AS author, title, content, category,
                is_pinned AS pinned, is_published AS published, view_count AS views, created_at
           FROM announcements " . ($all ? '' : 'WHERE is_published = 1') . "
          ORDER BY is_published DESC, is_pinned DESC, created_at DESC"
    )->fetchAll();
}

/** IDs of announcements this user has opened (migration 11). */
function cm_read_announcement_ids(PDO $pdo, int $userId): array {
    $st = $pdo->prepare("SELECT announcement_id FROM announcement_reads WHERE user_id = ?");
    $st->execute([$userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}


// ── Listing handoffs (migration 12) ─────────────────────────────
// Student-to-student settling of a Lost & Found listing at the Dispensing Room.

/** Every handoff the user is part of (as poster or requester), open ones first. */
function cm_user_handoffs(PDO $pdo, int $userId): array {
    $st = $pdo->prepare(
        "SELECT h.*, p.title, p.category, p.item_location
           FROM listing_handoffs h
           JOIN forum_posts p ON p.post_id = h.post_id
          WHERE h.poster_id = ? OR h.requester_id = ?
          ORDER BY FIELD(h.status, 'accepted', 'requested', 'completed', 'declined', 'cancelled'), h.created_at DESC"
    );
    $st->execute([$userId, $userId]);
    return $st->fetchAll();
}

/** Post ids the user already has an open (requested/accepted) request on. */
function cm_user_open_handoff_posts(PDO $pdo, int $userId): array {
    $st = $pdo->prepare("SELECT post_id FROM listing_handoffs WHERE requester_id = ? AND status IN ('requested','accepted')");
    $st->execute([$userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Post figures for Analytics: found-item posts by review state; lost-item and feed posts (30 days). */
function cm_records_stats(PDO $pdo): array
{
    $r = $pdo->query(
        "SELECT SUM(category = 'lost_item') lost_n,
                SUM(category NOT IN ('lost_item','found_item','lost_and_found')) feed_n
           FROM forum_posts WHERE is_removed = 0 AND created_at >= CURDATE() - INTERVAL 29 DAY"
    )->fetch() ?: [];
    return ['found_posts' => cm_listing_counts($pdo), 'lost_posts_30d' => (int)($r['lost_n'] ?? 0), 'feed_posts_30d' => (int)($r['feed_n'] ?? 0)];
}
