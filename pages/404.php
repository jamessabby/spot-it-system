<?php
/**
 * S.P.O.T.-IT — Page not found
 * pages/404.php   ·   styles: assets/css/pages/not-found.css
 *
 * Reached through the root .htaccess, which rewrites any request for a file
 * that does not exist (outside auth/, assets/, uploads/) to this page. The
 * browser keeps the URL it asked for, so it may be nested anywhere
 * (/spotit/pages/a/b/c): the <base> tag below makes every relative link and
 * stylesheet resolve as if this page sat in pages/, which it does.
 *
 * Where "Return" goes: not signed in -> landing page; signed in -> that
 * account's own dashboard ('staff' counts as admin, CLAUDE.md §2).
 */
require_once __DIR__ . '/../config/env.php';

http_response_code(404);
header('Cache-Control: no-store');

// Site root as seen by the browser: /spotit locally, '' at a domain root.
$nfRoot = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/pages/404.php'))), '/');
$nfBase = $nfRoot . '/pages/';

$nfLogged  = !empty($_SESSION['user_id']);
$nfIsAdmin = in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true);
if ($nfLogged) {
    $nfHome  = $nfIsAdmin ? 'dashboard-admin.php' : 'dashboard-student.php';
    $nfLabel = 'Return to dashboard';
    $nfAsk   = 'Return to your dashboard?';
} else {
    $nfHome  = 'index.php';
    $nfLabel = 'Return to home page';
    $nfAsk   = 'Return to the home page?';
}

// Shown so the user can see what they mistyped; escaped, and cut short.
$nfPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($nfRoot !== '' && str_starts_with($nfPath, $nfRoot)) $nfPath = substr($nfPath, strlen($nfRoot));
if (strlen($nfPath) > 80) $nfPath = substr($nfPath, 0, 77) . '...';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex" />
  <base href="<?= htmlspecialchars($nfBase, ENT_QUOTES) ?>" />
  <title>Page not found | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css" />
  <link rel="stylesheet" href="<?= spotit_asset('css/layout/public-nav.css') ?>" />
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/not-found.css') ?>" />
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<?php include __DIR__ . '/partials/public-nav.php'; ?>

<main class="nf-wrap">
  <section class="nf-card" aria-labelledby="nfTitle">

    <div class="nf-view" aria-hidden="true">
      <span class="nf-cam"><i class="fa-solid fa-video"></i> CAM01 &middot; LIVE</span>
      <div class="nf-zone">
        <span class="nf-zone-tag">page &middot; ABSENT</span>
        <span class="nf-code">404</span>
      </div>
    </div>

    <h1 id="nfTitle" class="nf-title">Page not found</h1>
    <p class="nf-text">
      The page you asked for does not exist or has been moved.
      <strong><?= htmlspecialchars($nfAsk) ?></strong>
    </p>
    <?php if ($nfPath !== ''): ?>
      <p class="nf-path"><i class="fa-solid fa-link"></i> <code><?= htmlspecialchars($nfPath) ?></code></p>
    <?php endif; ?>

    <div class="nf-actions">
      <a href="<?= $nfHome ?>" class="nf-btn nf-btn-solid">
        <i class="fa-solid <?= $nfLogged ? 'fa-gauge' : 'fa-house' ?>"></i> <?= $nfLabel ?>
      </a>
      <button type="button" class="nf-btn" onclick="history.length > 1 ? history.back() : (location.href = '<?= $nfHome ?>')">
        <i class="fa-solid fa-arrow-left"></i> Go back
      </button>
    </div>

  </section>
</main>
</body>
</html>
