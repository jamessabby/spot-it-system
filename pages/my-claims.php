<?php
/**
 * S.P.O.T.-IT — My Claims (students)
 * pages/my-claims.php
 *
 * Two kinds of claim, each with its own progress line:
 *   1. Dispensing Room items (lostfound db `claims`):
 *        submitted → approved by staff → collected (photo at handoff)
 *   2. Student listings (community db `listing_handoffs`, migration 12):
 *        requested → accepted by the poster → both confirm at the Dispensing Room
 *      Shown from both sides: requests you sent, and requests on your listings.
 * Actions go to auth/listing_handoff.php. No SQL here.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/../services/community/db.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();
$active_page = 'claims';
$me = (int)$_SESSION['user_id'];

$claims   = lf_user_claims($lfPdo, $me);
$handoffs = cm_user_handoffs($communityPdo, $me);
$sent     = array_values(array_filter($handoffs, fn($h) => (int)$h['requester_id'] === $me));
$received = array_values(array_filter($handoffs, fn($h) => (int)$h['poster_id'] === $me));

$e  = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dt = fn($v) => $v ? date('M j, Y · g:i A', strtotime($v)) : '';

/** Progress line: [label, state] with state done | now | off | bad */
function mc_steps(array $steps): string {
    $h = '<ol class="mc-steps">';
    foreach ($steps as [$label, $state]) $h .= '<li class="is-' . $state . '"><span></span>' . htmlspecialchars($label) . '</li>';
    return $h . '</ol>';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>My Claims | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/community.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/my-claims.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">My Claims</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body">
      <div class="comm-header">
        <div class="comm-header-left">
          <h2>My Claims</h2>
          <p>Everything you are claiming or handing over. Every pick-up and handover happens at the Dispensing Room.</p>
        </div>
      </div>

      <div class="forum-layout">
        <div class="mc-main">

          <?php /* ── Student listings: requests on MY listings (need my answer first) ── */ ?>
          <?php if ($received): ?>
          <section class="mc-section">
            <h3><i class="fa-solid fa-inbox"></i> Responses to your listings</h3>
            <?php foreach ($received as $h):
              $st = $h['status']; $mineDone = (bool)$h['poster_confirmed_at']; $theirsDone = (bool)$h['requester_confirmed_at']; ?>
            <article class="mc-card">
              <div class="mc-card-top">
                <div>
                  <div class="mc-title"><?= $e($h['title']) ?></div>
                  <div class="mc-sub"><strong><?= $e($h['requester_name']) ?></strong>
                    <?= $h['category'] === 'found_item' ? 'says this is theirs' : 'says they found it' ?> · <?= $e($dt($h['created_at'])) ?></div>
                </div>
                <span class="mc-pill is-<?= $st ?>"><?= ucfirst($st) ?></span>
              </div>
              <blockquote class="mc-msg"><?= nl2br($e($h['message'])) ?></blockquote>
              <?= mc_steps([
                    ['Request received', 'done'],
                    [$st === 'declined' ? 'You declined' : 'You accepted', $st === 'requested' ? 'now' : ($st === 'declined' ? 'bad' : (in_array($st, ['accepted','completed'], true) ? 'done' : 'off'))],
                    ['Both confirm at the Dispensing Room', $st === 'completed' ? 'done' : ($st === 'accepted' ? 'now' : 'off')],
                  ]) ?>
              <div class="mc-actions">
                <?php if ($st === 'requested'): ?>
                  <button class="btn btn-primary btn-sm" onclick="handoff('accept',<?= (int)$h['id'] ?>)"><i class="fa-solid fa-check"></i> Accept</button>
                  <button class="btn btn-sm" onclick="handoff('decline',<?= (int)$h['id'] ?>)"><i class="fa-solid fa-xmark"></i> Decline</button>
                <?php elseif ($st === 'accepted'): ?>
                  <span class="mc-who"><i class="fa-solid fa-location-dot"></i> Meet <?= $e($h['requester_name']) ?> at the Dispensing Room.
                    <?= $theirsDone ? 'They already confirmed.' : '' ?></span>
                  <?php if (!$mineDone): ?>
                  <button class="btn btn-primary btn-sm" onclick="handoff('confirm',<?= (int)$h['id'] ?>)"><i class="fa-solid fa-handshake"></i> <?= $h['category'] === 'found_item' ? 'I handed it over' : 'I got my item back' ?></button>
                  <?php else: ?><span class="mc-wait"><i class="fa-regular fa-clock"></i> Waiting for <?= $e($h['requester_name']) ?> to confirm</span><?php endif; ?>
                  <button class="btn btn-sm" onclick="handoff('cancel',<?= (int)$h['id'] ?>)">Cancel</button>
                <?php endif; ?>
              </div>
            </article>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>

          <?php /* ── Student listings: requests I sent ── */ ?>
          <?php if ($sent): ?>
          <section class="mc-section">
            <h3><i class="fa-solid fa-paper-plane"></i> Your requests on student listings</h3>
            <?php foreach ($sent as $h):
              $st = $h['status']; $mineDone = (bool)$h['requester_confirmed_at']; $theirsDone = (bool)$h['poster_confirmed_at']; ?>
            <article class="mc-card">
              <div class="mc-card-top">
                <div>
                  <div class="mc-title"><?= $e($h['title']) ?></div>
                  <div class="mc-sub">Posted by <strong><?= $e($h['poster_name']) ?></strong><?= $h['item_location'] ? ' · ' . $e($h['item_location']) : '' ?> · sent <?= $e($dt($h['created_at'])) ?></div>
                </div>
                <span class="mc-pill is-<?= $st ?>"><?= ucfirst($st) ?></span>
              </div>
              <?= mc_steps([
                    ['Request sent', 'done'],
                    [$st === 'declined' ? 'Poster declined' : 'Poster accepts', $st === 'requested' ? 'now' : ($st === 'declined' ? 'bad' : (in_array($st, ['accepted','completed'], true) ? 'done' : 'off'))],
                    ['Both confirm at the Dispensing Room', $st === 'completed' ? 'done' : ($st === 'accepted' ? 'now' : 'off')],
                  ]) ?>
              <div class="mc-actions">
                <?php if ($st === 'requested'): ?>
                  <span class="mc-wait"><i class="fa-regular fa-clock"></i> Waiting for <?= $e($h['poster_name']) ?> to answer</span>
                  <button class="btn btn-sm" onclick="handoff('cancel',<?= (int)$h['id'] ?>)">Withdraw</button>
                <?php elseif ($st === 'accepted'): ?>
                  <span class="mc-who"><i class="fa-solid fa-location-dot"></i> Meet <?= $e($h['poster_name']) ?> at the Dispensing Room.
                    <?= $theirsDone ? 'They already confirmed.' : '' ?></span>
                  <?php if (!$mineDone): ?>
                  <button class="btn btn-primary btn-sm" onclick="handoff('confirm',<?= (int)$h['id'] ?>)"><i class="fa-solid fa-handshake"></i> <?= $h['category'] === 'found_item' ? 'I received my item' : 'I handed it over' ?></button>
                  <?php else: ?><span class="mc-wait"><i class="fa-regular fa-clock"></i> Waiting for <?= $e($h['poster_name']) ?> to confirm</span><?php endif; ?>
                  <button class="btn btn-sm" onclick="handoff('cancel',<?= (int)$h['id'] ?>)">Cancel</button>
                <?php endif; ?>
              </div>
            </article>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>

          <?php /* ── Dispensing Room items ── */ ?>
          <section class="mc-section">
            <h3><i class="fa-solid fa-building-flag"></i> Items at the Dispensing Room</h3>
            <?php if (!$claims): ?>
              <div class="mc-empty"><i class="fa-solid fa-receipt"></i><p>You have not claimed anything yet.</p>
                <a class="btn btn-primary btn-sm" href="lost-thread.php"><i class="fa-solid fa-box-open"></i> Browse Lost &amp; Found</a></div>
            <?php endif; ?>
            <?php foreach ($claims as $c):
              $st = $c['status'];
              $label = ['pending' => 'Under review', 'verified' => 'Approved — ready for pick-up', 'claimed' => 'Collected',
                        'rejected' => 'Not approved', 'archived' => 'Archived'][$st] ?? ucfirst($st); ?>
            <article class="mc-card">
              <div class="mc-card-top">
                <div>
                  <div class="mc-title"><?= $e($c['item_type'] ?: 'Item') ?></div>
                  <div class="mc-sub">Found in <?= $e($c['room_id'] ?: '—') ?> · claimed <?= $e($dt($c['submitted_at'])) ?></div>
                </div>
                <span class="mc-pill is-<?= $st ?>"><?= $e($label) ?></span>
              </div>
              <?= mc_steps([
                    ['Claim submitted', 'done'],
                    [$st === 'rejected' ? 'Not approved by staff' : 'Approved by staff', $st === 'pending' ? 'now' : ($st === 'rejected' ? 'bad' : 'done')],
                    ['Collected at the Dispensing Room', in_array($st, ['claimed', 'archived'], true) ? 'done' : ($st === 'verified' ? 'now' : 'off')],
                  ]) ?>
              <?php if ($st === 'verified'): ?>
                <div class="mc-actions"><span class="mc-who"><i class="fa-solid fa-id-card"></i> Bring your student ID to the Dispensing Room. A photo is taken when you collect it.</span></div>
              <?php elseif ($st === 'claimed' && $c['claimed_at']): ?>
                <div class="mc-actions"><span class="mc-wait"><i class="fa-solid fa-circle-check"></i> Collected <?= $e($dt($c['claimed_at'])) ?></span></div>
              <?php endif; ?>
            </article>
            <?php endforeach; ?>
          </section>
        </div>

        <aside class="forum-sidebar">
          <div class="comm-sidebar-card">
            <div class="card-head"><div class="card-title"><i class="fa-solid fa-handshake"></i> Student-to-student handoffs</div></div>
            <ol class="mc-howto">
              <li><span>1</span><div>On someone's listing, tap <em>This is mine</em> or <em>I found this</em> and describe the item.</div></li>
              <li><span>2</span><div>The poster accepts if it matches.</div></li>
              <li><span>3</span><div>Meet at the <em>Dispensing Room</em>.</div></li>
              <li><span>4</span><div>Both of you confirm here. The listing then closes.</div></li>
            </ol>
          </div>
          <a class="comm-sidebar-card mc-side-link" href="lost-thread.php?tab=listings">
            <i class="fa-solid fa-people-group"></i>
            <div><strong>Student listings</strong><span>Lost and found posts from other students</span></div>
            <i class="fa-solid fa-chevron-right"></i>
          </a>
        </aside>
      </div>
    </div>
  </div>
</div>
<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
async function handoff(action, id) {
  const ask = { decline: 'Decline this request?', cancel: 'Cancel this handoff?' }[action];
  if (ask && !confirm(ask)) return;
  const fd = new FormData();
  fd.append('action', action); fd.append('id', id); fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/listing_handoff.php', { method: 'POST', body: fd });
  if (r && r.success) { showToast('success', r.message); setTimeout(() => location.reload(), 900); }
  else showToast('error', (r && r.message) || 'Something went wrong. Please try again.');
}
</script>
</body>
</html>
