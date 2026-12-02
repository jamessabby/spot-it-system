<?php
/**
 * S.P.O.T.-IT — Social Feed
 * pages/forum.php   (URL kept from the old "Community Forum")
 *
 * Deep link from notifications: forum.php?post=<id> shows that one post with
 * its comments open. Admin: forum.php?tab=reported.
 *
 * No SQL here: services/community/db.php, auth/feed_helpers.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../auth/feed_helpers.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();

$active_page = 'forum';
$user_role   = $_SESSION['user_role'] ?? 'student';
$isAdmin     = in_array($user_role, ['admin', 'staff'], true);
$me          = (int)($_SESSION['user_id'] ?? 0);
$uname       = $_SESSION['user_name'] ?? 'User';

$tab    = ($_GET['tab'] ?? '') === 'reported' && $isAdmin ? 'reported' : 'feed';
$onePost = (int)($_GET['post'] ?? 0);

// Posting rules: shown on the first visit after signing in. The flag lives in the
// session, so a refresh hides the panel and the next sign-in shows it again.
$showRules = $tab === 'feed' && !$onePost && empty($_SESSION['sf_rules_seen']);
if ($showRules) $_SESSION['sf_rules_seen'] = 1;

$posts = []; $singleState = null; $reports = [];
if ($tab === 'reported') {
    $reports = cm_open_reports($communityPdo);
} elseif ($onePost) {
    $p = cm_feed_post($communityPdo, $onePost, $me);
    if (!$p) $singleState = 'missing';
    elseif ($p['is_removed'] || $p['moderation_status'] !== 'approved') $singleState = 'removed';
    else $posts = [$p];
} else {
    $posts = cm_feed_posts($communityPdo, $me, 20);
}
$posts         = feed_decorate($posts, $monitorPdo);
$announcements = $tab === 'feed' && !$onePost ? cm_latest_announcements($communityPdo, 3) : [];
$reportCount   = $isAdmin ? cm_open_report_count($communityPdo) : 0;

$boot = [
    'me' => $me, 'name' => $uname, 'admin' => $isAdmin, 'single' => $onePost ?: 0,
    'posts' => $posts, 'more' => !$onePost && count($posts) === 20,
];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$initial = fn(string $n) => mb_strtoupper(mb_substr(trim($n) ?: '?', 0, 1));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Social Feed | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/community.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/social-feed.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Social Feed</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body sf-page">
      <div class="sf-layout">
      <main class="sf-main">

        <div class="sf-head">
          <div>
            <p>Ask if anyone saw your item, where to claim something, or share what you noticed. Posts appear right away.</p>
          </div>
          <?php if ($isAdmin): ?>
          <div class="seg-tabs sf-tabs" role="tablist">
            <a class="seg-tab<?= $tab === 'feed' ? ' active' : '' ?>" href="forum.php"><i class="fa-solid fa-newspaper"></i> Feed</a>
            <a class="seg-tab<?= $tab === 'reported' ? ' active' : '' ?>" href="forum.php?tab=reported"><i class="fa-solid fa-flag"></i> Reported
              <span class="count<?= $reportCount ? ' is-hot' : '' ?>"><?= $reportCount ?></span></a>
          </div>
          <?php endif; ?>
        </div>

      <?php if ($showRules): ?>
        <section class="sf-rules" id="sfRules" aria-label="Posting rules">
          <button type="button" class="sf-rules-x" onclick="document.getElementById('sfRules').remove()" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
          <h3>Before you post</h3>
          <div class="sf-rules-cols">
            <div>
              <h4>Posting rules</h4>
              <ul>
                <li>Keep it about lost, found and claimed items, and life in the CEAT labs.</li>
                <li>Be respectful. No insults, harassment or spam.</li>
                <li>Do not post anyone's ID number, phone number or other personal details.</li>
                <li>Found something? Post it in <a href="lost-thread.php">Lost &amp; Found</a> with a photo instead, so its owner can claim it.</li>
              </ul>
            </div>
            <div>
              <h4>How the feed works</h4>
              <ul>
                <li>Your post appears at once. Newest posts are on top.</li>
                <li>Vote posts up or down and reply in the comments. Everything updates by itself.</li>
                <li>A <b>Lost item</b> post names the last room you left it in, so staff can check that room.</li>
                <li>Use <b>Report</b> on a post that breaks the rules. Staff review every report.</li>
              </ul>
            </div>
          </div>
          <p class="sf-rules-foot">Shown once each time you sign in.</p>
        </section>
      <?php endif; ?>

      <?php if ($tab === 'reported'): ?>
        <?php /* ── Admin: reported posts ── */ ?>
        <p class="sf-note"><i class="fa-solid fa-circle-info"></i> Reported posts stay visible until you act. <b>Take down</b> hides the post and tells its author why; <b>Dismiss</b> keeps it (false report).</p>
        <?php if (!$reports): ?>
          <div class="sf-empty"><i class="fa-solid fa-shield-halved"></i><h3>No reported posts</h3><p>When someone reports a post, it shows up here for review.</p></div>
        <?php endif; ?>
        <?php foreach ($reports as $r): ?>
        <article class="sf-card sf-report" id="rep-<?= (int)$r['id'] ?>">
          <header class="sf-card-head">
            <div class="sf-avatar<?= $r['role'] !== 'student' ? ' is-staff' : '' ?>"><?= $e($initial($r['author'])) ?></div>
            <div class="sf-who">
              <strong><?= $e($r['author']) ?></strong>
              <span><?= $e(date('M j, Y · g:i A', strtotime($r['created_at']))) ?> · ▲ <?= (int)$r['upvotes'] ?> ▼ <?= (int)$r['downvotes'] ?> · <?= (int)$r['comments'] ?> comments</span>
            </div>
            <span class="sf-flag-count"><i class="fa-solid fa-flag"></i> <?= (int)$r['report_count'] ?> report<?= $r['report_count'] == 1 ? '' : 's' ?></span>
          </header>
          <div class="sf-text"><?= nl2br($e($r['content'])) ?></div>
          <ul class="sf-reasons">
            <?php foreach ($r['reports'] as $rp): ?>
            <li><b><?= $e(['spam' => 'Spam', 'harassment' => 'Harassment', 'false_info' => 'False information', 'inappropriate' => 'Inappropriate', 'personal_info' => 'Personal information', 'other' => 'Other'][$rp['reason']] ?? $rp['reason']) ?></b>
              <?php if ($rp['details']): ?> — “<?= $e($rp['details']) ?>”<?php endif; ?>
              <span>· <?= $e($rp['reporter_name']) ?>, <?= $e(date('M j, g:i A', strtotime($rp['created_at']))) ?></span></li>
            <?php endforeach; ?>
          </ul>
          <footer class="sf-rep-actions">
            <a class="sf-btn" href="forum.php?post=<?= (int)$r['id'] ?>"><i class="fa-regular fa-eye"></i> Open post</a>
            <button class="sf-btn" onclick="SF.dismissReports(<?= (int)$r['id'] ?>)"><i class="fa-solid fa-check"></i> Dismiss reports</button>
            <button class="sf-btn is-danger" onclick="SF.openTakedown(<?= (int)$r['id'] ?>)"><i class="fa-solid fa-ban"></i> Take down</button>
          </footer>
        </article>
        <?php endforeach; ?>

      <?php else: ?>
        <?php if ($onePost): ?>
          <a class="sf-back" href="forum.php"><i class="fa-solid fa-arrow-left"></i> Back to the feed</a>
          <?php if ($singleState): ?>
          <div class="sf-empty"><i class="fa-solid fa-<?= $singleState === 'removed' ? 'ban' : 'circle-question' ?>"></i>
            <h3><?= $singleState === 'removed' ? 'This post is no longer available' : 'Post not found' ?></h3>
            <p><?= $singleState === 'removed' ? 'It was deleted by its author or taken down by an admin.' : 'The link may be wrong or the post was deleted.' ?></p></div>
          <?php endif; ?>
        <?php else: ?>
          <?php /* Composer */ ?>
          <section class="sf-card sf-compose" aria-label="Write a post">
            <div class="sf-avatar is-me"><?= $e($initial($uname)) ?></div>
            <div class="sf-compose-main">
              <textarea id="sfComposer" rows="2" maxlength="3000"
                        placeholder="What's on your mind, <?= $e(explode(' ', trim($uname))[0]) ?>? Ask if anyone saw your item, or share something you noticed…"></textarea>
              <div class="sf-compose-bar">
                <div class="sf-kind" role="radiogroup" aria-label="Post type">
                  <label><input type="radio" name="sfKind" value="general" checked><span><i class="fa-regular fa-comment"></i> General</span></label>
                  <label><input type="radio" name="sfKind" value="question"><span><i class="fa-regular fa-circle-question"></i> Question</span></label>
                  <label><input type="radio" name="sfKind" value="lost_item"><span><i class="fa-solid fa-magnifying-glass-location"></i> Lost item</span></label>
                </div>
                <span class="sf-counter" id="sfCounter">0 / 3000</span>
                <button class="sf-post-btn" id="sfPostBtn" onclick="SF.submitPost()" disabled><i class="fa-solid fa-paper-plane"></i> Post</button>
              </div>
              <?php /* Lost item: the last room it was left in (MLB / MLH codes), or "I don't remember". */ ?>
              <div class="sf-lost" id="sfLostRow" hidden>
                <label for="sfRoom">Last room you left it in</label>
                <input id="sfRoom" list="sfRoomCodes" maxlength="10" placeholder="e.g. MLB101" autocomplete="off" autocapitalize="characters"/>
                <datalist id="sfRoomCodes">
                  <?php foreach (ms_camera_setup_rooms($monitorPdo) as $rm): ?><option value="<?= $e($rm['room_id']) ?>"><?= $e($rm['room_name']) ?></option><?php endforeach; ?>
                </datalist>
                <label class="sf-lost-unknown"><input type="checkbox" id="sfRoomUnknown"/><span class="sf-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span> I don't remember</label>
              </div>
              <p class="sf-compose-hint"><i class="fa-solid fa-box-open"></i> Found an item? <a href="lost-thread.php?post=1">Post it in Lost &amp; Found</a> with a photo so its owner can claim it.</p>
            </div>
          </section>

          <?php if ($announcements): ?>
          <section class="sf-ann" aria-label="Latest announcements">
            <div class="sf-ann-head"><span><i class="fa-solid fa-bullhorn"></i> Announcements</span><a href="announcements.php">See all</a></div>
            <?php foreach ($announcements as $an): ?>
              <a class="sf-ann-row" href="announcements.php#ann-<?= (int)$an['id'] ?>">
                <?php if ($an['pinned']): ?><i class="fa-solid fa-thumbtack" title="Pinned"></i><?php endif; ?>
                <span><?= $e($an['title']) ?></span><time><?= $e(date('M j', strtotime($an['created_at']))) ?></time></a>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>

          <div class="sf-toolbar">
            <div class="seg-tabs sf-scope" role="tablist" aria-label="Show">
              <button type="button" class="seg-tab active" data-scope="all">All posts</button>
              <button type="button" class="seg-tab" data-scope="mine">My posts</button>
            </div>
            <span class="sf-live" title="Votes and comments update by themselves"><span class="dot"></span> Live</span>
          </div>
          <button class="sf-newer" id="sfNewer" hidden onclick="SF.showNewer()"><i class="fa-solid fa-arrow-up"></i> <span></span></button>
        <?php endif; ?>

        <div id="sfFeed" class="sf-feed" aria-live="polite"></div>
        <div class="sf-empty" id="sfEmpty" hidden><i class="fa-regular fa-comments"></i><h3>Nothing here yet</h3><p>Be the first to post something.</p></div>
        <button class="sf-more" id="sfMore" hidden onclick="SF.loadMore()">Load more posts</button>
      <?php endif; ?>
      </main>

      <aside class="sf-side">
        <?php /* Who has S.P.O.T.-IT open right now; updates by itself (auth/presence.php). */ ?>
        <section class="sf-online" aria-label="Online now">
          <h4><span class="sf-online-dot" aria-hidden="true"></span> Online now <span class="sf-online-n" id="sfOnlineN"></span></h4>
          <ul class="sf-online-list" id="sfOnline"><li class="sf-online-empty">Loading…</li></ul>
          <p class="sf-online-note" id="sfOnlineNote">Hide yourself in <a href="settings.php#privacy">Settings &rsaquo; Privacy</a>.</p>
        </section>
        <a class="sf-side-link" href="lost-thread.php"><i class="fa-solid fa-box-open"></i><div><strong>Lost &amp; Found</strong><span>Items at the Dispensing Room and found-item posts</span></div><i class="fa-solid fa-chevron-right"></i></a>
        <a class="sf-side-link" href="my-posts.php"><i class="fa-solid fa-pen-to-square"></i><div><strong>My Posts</strong><span>Your posts and their status</span></div><i class="fa-solid fa-chevron-right"></i></a>
      </aside>
      </div>
    </div>
  </div>
</div>

<?php /* Report a post */ ?>
<div class="modal-overlay" id="sfReportModal" onclick="if(event.target===this)closeModal('sfReportModal')">
  <div class="modal-box sf-modal">
    <div class="modal-head"><div class="modal-title"><i class="fa-regular fa-flag"></i> Report post</div><div class="modal-close" onclick="closeModal('sfReportModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="sf-modal-lead">Why are you reporting this post? Only the admins see your report.</p>
      <div class="sf-reason-list">
        <?php foreach (['spam' => ['fa-bullhorn', 'Spam or advertising'], 'harassment' => ['fa-user-slash', 'Harassment or bullying'],
                        'false_info' => ['fa-circle-exclamation', 'False or misleading information'], 'inappropriate' => ['fa-eye-slash', 'Inappropriate content'],
                        'personal_info' => ['fa-id-card', "Shares someone's personal information"], 'other' => ['fa-ellipsis', 'Something else']] as $k => [$ic, $lbl]): ?>
        <label class="sf-reason"><input type="radio" name="sfReason" value="<?= $k ?>"><span><i class="fa-solid <?= $ic ?>"></i> <?= $e($lbl) ?></span></label>
        <?php endforeach; ?>
      </div>
      <textarea id="sfReportDetails" class="form-control" rows="2" maxlength="500" placeholder="Add details (needed for “Something else”)"></textarea>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('sfReportModal')">Cancel</button>
        <button class="modal-btn recover" onclick="SF.submitReport()"><i class="fa-regular fa-flag"></i> Send report</button>
      </div>
    </div>
  </div>
</div>

<?php if ($isAdmin): ?>
<?php /* Admin: take a post down */ ?>
<div class="modal-overlay" id="sfTakedownModal" onclick="if(event.target===this)closeModal('sfTakedownModal')">
  <div class="modal-box sf-modal">
    <div class="modal-head"><div class="modal-title"><i class="fa-solid fa-ban"></i> Take down post</div><div class="modal-close" onclick="closeModal('sfTakedownModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="sf-modal-lead">The post is hidden from everyone. Its author is notified: “Your post has been deleted due to: <i>reason</i>”.</p>
      <label class="form-label" for="sfTdReason">Reason</label>
      <select id="sfTdReason" class="form-control">
        <option>Spam or advertising</option>
        <option>Harassment or bullying</option>
        <option>False or misleading information</option>
        <option>Inappropriate content</option>
        <option>Shares personal information</option>
        <option>Found item posted in the feed — use Lost &amp; Found</option>
        <option value="">Other (write below)</option>
      </select>
      <textarea id="sfTdNote" class="form-control mt-2" rows="2" maxlength="250" placeholder="Optional details added to the reason"></textarea>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('sfTakedownModal')">Cancel</button>
        <button class="modal-btn sf-danger-btn" onclick="SF.submitTakedown()"><i class="fa-solid fa-ban"></i> Take down</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="toast-stack" id="toastStack"></div>
<script>window.SF_BOOT = <?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/pages/social-feed.js') ?>"></script>
</body>
</html>
