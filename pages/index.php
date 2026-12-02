<?php
/**
 * S.P.O.T.-IT — Landing page
 * pages/index.php · styles: assets/css/pages/index.css · script: assets/js/pages/landing.js
 * Hero (copy + 3D camera drawn by landing.js), features, how it works, about, shared footer.
 * Section icons: SVG files in assets/images/icons/landing/ (monitoring, alerts, dashboard,
 * claiming, capture, detect, alert, return). A missing file shows no icon.
 */
require_once __DIR__ . '/../config/env.php';   // starts the session the nav reads
$already_logged_in = !empty($_SESSION['user_id'] ?? null);
$cb = '?v=' . time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>S.P.O.T.-IT | IoT Lab Monitoring System | DLSU-D CEAT</title>
  <meta name="description" content="S.P.O.T.-IT uses CCTV-based computer vision to continuously monitor laboratory equipment in CEAT rooms."/>
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/variables.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/layout/public-nav.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/index.css') ?>"/>
  <?php /* Three.js for 3D WebGL Camera Rendering */ ?>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="lp">

<?php /* FIXED FULLSCREEN CANVAS FOR 60FPS CAMERA GLIDING */ ?>
<div class="lp-camera-overlay">
  <canvas id="cctvCanvas"></canvas>
</div>

<?php $pub_nav_active = 'home'; include __DIR__ . '/partials/public-nav.php'; ?>

<?php /* Floating camera on/off (remembered in localStorage: spotit_lp_cam) */ ?>
<button type="button" class="lp-cam-toggle" id="lpCamToggle" aria-pressed="true" title="Show or hide the floating camera">
  <i class="fa-solid fa-video"></i><span>Camera on</span>
</button>

<?php /* ══════════════════ HERO ══════════════════ */ ?>
<section class="lp-hero" id="top">
  <div class="lp-hero-grid">
    <div class="lp-hero-copy">
      <div class="lp-hero-eyebrow"><span class="lp-rec"></span> CCTV item monitoring &middot; CEAT laboratories</div>
      <h1 class="lp-hero-title">Every lab item,<br/><span>accounted for.</span></h1>
      <p class="lp-hero-desc">
        S.P.O.T.-IT watches registered zones in CEAT laboratory rooms through CCTV,
        flags items that go missing with snapshot evidence, and helps owners claim
        what was recovered.
      </p>
      <div class="lp-hero-ctas">
        <a href="<?= $already_logged_in ? 'dashboard-admin.php' : 'login.php' ?>" class="lp-cta-primary"><i class="fa-solid fa-arrow-right-to-bracket"></i> <?= $already_logged_in ? 'Open dashboard' : 'Sign in' ?></a>
        <a href="#how" class="lp-cta-secondary">How it works <i class="fa-solid fa-arrow-down"></i></a>
      </div>
      <p class="lp-hero-note">Students: sign in with your DLSU-D Microsoft account to browse and claim recovered items.</p>
    </div>
    <?php /* Right column is left empty on purpose: the WebGL camera is drawn here. */ ?>
    <div class="lp-hero-stage" aria-hidden="true"></div>
  </div>

  <div class="lp-specs">
    <div class="lp-spec"><h4>2K camera feed</h4><p>Tapo TC65, 2304&times;1296</p></div>
    <div class="lp-spec"><h4>Zones, not identities</h4><p>Is the item still in its spot?</p></div>
    <div class="lp-spec"><h4>OpenCV first</h4><p>MobileNetV2 only as a second check</p></div>
    <div class="lp-spec"><h4>Claims on record</h4><p>ID check and photo at handoff</p></div>
  </div>
</section>

<?php
/* Icons are SVG files uploaded to assets/images/icons/landing/ (names below).
   A missing file shows no icon at all, never a stand-in. */
$lpIcon = function (string $name): string {
    $rel = "assets/images/icons/landing/{$name}.svg";
    return is_file(__DIR__ . '/../' . $rel)
        ? '<img class="lp-icon" src="' . spotit_asset(substr($rel, 7)) . '" alt="" width="40" height="40"/>'
        : '';
};
?>

<?php /* ══════════════════ FEATURES ══════════════════ */ ?>
<section class="lp-section lp-band-white" id="features">
  <div class="lp-container lp-container-wide">
    <div class="lp-badge reveal">What it does</div>
    <h2 class="lp-heading reveal">Four parts, one system</h2>
    <p class="lp-subtext reveal">Every monitored room uses the same four parts, from the camera on the wall to the claim at the Dispensing Room.</p>
    <ol class="lp-feature-list">
      <li class="lp-feature reveal">
        <span class="lp-feature-num">01</span>
        <span class="lp-feature-icon"><?= $lpIcon('monitoring') ?></span>
        <div class="lp-feature-body">
          <h3>Item monitoring</h3>
          <p>Each camera watches the zones drawn around the lab's equipment: keyboards, monitors, PC units and instruments. When an item leaves its zone and stays gone, the room is flagged with a snapshot.</p>
          <span class="lp-feature-meta">OpenCV checks every zone &middot; MobileNetV2 double-checks only the zones that changed</span>
        </div>
      </li>
      <li class="lp-feature reveal">
        <span class="lp-feature-num">02</span>
        <span class="lp-feature-icon"><?= $lpIcon('alerts') ?></span>
        <div class="lp-feature-body">
          <h3>Alerts that escalate</h3>
          <p>A missing item shows on the dashboard right away. Still missing after 30 minutes, it is marked potentially lost; after an hour, confirmed missing.</p>
          <span class="lp-feature-meta">Missing &middot; 30 min potentially lost &middot; 60 min confirmed</span>
        </div>
      </li>
      <li class="lp-feature reveal">
        <span class="lp-feature-num">03</span>
        <span class="lp-feature-icon"><?= $lpIcon('dashboard') ?></span>
        <div class="lp-feature-body">
          <h3>One dashboard</h3>
          <p>Live room cameras, alerts, the event log and records in one place for lab staff. Students see Lost &amp; Found and their own claims.</p>
          <span class="lp-feature-meta">Admin and student accounts</span>
        </div>
      </li>
      <li class="lp-feature reveal">
        <span class="lp-feature-num">04</span>
        <span class="lp-feature-icon"><?= $lpIcon('claiming') ?></span>
        <div class="lp-feature-body">
          <h3>Claiming at the Dispensing Room</h3>
          <p>Found items wait at the Dispensing Room. The owner shows their university ID, staff check the description, and a photo is taken at handoff, so every return is on record.</p>
          <span class="lp-feature-meta">ID check &middot; description check &middot; handoff photo</span>
        </div>
      </li>
    </ol>
  </div>
</section>

<?php /* ══════════════════ HOW IT WORKS ══════════════════ */ ?>
<section class="lp-section lp-band-green" id="how">
  <div class="lp-container lp-container-wide">
    <div class="lp-badge reveal">How it works</div>
    <h2 class="lp-heading reveal">From the camera to the owner</h2>
    <ol class="lp-steps-line">
      <li class="lp-step-item reveal">
        <span class="lp-step-dot">1</span>
        <span class="lp-step-icon"><?= $lpIcon('capture') ?></span>
        <h4>Capture</h4>
        <p>A Tapo TC65 camera streams the room in 2K to the detector on the lab PC.</p>
      </li>
      <li class="lp-step-item reveal">
        <span class="lp-step-dot">2</span>
        <span class="lp-step-icon"><?= $lpIcon('detect') ?></span>
        <h4>Detect</h4>
        <p>OpenCV compares every zone with its reference photo. MobileNetV2 looks only at the zones that changed.</p>
      </li>
      <li class="lp-step-item reveal">
        <span class="lp-step-dot">3</span>
        <span class="lp-step-icon"><?= $lpIcon('alert') ?></span>
        <h4>Alert</h4>
        <p>A confirmed absence is logged with snapshot evidence and lab staff are notified.</p>
      </li>
      <li class="lp-step-item reveal">
        <span class="lp-step-dot">4</span>
        <span class="lp-step-icon"><?= $lpIcon('return') ?></span>
        <h4>Return</h4>
        <p>Items left behind go to the Dispensing Room, where owners claim them.</p>
      </li>
    </ol>
  </div>
</section>

<?php /* ══════════════════ ABOUT ══════════════════ */ ?>
<section class="lp-section lp-band-dark" id="about">
  <div class="lp-container lp-container-wide lp-about">
    <div class="lp-about-main reveal">
      <div class="lp-badge">About</div>
      <h2 class="lp-heading">A BS Computer Engineering thesis at DLSU-D</h2>
      <p class="lp-subtext">Lab staff check equipment by hand after each class. S.P.O.T.-IT keeps that check running all day through the room cameras, and keeps a record of what went missing and what was returned.</p>
      <dl class="lp-about-facts">
        <div><dt>Student researchers</dt><dd>Ryan Robert C. Diosana &middot; Yiannis L. Pedrozo &middot; James Jacob E. Sabio</dd></div>
        <div><dt>Built with</dt><dd>Python and OpenCV &middot; PHP and MySQL &middot; Tapo TC65 cameras</dd></div>
      </dl>
    </div>
    <div class="lp-about-side reveal">
      <h3>Lab staff and students</h3>
      <p>Sign in with your DLSU-D Microsoft account to see the rooms, alerts and Lost &amp; Found.</p>
      <a href="<?= $already_logged_in ? 'dashboard-admin.php' : 'login.php' ?>" class="lp-cta-light"><i class="fa-brands fa-microsoft"></i> <?= $already_logged_in ? 'Open dashboard' : 'Sign in with Microsoft' ?></a>
      <small>@dlsud.edu.ph accounts only</small>
    </div>
  </div>
</section>

<?php include __DIR__ . '/partials/public-footer.php'; ?>
</div>

<script src="../assets/js/pages/landing.js<?= $cb ?>"></script>
</body>
</html>
