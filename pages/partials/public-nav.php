<?php
/**
 * S.P.O.T.-IT — Public top navigation (landing, sign in, sign up, forgot password)
 * pages/partials/public-nav.php   ·   styles: assets/css/layout/public-nav.css
 *
 * One bar for every page a visitor sees before signing in, so moving between
 * them never changes the frame around the content. Always opaque: the old
 * landing nav was transparent and section text slid underneath it on scroll.
 *
 * Optional input: $pub_nav_active = 'home' | 'login' | 'signup'
 */
$pubActive  = $pub_nav_active ?? 'home';
$pubLogged  = !empty($_SESSION['user_id']);
$pubHome    = 'index.php';
$pubIsAdmin = in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true);
?>
<nav class="pub-nav" id="pubNav">
  <a href="<?= $pubHome ?>" class="pub-brand" aria-label="S.P.O.T.-IT home">
    <img class="pub-logo pub-logo-img" src="../assets/images/brand/logo-mark.png" alt="" width="40" height="40">
    <span class="pub-brand-text">
      <span class="pub-name">S.P.O.T.-IT</span>
      <span class="pub-sub">DLSU-D CEAT</span>
    </span>
  </a>

  <div class="pub-links" id="pubLinks">
    <a href="<?= $pubHome ?>#features">Features</a>
    <a href="<?= $pubHome ?>#how">How it works</a>
    <a href="<?= $pubHome ?>#about">About</a>
  </div>

  <div class="pub-actions">
    <?php if ($pubLogged): ?>
      <a href="<?= $pubIsAdmin ? 'dashboard-admin.php' : 'dashboard-student.php' ?>" class="pub-btn pub-btn-solid">Open dashboard</a>
    <?php else: ?>
      <a href="login.php"  class="pub-btn<?= $pubActive === 'login'  ? ' is-current' : '' ?>">Sign in</a>
      <a href="signup.php" class="pub-btn pub-btn-solid<?= $pubActive === 'signup' ? ' is-current' : '' ?>">Create account</a>
    <?php endif; ?>
  </div>

  <button type="button" class="pub-burger" aria-label="Menu" aria-expanded="false"
          onclick="var n=document.getElementById('pubNav');n.classList.toggle('open');this.setAttribute('aria-expanded',n.classList.contains('open'))">
    <i class="fa-solid fa-bars"></i>
  </button>
</nav>
