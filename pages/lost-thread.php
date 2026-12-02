<?php
/**
 * S.P.O.T.-IT — Lost & Found
 * pages/lost-thread.php   (URL kept; it was "Lost & Found Thread")
 *
 * Two kinds of entries:
 *   1. At the Dispensing Room — official recovered items (spotit_lf_db.recovered_items).
 *      Claimable with student ID + photo at handoff.
 *   2. Found-item posts — forum_posts category found_item (migrations 10 + 19):
 *      - a STUDENT found something in a lab or lecture room, posts it with the
 *        room, when they saw it, 1–2 photos and WHEN they will bring it to the
 *        Dispensing Room. Staff approve the post before anyone else sees it;
 *      - an ADMIN posts a housekeeper's find (published at once, usually already
 *        at the Dispensing Room).
 *      When the item is handed in, staff press "Received" — it becomes an
 *      ordinary Dispensing Room item (tab 1) and the post is archived.
 * Admins also get the Review tab: Pending / Approved / Rejected / Archived.
 *
 * Links: ?post=1 opens the post form; ?edit=<id> reopens the viewer's own
 * pending/rejected post to fix and resubmit.
 *
 * No SQL here: services/lostfound/db.php, services/community/db.php,
 * services/monitoring/db.php. Writes go to auth/listing_submit.php and
 * auth/moderate_post.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/listing_media.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();
$active_page = 'thread';
$user_role   = $_SESSION['user_role'] ?? 'student';
$isAdmin     = in_array($user_role, ['admin', 'staff'], true);
$me          = (int)($_SESSION['user_id'] ?? 0);

$items      = lf_recovered_board($lfPdo);
$listings   = cm_listings($communityPdo, 'approved');
$modCounts  = $isAdmin ? cm_listing_counts($communityPdo) : [];
$review     = [];
if ($isAdmin) foreach (['pending', 'rejected', 'archived'] as $st) $review[$st] = cm_listings($communityPdo, $st);
$review['approved'] = $listings;
$openHandoffs = $isAdmin ? [] : cm_user_open_handoff_posts($communityPdo, $me);   // legacy "lost" listings
$roomCodes  = array_column(ms_rooms_for_list($monitorPdo), 'room_id');

// ?edit=<id>: the author fixes their own pending / rejected post.
$editPost = null;
if (($eid = (int)($_GET['edit'] ?? 0)) > 0) {
    $ep = cm_listing($communityPdo, $eid);
    if ($ep && (int)$ep['user_id'] === $me && !$ep['is_removed'] && in_array($ep['moderation_status'], ['pending', 'rejected'], true)) {
        $editPost = [
            'id' => (int)$ep['id'], 'title' => $ep['title'], 'details' => $ep['content'], 'room' => $ep['item_location'],
            'seen_at' => $ep['seen_at'] ? date('Y-m-d\TH:i', strtotime($ep['seen_at'])) : '',
            'dropoff_at' => $ep['dropoff_at'] ? date('Y-m-d\TH:i', strtotime($ep['dropoff_at'])) : '',
            'at_dispensing' => (int)$ep['at_dispensing'], 'note' => $ep['moderation_status'] === 'rejected' ? $ep['moderation_note'] : '',
            'photos' => array_values(array_filter([listing_photo_url($ep['image1']), listing_photo_url($ep['image2'])])),
        ];
    }
}

$tab = $_GET['tab'] ?? 'items';
if (!in_array($tab, ['items', 'listings', 'review'], true) || ($tab === 'review' && !$isAdmin)) $tab = 'items';
$q   = trim((string)($_GET['q'] ?? ''));

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
function lt_icon(string $type): string {
    $t = strtolower($type);
    foreach (['umbrella' => 'fa-umbrella', 'cable' => 'fa-plug', 'usb' => 'fa-plug', 'calculator' => 'fa-calculator',
              'bottle' => 'fa-bottle-water', 'tumbler' => 'fa-bottle-water', 'water' => 'fa-bottle-water',
              'earphone' => 'fa-headphones', 'headphone' => 'fa-headphones', 'card' => 'fa-id-card',
              'phone' => 'fa-mobile-screen', 'wallet' => 'fa-wallet', 'bag' => 'fa-bag-shopping',
              'key' => 'fa-key', 'laptop' => 'fa-laptop', 'book' => 'fa-book', 'pen' => 'fa-pen'] as $k => $i) {
        if (str_contains($t, $k)) return $i;
    }
    return 'fa-box';
}
$ago = function (string $dt): string {
    $d = time() - strtotime($dt);
    if ($d < 3600)  return max(1, (int)floor($d / 60)) . ' min ago';
    if ($d < 86400) return (int)floor($d / 3600) . ' h ago';
    return date('M j, Y', strtotime($dt));
};
$when = fn(?string $dt) => $dt ? date('D, M j · g:i A', strtotime($dt)) : '—';

/** Card / review details of one found-item post, shared by the board and the review list. */
$listingFacts = function (array $l) use ($e, $when): string {
    $out = '<ul class="lf-meta">';
    if ($l['item_location']) {
        $out .= '<li><i class="fa-solid fa-door-open"></i> ' . $e($l['item_location']) . ($l['item_floor'] ? ' · ' . $e($l['item_floor']) : '') . '</li>';
    }
    if ($l['seen_at']) $out .= '<li><i class="fa-regular fa-eye"></i> Seen ' . $e($when($l['seen_at'])) . '</li>';
    $out .= '</ul>';
    if ($l['category'] === 'found_item') {
        if ($l['at_dispensing']) {
            $out .= '<div class="lf-drop is-there"><i class="fa-solid fa-building-flag"></i> <span>Already at the Dispensing Room</span></div>';
        } elseif ($l['dropoff_at']) {
            $late = strtotime($l['dropoff_at']) < time();
            $out .= '<div class="lf-drop' . ($late ? ' is-due' : '') . '"><i class="fa-solid fa-person-walking-luggage"></i> <span>'
                  . ($late ? 'Due at the Dispensing Room since ' : 'Bringing it to the Dispensing Room on ')
                  . '<b>' . $e($when($l['dropoff_at'])) . '</b></span></div>';
        }
    }
    return $out;
};
$photos = function (array $l) use ($e): string {
    $urls = array_values(array_filter([listing_photo_url($l['image1'] ?? null), listing_photo_url($l['image2'] ?? null)]));
    if (!$urls) return '';
    $h = '<div class="lf-photos n' . count($urls) . '">';
    foreach ($urls as $i => $u) {
        $h .= '<button type="button" class="lf-photo" onclick="spotitOpenImage(this.querySelector(\'img\').src)" aria-label="Open photo ' . ($i + 1) . '">'
            . '<img src="' . $e($u) . '" alt="Photo of ' . $e($l['title']) . '" loading="lazy" onerror="this.parentElement.classList.add(&quot;is-broken&quot;)"></button>';
    }
    return $h . '</div>';
};
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Lost &amp; Found | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/community.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/lost-thread.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body data-skeleton="thread">
<script src="<?= spotit_asset('js/skeleton.js') ?>"></script>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Lost &amp; Found</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body lf-page">

      <div class="comm-header">
        <div class="comm-header-left">
          <p><?= $isAdmin ? 'Items held at the Dispensing Room, found-item posts, and posts waiting for your review.'
                          : 'Items held at the Dispensing Room and items other people found. Pick-up is always at the Dispensing Room.' ?></p>
        </div>
        <button class="lf-post-btn" onclick="openListingModal()"><i class="fa-solid fa-camera"></i> <?= $isAdmin ? 'Post a found item' : 'I found an item' ?></button>
      </div>

      <div class="lf-tabs seg-tabs" role="tablist">
        <a class="seg-tab<?= $tab === 'items' ? ' active' : '' ?>" href="?tab=items<?= $q ? '&q=' . urlencode($q) : '' ?>">
          <i class="fa-solid fa-building-flag"></i> At the Dispensing Room <span class="count"><?= count($items) ?></span></a>
        <a class="seg-tab<?= $tab === 'listings' ? ' active' : '' ?>" href="?tab=listings<?= $q ? '&q=' . urlencode($q) : '' ?>">
          <i class="fa-solid fa-hand-holding-heart"></i> Found-item posts <span class="count"><?= count($listings) ?></span></a>
        <?php if ($isAdmin): ?>
        <a class="seg-tab<?= $tab === 'review' ? ' active' : '' ?>" href="?tab=review">
          <i class="fa-solid fa-list-check"></i> Review posts <span class="count<?= $modCounts['pending'] ? ' is-hot' : '' ?>"><?= $modCounts['pending'] ?></span></a>
        <?php endif; ?>
      </div>

      <div class="forum-layout lf-layout">
      <div class="lf-main">
      <form class="lf-search" role="search" onsubmit="return false">
        <i class="fa-solid fa-magnifying-glass"></i>
        <input type="search" id="lfSearch" value="<?= $e($q) ?>" placeholder="Search items — tumbler, phone, umbrella, a room…" aria-label="Search lost and found"/>
      </form>

      <?php if ($tab === 'items'): ?>
      <?php /* ── Official recovered items ── */ ?>
      <div class="lf-filter">
        <button class="lf-chip active" data-filter="all">All</button>
        <button class="lf-chip" data-filter="available">Available</button>
        <button class="lf-chip" data-filter="progress">Claim in progress</button>
        <span class="lf-filter-note"><i class="fa-solid fa-location-dot"></i> Pick-up for every item: Dispensing Room</span>
      </div>
      <div class="lf-grid" id="lfGrid">
        <?php if (!$items): ?>
          <div class="empty-state lf-empty"><i class="fa-solid fa-box-open"></i><p>Nothing at the Dispensing Room right now.</p></div>
        <?php endif; ?>
        <?php foreach ($items as $it):
          $claimed = $it['status'] === 'claimed';
          $inReview = $it['status'] === 'pending_claim';
          $name = $it['item_type'] ?: 'Unlabelled item';
          $snapUrl = $it['snapshot_path'] ? ms_snapshot_url($it['snapshot_path']) : null; ?>
        <article class="lf-card<?= $claimed ? ' is-claimed' : '' ?>" data-status="<?= $inReview ? 'progress' : 'available' ?>"
                 data-search="<?= $e(strtolower($name . ' ' . $it['item_description'] . ' ' . $it['room_id'] . ' ' . $it['found_location'])) ?>">
          <?php if ($snapUrl): ?>
            <button type="button" class="lf-card-thumb" onclick="spotitOpenImage(this.querySelector('img').src)" aria-label="Open photo">
              <img src="<?= $e($snapUrl) ?>" alt="Photo of <?= $e($name) ?>" loading="lazy" onerror="this.parentElement.classList.add('is-broken')"></button>
          <?php else: ?>
            <div class="lf-card-icon"><i class="fa-solid <?= lt_icon($name . ' ' . $it['item_description']) ?>"></i></div>
          <?php endif; ?>
          <div class="lf-card-body">
            <div class="lf-card-top">
              <h3><?= $e($name) ?></h3>
              <?php if ($claimed): ?><span class="status-pill tone-muted">Claimed</span>
              <?php elseif ($inReview): ?><span class="status-pill tone-warn"><span class="dot"></span>Claim in progress</span>
              <?php else: ?><span class="status-pill tone-ok"><span class="dot"></span>Available</span><?php endif; ?>
            </div>
            <p class="lf-desc"><?= $e($it['item_description']) ?></p>
            <ul class="lf-meta">
              <li><i class="fa-solid fa-door-open"></i> Found in <?= $e(($it['room_id'] && $it['room_id'] !== 'SURRENDER') ? $it['room_id'] : ($it['found_location'] ?: '—')) ?></li>
              <li><i class="fa-regular fa-clock"></i> <?= $e(date('M j, Y · g:i A', strtotime($it['recovered_at']))) ?></li>
              <li><i class="fa-solid <?= $it['source'] === 'cctv_auto' ? 'fa-video' : 'fa-hand' ?>"></i> <?= $it['source'] === 'cctv_auto' ? 'Spotted by CCTV' : 'Handed in' ?></li>
            </ul>
            <div class="lf-actions">
              <?php if (!$claimed && !$inReview): ?>
              <button class="btn btn-primary btn-sm" onclick="openClaimModal(<?= (int)$it['recovery_id'] ?>, <?= $e(json_encode($name)) ?>, <?= $e(json_encode($it['room_id'])) ?>)">
                <i class="fa-solid fa-hand-holding"></i> This is mine</button>
              <?php endif; ?>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>

      <?php elseif ($tab === 'listings'): ?>
      <?php /* ── Approved found-item posts ── */ ?>
      <div class="lf-filter">
        <button class="lf-chip active" data-filter="all">All</button>
        <button class="lf-chip" data-filter="due">On the way</button>
        <button class="lf-chip" data-filter="there">At the Dispensing Room</button>
        <span class="lf-filter-note"><i class="fa-solid fa-shield-halved"></i> Students' posts are checked by staff before they appear</span>
      </div>
      <div class="lf-grid lf-posts" id="lfGrid">
        <?php if (!$listings): ?>
          <div class="empty-state lf-empty"><i class="fa-solid fa-hand-holding-heart"></i><p>No found-item posts yet. Found something? Post it with a photo.</p></div>
        <?php endif; ?>
        <?php foreach ($listings as $l):
          $found = $l['category'] === 'found_item';
          $mine  = (int)$l['user_id'] === $me;
          $staff = $l['author_role'] !== 'student'; ?>
        <article class="lf-card lf-post" data-status="<?= $l['at_dispensing'] ? 'there' : 'due' ?>"
                 data-search="<?= $e(strtolower($l['title'] . ' ' . $l['content'] . ' ' . $l['item_location'] . ' ' . $l['author_name'])) ?>">
          <?= $photos($l) ?>
          <div class="lf-card-body">
            <div class="lf-card-top">
              <h3><?= $e($l['title']) ?></h3>
              <span class="status-pill <?= $found ? 'tone-ok' : 'tone-info' ?>"><?= $found ? 'Found' : 'Lost' ?></span>
            </div>
            <?= $listingFacts($l) ?>
            <p class="lf-desc"><?= nl2br($e($l['content'])) ?></p>
            <div class="lf-by"><span class="lf-av<?= $staff ? ' is-staff' : '' ?>"><?= $e(mb_strtoupper(mb_substr($l['author_name'], 0, 1))) ?></span>
              <?= $e($l['author_name']) ?><?= $staff ? ' <span class="lf-staff">Staff</span>' : '' ?> · <?= $e($ago($l['created_at'])) ?></div>
            <div class="lf-actions">
              <?php if ($found && !$isAdmin && !$mine): ?>
                <span class="lf-hint"><i class="fa-solid fa-circle-info"></i> Yours? Claim it at the Dispensing Room once it is there — it then appears under <a href="?tab=items">At the Dispensing Room</a>.</span>
              <?php elseif (!$found && !$isAdmin && !$mine): /* legacy "lost" listings keep the student-to-student request */ ?>
                <?php if (in_array((int)$l['id'], $openHandoffs, true)): ?>
                  <a class="btn btn-sm" href="my-claims.php"><i class="fa-regular fa-clock"></i> Request sent — see My Claims</a>
                <?php else: ?>
                  <button class="btn-claim is-primary" onclick="openHandoffModal(<?= (int)$l['id'] ?>, <?= $e(json_encode($l['title'])) ?>, false)"><i class="fa-solid fa-hand-holding-heart"></i> I found this</button>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($isAdmin && $found): ?>
                <button class="btn-claim is-primary" onclick="moderate(<?= (int)$l['id'] ?>,'receive')"><i class="fa-solid fa-box-archive"></i> Received at Dispensing Room</button>
              <?php endif; ?>
              <?php if ($isAdmin): ?>
                <button class="btn btn-sm" onclick="moderate(<?= (int)$l['id'] ?>,'archive')"><i class="fa-solid fa-folder-closed"></i> Archive</button>
              <?php endif; ?>
              <?php if ($mine): ?>
                <button class="btn btn-sm" onclick="removeListing(<?= (int)$l['id'] ?>)"><i class="fa-regular fa-trash-can"></i> Remove</button>
              <?php endif; ?>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>

      <?php else: /* review — admin only */
        $rv = $_GET['status'] ?? 'pending';
        if (!isset($review[$rv])) $rv = 'pending'; ?>
      <div class="lf-filter">
        <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'archived' => 'Archived'] as $k => $lbl): ?>
          <a class="lf-chip<?= $rv === $k ? ' active' : '' ?>" href="?tab=review&status=<?= $k ?>"><?= $lbl ?> <b><?= $modCounts[$k] ?></b></a>
        <?php endforeach; ?>
        <span class="lf-filter-note"><i class="fa-solid fa-circle-info"></i> Nothing is deleted here — rejected and archived posts can be restored</span>
      </div>
      <div class="lf-review">
        <?php if (!$review[$rv]): ?>
          <div class="empty-state"><i class="fa-solid fa-inbox"></i><p>No <?= $rv ?> posts.</p></div>
        <?php endif; ?>
        <?php foreach ($review[$rv] as $l): ?>
        <article class="lf-rv-row" data-id="<?= (int)$l['id'] ?>">
          <?= $photos($l) ?>
          <div class="lf-rv-main">
            <div class="lf-rv-title"><span class="status-pill <?= $l['category'] === 'found_item' ? 'tone-ok' : 'tone-info' ?>"><?= $l['category'] === 'found_item' ? 'Found' : 'Lost' ?></span> <?= $e($l['title']) ?></div>
            <?= $listingFacts($l) ?>
            <p><?= nl2br($e($l['content'])) ?></p>
            <div class="lf-rv-meta"><?= $e($l['author_name']) ?><?= $l['author_role'] !== 'student' ? ' (staff)' : '' ?> · posted <?= $e(date('M j, g:i A', strtotime($l['created_at']))) ?>
              <?php if ($l['received_recovery_id']): ?> · <b>received at the Dispensing Room</b><?php endif; ?>
              <?php if ($l['moderation_note']): ?> · <em>Note: <?= $e($l['moderation_note']) ?></em><?php endif; ?></div>
            <?php if (!$l['image1'] && $l['category'] === 'found_item'): ?><div class="lf-rv-warn"><i class="fa-solid fa-triangle-exclamation"></i> Posted before photos were required — no photo.</div><?php endif; ?>
          </div>
          <div class="lf-rv-actions">
            <?php if (in_array($rv, ['pending', 'rejected', 'archived'], true) && !$l['received_recovery_id']): ?>
              <button class="btn-claim is-primary" onclick="moderate(<?= (int)$l['id'] ?>,'approve')"><i class="fa-solid fa-check"></i> <?= $rv === 'pending' ? 'Approve' : 'Restore' ?></button>
            <?php endif; ?>
            <?php if ($rv === 'pending'): ?>
              <button class="btn-claim is-danger" onclick="openRejectModal(<?= (int)$l['id'] ?>)"><i class="fa-solid fa-xmark"></i> Reject</button>
            <?php endif; ?>
            <?php if ($rv === 'approved' && $l['category'] === 'found_item'): ?>
              <button class="btn-claim is-primary" onclick="moderate(<?= (int)$l['id'] ?>,'receive')"><i class="fa-solid fa-box-archive"></i> Received</button>
            <?php endif; ?>
            <?php if (in_array($rv, ['approved', 'rejected'], true)): ?>
              <button class="btn-claim" onclick="moderate(<?= (int)$l['id'] ?>,'archive')"><i class="fa-solid fa-folder-closed"></i> Archive</button>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div id="lfNoResults" class="empty-state" hidden><i class="fa-solid fa-magnifying-glass"></i><p>Nothing matches that search.</p></div>
      </div><?php /* /lf-main */ ?>

      <aside class="forum-sidebar">
        <?php if ($isAdmin): ?>
        <a class="comm-sidebar-card lf-side-link<?= $modCounts['pending'] ? ' is-hot' : '' ?>" href="?tab=review">
          <i class="fa-solid fa-list-check"></i>
          <div><strong><?= (int)$modCounts['pending'] ?> post<?= $modCounts['pending'] == 1 ? '' : 's' ?> to review</strong><span>Approve before students see them</span></div>
          <i class="fa-solid fa-chevron-right"></i>
        </a>
        <a class="comm-sidebar-card lf-side-link" href="claiming-station.php">
          <i class="fa-solid fa-hand-holding"></i>
          <div><strong>Claiming Station</strong><span>Approve claims, hand items over, record surrenders</span></div>
          <i class="fa-solid fa-chevron-right"></i>
        </a>
        <?php endif; ?>

        <div class="comm-sidebar-card">
          <div class="card-head"><div class="card-title"><i class="fa-solid fa-hand-holding-heart"></i> Found something?</div></div>
          <ol class="lf-steps">
            <li><span>1</span><div>Tap <em>I found an item</em>: the room, when you saw it, 1–2 photos.</div></li>
            <li><span>2</span><div>Pick when you will bring it to the <em>Dispensing Room</em>.</div></li>
            <li><span>3</span><div>Staff check the post, then it appears here for everyone.</div></li>
            <li><span>4</span><div>Hand it in. The owner claims it there with their student ID.</div></li>
          </ol>
        </div>

        <div class="comm-sidebar-card">
          <div class="card-head"><div class="card-title"><i class="fa-solid fa-route"></i> How claiming works</div></div>
          <ol class="lf-steps">
            <li><span>1</span><div>Find your item under <em>At the Dispensing Room</em>.</div></li>
            <li><span>2</span><div>Tap <em>This is mine</em> and describe it so staff can tell it is yours.</div></li>
            <li><span>3</span><div>Staff review the claim. Follow it under <a href="<?= $isAdmin ? 'claiming-station.php' : 'my-claims.php' ?>">My Claims</a>.</div></li>
            <li><span>4</span><div>Collect it at the Dispensing Room with your student ID. A photo is taken at handoff.</div></li>
          </ol>
        </div>

        <?php if (!$isAdmin): ?>
        <a class="comm-sidebar-card lf-side-link" href="forum.php">
          <i class="fa-solid fa-comments"></i>
          <div><strong>Lost something?</strong><span>Ask on the Social Feed if anyone saw it</span></div>
          <i class="fa-solid fa-chevron-right"></i>
        </a>
        <a class="comm-sidebar-card lf-side-link" href="my-posts.php">
          <i class="fa-solid fa-pen-to-square"></i>
          <div><strong>My Posts</strong><span>Your posts and their review status</span></div>
          <i class="fa-solid fa-chevron-right"></i>
        </a>
        <?php endif; ?>
      </aside>
      </div><?php /* /forum-layout */ ?>
    </div>
  </div>
</div>

<?php /* Claim modal (unchanged behaviour: auth/submit_claim.php) */ ?>
<div class="modal-overlay" id="claimModal" onclick="if(event.target===this)closeModal('claimModal')">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head"><div class="modal-title">Claim item</div><div class="modal-close" onclick="closeModal('claimModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="lf-modal-lead">Claiming <strong id="claimItemName">—</strong>, found in <strong id="claimItemRoom">—</strong>. Bring your student ID to the Dispensing Room; staff check your description against the item.</p>
      <div class="form-group"><label class="form-label">Full name *</label><input type="text" id="ci_name" class="form-control" value="<?= $e($_SESSION['user_name'] ?? '') ?>"/></div>
      <div class="form-group"><label class="form-label">Student number *</label><input type="text" id="ci_id" class="form-control" placeholder="e.g. 202330005" maxlength="9" inputmode="numeric"/></div>
      <div class="form-group"><label class="form-label">What makes it yours? *</label><textarea id="ci_desc" class="form-control" rows="3" placeholder="Colour, brand, stickers, contents, damage…"></textarea></div>
      <div class="form-group"><label class="form-label">Contact number</label><input type="tel" id="ci_contact" class="form-control" placeholder="09xx xxx xxxx"/></div>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('claimModal')">Cancel</button>
        <button class="modal-btn recover" onclick="submitClaim()"><i class="fa-solid fa-paper-plane"></i> Submit claim</button>
      </div>
    </div>
  </div>
</div>

<?php /* Legacy "lost" listings: student-to-student request (auth/listing_handoff.php, migration 12) */ ?>
<div class="modal-overlay" id="handoffModal" onclick="if(event.target===this)closeModal('handoffModal')">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head"><div class="modal-title" id="hoTitle">I found this</div><div class="modal-close" onclick="closeModal('handoffModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="lf-modal-lead" id="hoLead">—</p>
      <div class="form-group"><label class="form-label" id="hoLabel">What did you find, and where? *</label>
        <textarea id="ho_msg" class="form-control" rows="4" maxlength="1000"></textarea></div>
      <p class="lf-modal-note"><i class="fa-solid fa-location-dot"></i> If the poster accepts, you meet at the Dispensing Room and both confirm the handover in My Claims.</p>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('handoffModal')">Cancel</button>
        <button class="modal-btn recover" onclick="submitHandoff()"><i class="fa-solid fa-paper-plane"></i> Send request</button>
      </div>
    </div>
  </div>
</div>

<?php /* Found-item post (auth/listing_submit.php) */ ?>
<div class="modal-overlay" id="listingModal" onclick="if(event.target===this)closeModal('listingModal')">
  <div class="modal-box lf-form-box">
    <div class="modal-head"><div class="modal-title" id="liTitle"><i class="fa-solid fa-hand-holding-heart"></i> <?= $isAdmin ? 'Post a found item' : 'I found an item' ?></div><div class="modal-close" onclick="closeModal('listingModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <div class="lf-reject-note" id="liRejectNote" hidden><i class="fa-solid fa-circle-exclamation"></i> <span></span></div>
      <div class="form-group">
        <label class="form-label" for="li_title">What is it? *</label>
        <input type="text" id="li_title" class="form-control" maxlength="120" placeholder="e.g. Blue Hydro Flask tumbler"/>
      </div>
      <div class="lf-form-row">
        <div class="form-group">
          <label class="form-label" for="li_room">Room *</label>
          <input type="text" id="li_room" class="form-control lf-room" maxlength="8" list="lfRooms" placeholder="e.g. MLH305" autocomplete="off" spellcheck="false"/>
          <datalist id="lfRooms"><?php foreach ($roomCodes as $rc): ?><option value="<?= $e($rc) ?>"><?php endforeach; ?></datalist>
          <div class="lf-floor" id="liFloor"><i class="fa-solid fa-stairs"></i> <span>Floor fills in from the room code</span></div>
        </div>
        <div class="form-group">
          <label class="form-label" for="li_seen">When did you see it? *</label>
          <input type="datetime-local" id="li_seen" class="form-control"/>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="li_body">Details *</label>
        <textarea id="li_body" class="form-control" rows="3" maxlength="2000" placeholder="Where exactly, colour, brand, stickers, what's inside… Don't write the owner's personal details."></textarea>
      </div>
      <div class="form-group">
        <label class="form-label">Photos * <span class="lf-label-hint">1 or 2 — show the item clearly</span></label>
        <div class="lf-dropzone" id="liPhotos">
          <label class="lf-add-photo" id="liAddPhoto">
            <input type="file" id="li_files" accept="image/*" multiple hidden/>
            <i class="fa-solid fa-camera"></i><span>Add photo</span>
          </label>
        </div>
      </div>
      <?php if ($isAdmin): ?>
      <label class="lf-check"><input type="checkbox" id="li_there" checked/> <span>The item is already at the Dispensing Room (e.g. a housekeeper handed it in)</span></label>
      <?php endif; ?>
      <div class="form-group" id="liDropWrap"<?= $isAdmin ? ' hidden' : '' ?>>
        <label class="form-label" for="li_drop">When will you bring it to the Dispensing Room? *</label>
        <input type="datetime-local" id="li_drop" class="form-control"/>
        <div class="lf-help">Within the next 7 days. The owner can claim it there after this time.</div>
      </div>
      <?php if (!$isAdmin): ?><p class="lf-modal-note"><i class="fa-solid fa-shield-halved"></i> Staff review your post before it goes public. You'll get a notification either way.</p><?php endif; ?>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('listingModal')">Cancel</button>
        <button class="modal-btn recover" id="liSubmit" onclick="submitListing()"><i class="fa-solid fa-paper-plane"></i> <span><?= $isAdmin ? 'Post' : 'Send for review' ?></span></button>
      </div>
    </div>
  </div>
</div>

<?php if ($isAdmin): ?>
<?php /* Admin: reject with a reason the author sees */ ?>
<div class="modal-overlay" id="rejectModal" onclick="if(event.target===this)closeModal('rejectModal')">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head"><div class="modal-title"><i class="fa-solid fa-xmark"></i> Reject post</div><div class="modal-close" onclick="closeModal('rejectModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="lf-modal-lead">The author is notified with this reason and can fix the post and send it again.</p>
      <label class="form-label" for="rjReason">Reason</label>
      <select id="rjReason" class="form-control">
        <option>Does not follow the posting format</option>
        <option>The photo does not show the item clearly</option>
        <option>The room or time is missing or wrong</option>
        <option>Duplicate of another post</option>
        <option>Not a found item — use the Social Feed instead</option>
        <option>Contains someone's personal information</option>
        <option value="">Other (write below)</option>
      </select>
      <textarea id="rjNote" class="form-control mt-2" rows="2" maxlength="200" placeholder="Optional details, e.g. what to fix"></textarea>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('rejectModal')">Cancel</button>
        <button class="modal-btn lf-danger-btn" onclick="submitReject()"><i class="fa-solid fa-xmark"></i> Reject</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="toast-stack" id="toastStack"></div>
<script>window.LF_BOOT = <?= json_encode(['admin' => $isAdmin, 'edit' => $editPost, 'openForm' => ($_GET['post'] ?? '') === '1'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/pages/lost-thread.js') ?>"></script>
</body>
</html>
