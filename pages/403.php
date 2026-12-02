<?php
/**
 * S.P.O.T.-IT — Authorized personnel only
 * pages/403.php   ·   styles: assets/css/pages/not-found.css (same card as the 404 page)
 *
 * Shown by spotit_require_admin() (pages/partials/guard.php) when a signed-in
 * student opens an admin / staff page such as the Claiming Station. The URL
 * stays the one they asked for; the response is a real 403.
 */
require_once __DIR__ . '/../config/env.php';

http_response_code(403);
header('Cache-Control: no-store');

// Site root as seen by the browser (/spotit locally, '' at a domain root).
$fbRoot = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/pages/403.php'))), '/');
$fbHome = empty($_SESSION['user_id']) ? 'index.php'
        : (in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true) ? 'dashboard-admin.php' : 'dashboard-student.php');
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex" />
  <base href="<?= htmlspecialchars($fbRoot . '/pages/', ENT_QUOTES) ?>" />
  <title>Authorized personnel only | S.P.O.T.-IT</title>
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
  <section class="nf-card" aria-labelledby="fbTitle">
    <div class="nf-view" aria-hidden="true">
      <span class="nf-cam"><i class="fa-solid fa-lock"></i> RESTRICTED AREA</span>
      <div class="nf-zone">
        <span class="nf-zone-tag">staff &middot; ONLY</span>
        <span class="nf-code">403</span>
      </div>
    </div>

    <h1 id="fbTitle" class="nf-title">Authorized personnel only</h1>
    <p class="nf-text">
      This page is for lab staff and administrators. Your account does not have access to it.
      <strong>Return to your dashboard?</strong>
    </p>

    <div class="nf-actions">
      <a href="<?= $fbHome ?>" class="nf-btn nf-btn-solid"><i class="fa-solid fa-gauge"></i> Return to dashboard</a>
      <button type="button" class="nf-btn" onclick="history.length > 1 ? history.back() : (location.href = '<?= $fbHome ?>')">
        <i class="fa-solid fa-arrow-left"></i> Go back
      </button>
    </div>
  </section>
</main>
</body>
</html>
