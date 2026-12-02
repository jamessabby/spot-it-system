<?php
/**
 * S.P.O.T.-IT — Claiming Station (Dispensing Room)
 * pages/claiming-station.php · styles: assets/css/pages/claiming-station.css
 *                              · script: assets/js/pages/claiming-station.js
 *
 * Admin / staff only (students get the "authorized personnel only" page from
 * partials/guard.php).
 *
 *   Claim requests   Pending review -> Approved -> handed over, plus Rejected and an
 *                    automatic Archive; tabs are views over claims.status
 *                    (lf_claim_tab_where()). Approve: auth/approve_claim.php,
 *                    Reject: auth/reject_claim.php.
 *   Hand over        one pop-up: check the ID and description, take the photo of the
 *                    owner holding the item, complete (auth/complete_claim.php is the
 *                    only thing that ever marks a claim "claimed").
 *   Hand-ins         recorded on the Surrender Log (one form, one place).
 * No SQL here: services/lostfound/db.php.
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'claiming';
$user_role   = $_SESSION['user_role'] ?? 'admin';
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$tabs = [
    'pending'  => 'Pending review',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'archive'  => 'Archive',
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'pending';
$tabCounts = lf_claim_tab_counts($lfPdo);
$rows      = lf_claims_for_tab($lfPdo, $tab);
$doneToday = count(lf_claims_completed_today($lfPdo));

$statusPill = [
    'pending'  => ['Pending review', 'warn'],
    'verified' => ['Approved', 'info'],
    'rejected' => ['Rejected', 'alert'],
    'claimed'  => ['Claimed', 'ok'],
    'archived' => ['Archived', 'muted'],
];
$empty = [
    'pending'  => 'No claims waiting for review.',
    'approved' => 'No approved claims waiting for their owner.',
    'rejected' => 'No claims rejected in the last ' . LF_REJECTED_ARCHIVE_DAYS . ' days.',
    'archive'  => 'Nothing archived yet. Claimed items and older rejections move here by themselves.',
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Claiming Station | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/claiming-station.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">Claiming Station</span><span class="topbar-sub">Dispensing Room</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body cs-page">
      <div class="pg-bar">
        <p>Review claims, then hand items over to their owners with a photo. Items people hand in are recorded on the Surrender Log.</p>
        <div class="pg-actions"><a class="btn btn-sm" href="surrender-log.php?new=1"><i class="fa-solid fa-inbox"></i> Record a hand-in</a></div>
      </div>
      <dl class="cs-stats" aria-label="Today at the Dispensing Room">
        <div class="<?= $tabCounts['pending'] ? 'is-warn' : '' ?>"><dt>Waiting for review</dt><dd><?= (int)$tabCounts['pending'] ?></dd></div>
        <div><dt>Approved · owner not here yet</dt><dd><?= (int)$tabCounts['approved'] ?></dd></div>
        <div><dt>Claimed today</dt><dd><?= $doneToday ?></dd></div>
      </dl>

      <section class="cs-panel" id="claimsPanel" aria-labelledby="csTitle">
        <h2 class="cs-title" id="csTitle">Claim requests</h2>
        <nav class="cs-tabs" aria-label="Claim status">
          <?php foreach ($tabs as $k => $lbl): ?>
            <a class="cs-tab<?= $tab === $k ? ' active' : '' ?>" href="?tab=<?= $k ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= $lbl ?> <span class="count"><?= (int)$tabCounts[$k] ?></span></a>
          <?php endforeach; ?>
        </nav>

        <?php if (!$rows): ?>
          <p class="cs-empty"><i class="fa-solid fa-inbox"></i> <?= $e($empty[$tab]) ?></p>
        <?php else: ?>
        <ul class="cs-list">
          <?php foreach ($rows as $r):
            [$pl, $tone] = $statusPill[$r['status']] ?? [ucfirst((string)$r['status']), 'muted'];
            $item = $r['item_type'] ?: ($r['item_desc'] ?: 'Item');
            $when = $r['claimed_at'] ?: ($r['archived_at'] ?: $r['submitted_at']);
            $snap = $r['snapshot_path'] ? ms_snapshot_info($r['snapshot_path']) : ['exists' => false];
            $data = $e(json_encode([
                'id' => (int)$r['claim_id'], 'name' => $r['claimant_name'], 'idNo' => $r['university_id'],
                'item' => $item, 'room' => $r['room_id'] ?? '', 'contact' => $r['contact'] ?? '',
                'desc' => $r['claim_desc'] ?? '', 'photo' => $snap['exists'] ? $snap['url'] : '',
            ]));
            $open = in_array($tab, ['pending', 'approved'], true); ?>
          <li class="cs-row<?= $open ? '' : ' is-closed' ?>" data-claim="<?= $data ?>">
            <div class="cs-who"><b><?= $e($r['claimant_name']) ?></b><code><?= $e($r['university_id']) ?></code></div>
            <div class="cs-what"><b><?= $e($item) ?></b><small><?= $r['room_id'] ? 'Found in ' . $e($r['room_id']) : 'Handed in' ?></small></div>
            <div class="cs-desc"><?= $r['claim_desc'] ? '“' . $e($r['claim_desc']) . '”' : '<span class="muted">No description</span>' ?></div>
            <div class="cs-when">
              <?php if (!$open): ?><span class="cs-pill tone-<?= $tone ?>"><span class="dot"></span><?= $e($pl) ?></span><?php endif; ?>
              <time datetime="<?= $e($when) ?>"><?= $e(date('M j, g:i A', strtotime($when))) ?></time>
            </div>
            <?php if ($open): ?>
            <div class="cs-acts">
              <?php if ($tab === 'pending'): ?>
                <button type="button" class="btn btn-sm" data-act="approve"><i class="fa-solid fa-check"></i> Approve</button>
              <?php endif; ?>
              <button type="button" class="btn btn-sm<?= $tab === 'approved' ? ' btn-primary' : '' ?>" data-act="handover"><i class="fa-solid fa-hand-holding"></i> Hand over</button>
              <button type="button" class="btn btn-sm cs-reject" data-act="reject" title="Reject"><i class="fa-solid fa-xmark"></i><span class="visually-hidden"> Reject</span></button>
            </div>
            <form class="cs-reject-form" hidden>
              <input type="text" class="form-control" name="reason" maxlength="300" required placeholder="Reason shown to the student"/>
              <button type="submit" class="btn btn-sm cs-reject-go">Reject claim</button>
              <button type="button" class="btn btn-sm" data-act="cancel">Go back</button>
            </form>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </section>
      <p class="cs-note"><i class="fa-solid fa-circle-info"></i> Approving does not hand the item over. The owner comes to the Dispensing Room, shows their ID, and you hand it over with a photo.</p>
    </div>
  </div>
</div>

<?php /* Hand over: one pop-up, filled from the claim row. */ ?>
<div class="modal-overlay" id="handoffModal" onclick="if(event.target===this)closeHandoff()">
  <div class="modal-box cs-hand">
    <div class="modal-head"><div class="modal-title" id="hoTitle">Hand over</div><div class="modal-close" onclick="closeHandoff()"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <div class="cs-hand-top">
        <div class="cs-hand-photo" id="hoItemPhoto"><i class="fa-regular fa-image"></i></div>
        <dl class="cs-facts">
          <div><dt>Owner</dt><dd id="hoName">—</dd></div>
          <div><dt>University ID</dt><dd id="hoId" class="mono">—</dd></div>
          <div><dt>Contact</dt><dd id="hoContact">—</dd></div>
          <div><dt>Found in</dt><dd id="hoRoom">—</dd></div>
          <div class="wide"><dt>Their description</dt><dd id="hoDesc">—</dd></div>
        </dl>
      </div>

      <fieldset class="cs-checks">
        <legend>Before handing it over</legend>
        <label><input type="checkbox" id="hoChkId"/> Their university ID matches the one above</label>
        <label><input type="checkbox" id="hoChkDesc"/> Their description matches the item</label>
      </fieldset>

      <div class="cs-cam-label">Photo of the owner holding the item</div>
      <div class="cs-cam" id="hoCam">
        <video id="hoVideo" autoplay playsinline muted hidden></video>
        <canvas id="hoCanvas" hidden></canvas>
        <div class="cs-cam-off" id="hoCamOff"><i class="fa-solid fa-camera"></i><span>Camera off</span></div>
      </div>
      <div class="cs-cam-btns">
        <button type="button" class="btn btn-sm" id="hoCamStart" onclick="hoStartCam()"><i class="fa-solid fa-video"></i> Start camera</button>
        <button type="button" class="btn btn-sm btn-primary" id="hoCamShot" onclick="hoCapture()" hidden><i class="fa-solid fa-camera"></i> Take photo</button>
        <button type="button" class="btn btn-sm" id="hoCamRetake" onclick="hoRetake()" hidden><i class="fa-solid fa-rotate-right"></i> Retake</button>
      </div>

      <label class="form-label cs-note-label" for="hoNote">Note <span class="muted">(optional)</span></label>
      <textarea class="form-control" id="hoNote" rows="2" maxlength="500" placeholder="e.g. Owner described the sticker on the lid"></textarea>

      <div class="modal-actions">
        <button type="button" class="modal-btn dismiss" onclick="closeHandoff()">Go back</button>
        <button type="button" class="modal-btn recover" id="hoDone" onclick="hoComplete()" disabled><i class="fa-solid fa-circle-check"></i> Mark as claimed</button>
      </div>
      <p class="cs-hand-hint" id="hoHint">Tick both checks and take the photo to finish.</p>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/pages/claiming-station.js') ?>"></script>
</body>
</html>
