<?php
/**
 * S.P.O.T.-IT — My Posts
 * pages/my-posts.php
 *
 * No SQL here: services/community/db.php, services/lostfound/db.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/listing_media.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();

$active_page = 'posts';
$user_role   = $_SESSION['user_role'] ?? 'student';
$userId      = (int)($_SESSION['user_id'] ?? 0);

$userPosts = cm_user_posts($communityPdo, $userId);
$claims    = lf_user_claims($lfPdo, $userId);

$isListing = fn($p) => in_array($p['category'], ['found_item', 'lost_and_found'], true);
$state = function (array $p) use ($isListing): array {
    if ($p['is_removed'])                    return ['removed', 'Deleted by staff', 'tone-alert'];
    if (!$isListing($p))                     return ['live', 'Posted', 'tone-ok'];
    if ($p['received_recovery_id'])          return ['received', 'Received at the Dispensing Room', 'tone-ok'];
    return match ($p['moderation_status']) {
        'pending'  => ['pending', 'Under review', 'tone-warn'],
        'rejected' => ['rejected', 'Rejected', 'tone-alert'],
        'archived' => ['archived', 'Archived', 'tone-muted'],
        default    => ['live', 'Live in Lost & Found', 'tone-ok'],
    };
};
$counts = ['all' => count($userPosts), 'listing' => 0, 'feed' => 0, 'attention' => 0];
foreach ($userPosts as $p) {
    $counts[$isListing($p) ? 'listing' : 'feed']++;
    if (in_array($state($p)[0], ['rejected', 'removed'], true)) $counts['attention']++;
}
$nReview = count(array_filter($userPosts, fn($p) => $state($p)[0] === 'pending'));
$nLive   = count(array_filter($userPosts, fn($p) => $isListing($p) && $state($p)[0] === 'live'));
$votes   = array_sum(array_map(fn($p) => $isListing($p) ? 0 : (int)$p['upvotes'], $userPosts));

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$when = fn(?string $d) => $d ? date('M j, Y · g:i A', strtotime($d)) : '';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>My Posts | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/my-posts.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">My Posts</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body mp-page">
      <div class="mp-head">
        <div>
          <h2>My Posts</h2>
          <p>Everything you posted, where it stands, and what staff said about it.</p>
        </div>
        <div class="mp-new">
          <a class="mp-btn is-primary" href="lost-thread.php?post=1"><i class="fa-solid fa-camera"></i> I found an item</a>
          <a class="mp-btn" href="forum.php"><i class="fa-regular fa-comment"></i> Write on the Social Feed</a>
        </div>
      </div>

      <div class="mp-stats">
        <div class="mp-stat"><i class="fa-solid fa-box-open is-ok"></i><div><b><?= $nLive ?></b><span>Live in Lost &amp; Found</span></div></div>
        <div class="mp-stat"><i class="fa-solid fa-hourglass-half is-warn"></i><div><b><?= $nReview ?></b><span>Waiting for staff review</span></div></div>
        <div class="mp-stat"><i class="fa-regular fa-comments is-info"></i><div><b><?= $counts['feed'] ?></b><span>Social Feed posts</span></div></div>
        <div class="mp-stat"><i class="fa-solid fa-arrow-up is-ok"></i><div><b><?= $votes ?></b><span>Upvotes received</span></div></div>
      </div>

      <div class="mp-layout">
        <section class="mp-main">
          <div class="seg-tabs mp-tabs" role="tablist">
            <?php foreach (['all' => 'All', 'listing' => 'Lost & Found', 'feed' => 'Social Feed', 'attention' => 'Needs attention'] as $k => $lbl): ?>
              <button type="button" class="seg-tab<?= $k === 'all' ? ' active' : '' ?>" data-kind="<?= $k ?>"><?= $e($lbl) ?> <span class="count<?= $k === 'attention' && $counts[$k] ? ' is-hot' : '' ?>"><?= $counts[$k] ?></span></button>
            <?php endforeach; ?>
          </div>

          <?php if (!$userPosts): ?>
            <div class="mp-empty"><i class="fa-regular fa-pen-to-square"></i><h3>No posts yet</h3><p>Found something? Post it in Lost &amp; Found. Looking for something? Ask on the Social Feed.</p></div>
          <?php endif; ?>

          <div class="mp-list">
          <?php foreach ($userPosts as $p):
            [$st, $stLabel, $tone] = $state($p);
            $listing = $isListing($p);
            $kind = $listing ? 'listing' : 'feed';
            $attention = in_array($st, ['rejected', 'removed'], true);
            $thumb = $listing ? listing_photo_url($p['image1']) : ''; ?>
            <article class="mp-row<?= $attention ? ' is-attention' : '' ?>" data-kind="<?= $kind ?>" data-attention="<?= $attention ? 1 : 0 ?>">
              <?php if ($thumb): ?>
                <button type="button" class="mp-thumb" onclick="spotitOpenImage(this.querySelector('img').src)" aria-label="Open photo"><img src="<?= $e($thumb) ?>" alt="" loading="lazy" onerror="this.parentElement.classList.add('is-broken')"></button>
              <?php else: ?>
                <div class="mp-icon <?= $listing ? 'is-listing' : 'is-feed' ?>"><i class="fa-solid <?= $listing ? 'fa-hand-holding-heart' : 'fa-comment' ?>"></i></div>
              <?php endif; ?>
              <div class="mp-body">
                <div class="mp-top">
                  <span class="mp-kind"><?= $listing ? 'Lost &amp; Found' : 'Social Feed' ?></span>
                  <span class="status-pill <?= $tone ?>"><span class="dot"></span><?= $e($stLabel) ?></span>
                </div>
                <?php if ($listing): ?><h3><?= $e($p['title']) ?></h3><?php endif; ?>
                <p class="mp-text"><?= $e(mb_strimwidth($p['content'], 0, 260, '…')) ?></p>

                <?php if ($st === 'rejected' && $p['moderation_note']): ?>
                  <div class="mp-note is-alert"><i class="fa-solid fa-circle-exclamation"></i> <span><b>Rejected:</b> <?= $e($p['moderation_note']) ?> — fix it and send it again.</span></div>
                <?php elseif ($st === 'removed'): ?>
                  <div class="mp-note is-alert"><i class="fa-solid fa-ban"></i> <span><b>Deleted due to:</b> <?= $e($p['moderation_note']) ?></span></div>
                <?php elseif ($st === 'pending'): ?>
                  <div class="mp-note"><i class="fa-solid fa-hourglass-half"></i> <span>Staff will check it soon. You'll get a notification when it is approved or needs changes.</span></div>
                <?php elseif ($st === 'received'): ?>
                  <div class="mp-note is-ok"><i class="fa-solid fa-circle-check"></i> <span>Thank you! The item is at the Dispensing Room, where its owner can claim it.</span></div>
                <?php elseif ($st === 'archived' && $p['moderation_note']): ?>
                  <div class="mp-note"><i class="fa-solid fa-folder-closed"></i> <span>Archived: <?= $e($p['moderation_note']) ?></span></div>
                <?php endif; ?>

                <ul class="mp-meta">
                  <li><i class="fa-regular fa-clock"></i> <?= $e($when($p['created_at'])) ?></li>
                  <?php if ($listing && $p['item_location']): ?><li><i class="fa-solid fa-door-open"></i> <?= $e($p['item_location']) ?><?= $p['item_floor'] ? ' · ' . $e($p['item_floor']) : '' ?></li><?php endif; ?>
                  <?php if ($listing && $p['dropoff_at'] && !$p['at_dispensing'] && in_array($st, ['pending', 'live'], true)): ?><li><i class="fa-solid fa-person-walking-luggage"></i> Drop-off <?= $e($when($p['dropoff_at'])) ?></li><?php endif; ?>
                  <?php if (!$listing): ?><li><i class="fa-solid fa-arrow-up"></i> <?= (int)$p['upvotes'] ?> · <i class="fa-solid fa-arrow-down"></i> <?= (int)$p['downvotes'] ?></li>
                    <li><i class="fa-regular fa-comment"></i> <?= (int)$p['comment_count'] ?> comment<?= $p['comment_count'] == 1 ? '' : 's' ?></li><?php endif; ?>
                </ul>
              </div>
              <div class="mp-actions">
                <?php if (!$listing && $st === 'live'): ?>
                  <a class="mp-btn sm" href="forum.php?post=<?= (int)$p['post_id'] ?>"><i class="fa-regular fa-eye"></i> View</a>
                <?php elseif ($listing && $st === 'live'): ?>
                  <a class="mp-btn sm" href="lost-thread.php?tab=listings"><i class="fa-regular fa-eye"></i> View</a>
                <?php endif; ?>
                <?php if ($listing && in_array($st, ['pending', 'rejected'], true)): ?>
                  <a class="mp-btn sm is-primary" href="lost-thread.php?edit=<?= (int)$p['post_id'] ?>"><i class="fa-solid fa-pen"></i> <?= $st === 'rejected' ? 'Fix &amp; resend' : 'Edit' ?></a>
                <?php endif; ?>
                <?php if (!$p['is_removed'] && $st !== 'received'): ?>
                  <button class="mp-btn sm is-danger" onclick="deletePost(<?= (int)$p['post_id'] ?>)"><i class="fa-regular fa-trash-can"></i> Delete</button>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
          </div>
          <div class="mp-empty" id="mpNone" hidden><i class="fa-solid fa-filter"></i><h3>Nothing here</h3><p>No posts in this group.</p></div>
        </section>

        <aside class="mp-side">
          <div class="mp-card">
            <h4><i class="fa-solid fa-hand-holding"></i> My claims</h4>
            <?php if (!$claims): ?>
              <p class="mp-muted">You have not claimed any item.</p>
            <?php else: foreach (array_slice($claims, 0, 5) as $c): ?>
              <div class="mp-claim">
                <span><?= $e($c['item_type'] ?: 'Item') ?></span>
                <span class="status-pill <?= ['claimed' => 'tone-ok', 'verified' => 'tone-ok', 'pending' => 'tone-warn', 'rejected' => 'tone-alert'][$c['status']] ?? 'tone-muted' ?>"><?= $e(['claimed' => 'Collected', 'verified' => 'Approved', 'pending' => 'In review', 'rejected' => 'Rejected', 'archived' => 'Archived'][$c['status']] ?? $c['status']) ?></span>
              </div>
            <?php endforeach; endif; ?>
            <a class="mp-link" href="my-claims.php">All my claims <i class="fa-solid fa-chevron-right"></i></a>
          </div>
          <div class="mp-card">
            <h4><i class="fa-solid fa-lightbulb"></i> Good posts</h4>
            <ul class="mp-tips">
              <li>Lost &amp; Found: a clear photo, the exact room and the time you saw it.</li>
              <li>Pick a drop-off time you can keep — the owner may wait for it.</li>
              <li>Never post the owner's ID number, phone or address.</li>
              <li>Lost something? Ask on the Social Feed; if someone found it, it appears in Lost &amp; Found.</li>
            </ul>
          </div>
        </aside>
      </div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/pages/my-posts.js') ?>"></script>
</body>
</html>
