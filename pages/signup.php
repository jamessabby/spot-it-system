<?php
/**
 * S.P.O.T.-IT — Sign Up Page
 * pages/signup.php
 *
 * MICROSERVICES: Zero SQL. All registration goes through auth/signup_handler.php
 */
require_once __DIR__ . '/../config/env.php';
if (!empty($_SESSION['user_id'])) { header('Location: dashboard-admin.php'); exit(); }

// Microsoft pre-fill (set by auth/microsoft_callback.php for a first-time
// DLSU-D sign-in). Read-only here; signup_handler.php re-checks it.
$ms = $_SESSION['ms_prefill'] ?? null;
if ($ms && ($ms['expires'] ?? 0) < time()) { unset($_SESSION['ms_prefill']); $ms = null; }
$h  = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Create Account | S.P.O.T.-IT</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/layout/public-nav.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/login.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
  
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/auth.css') ?>"/>
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body data-skeleton="none">
<?php $pub_nav_active = 'signup'; include __DIR__ . '/partials/public-nav.php'; ?>
<script src="<?= spotit_asset('js/skeleton.js') ?>"></script>

<main class="su-stage">
  <div class="su-stage-bg" aria-hidden="true"></div>

  <div class="su-card">

    <?php /* ══════════ FORM HALF ══════════ */ ?>
    <div class="su-form-half">
      <h1 class="su-title"><?= $ms ? 'Finish setting up' : 'Get started' ?></h1>
      <p class="su-lead">Student accounts only &middot; three quick steps.</p>

      <?php if ($ms): ?>
      <div class="su-ms-banner">
        <div class="ms-logo"><span></span><span></span><span></span><span></span></div>
        <div>
          <strong>Hi, <?= $h(ucfirst(strtolower((string)strtok($ms['full_name'], ' ')))) ?>!</strong>
          Your name and DLSU-D email came from Microsoft. Add your student number and a password to finish.
        </div>
      </div>
      <?php else: ?>
      <a href="../auth/microsoft_login.php" class="btn-microsoft">
        <div class="ms-logo"><span></span><span></span><span></span><span></span></div>
        <div class="ms-meta">
          <span class="ms-main">Continue with Microsoft</span>
          <span class="ms-sub">@dlsud.edu.ph only &middot; fills in your details</span>
        </div>
      </a>
      <div class="su-or">or fill in manually</div>
      <?php endif; ?>

      <ol class="su-steps" aria-label="Sign-up progress">
        <li class="is-on is-current" data-step="0"><span>1</span>Details</li>
        <li data-step="1"><span>2</span>Password</li>
        <li data-step="2"><span>3</span>Confirm</li>
      </ol>

      <div class="error-box" id="errorBox" role="alert"><i class="fa-solid fa-circle-exclamation"></i><p id="errorMsg"></p></div>

      <form id="signupForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $h(spotit_csrf_token()) ?>"/>

        <div class="su-viewport">
          <div class="su-track" id="suTrack">

            <?php /* STEP 1: details */ ?>
            <section class="su-panel" data-panel="0">
              <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name" placeholder="e.g. Maria Santos"
                       autocomplete="name" value="<?= $ms ? $h($ms['full_name']) : '' ?>"/>
                <div class="field-err" id="nameErr">Full name is required.</div>
              </div>
              <div class="field">
                <label for="email">DLSU-D email
                  <?php if ($ms): ?><span class="lock-tag"><i class="fa-solid fa-lock"></i> From Microsoft</span><?php endif; ?>
                </label>
                <input type="email" id="email" name="email" placeholder="yourname@dlsud.edu.ph"
                       autocomplete="email" <?= $ms ? 'value="' . $h($ms['email']) . '" readonly' : '' ?>/>
                <div class="field-err" id="emailErr">Use your @dlsud.edu.ph address.</div>
              </div>
              <div class="field">
                <label for="id_number">Student number</label>
                <input type="text" id="id_number" name="id_number" placeholder="e.g. 202330005"
                       inputmode="numeric" maxlength="9" autocomplete="off"/>
                <div class="field-err" id="idErr">Student number must be exactly 9 digits.</div>
              </div>
              <button type="button" class="btn-submit su-next" data-go="1">Next <i class="fa-solid fa-arrow-right"></i></button>
            </section>

            <?php /* STEP 2: password */ ?>
            <section class="su-panel" data-panel="1" aria-hidden="true">
              <div class="field">
                <label for="password">Password</label>
                <div class="pw-wrap">
                  <input type="password" id="password" name="password" placeholder="Create a password" autocomplete="new-password"/>
                  <button type="button" class="toggle-pw" data-for="password" tabindex="-1" aria-label="Show password"><i class="fa-regular fa-eye"></i></button>
                </div>
                <ul class="pw-rules" id="pwRules">
                  <li data-rule="len"><i class="fa-solid fa-circle"></i>8 characters minimum</li>
                  <li data-rule="upper"><i class="fa-solid fa-circle"></i>One uppercase letter</li>
                  <li data-rule="lower"><i class="fa-solid fa-circle"></i>One lowercase letter</li>
                  <li data-rule="num"><i class="fa-solid fa-circle"></i>One number</li>
                  <li data-rule="special"><i class="fa-solid fa-circle"></i>One special character</li>
                </ul>
              </div>
              <div class="field">
                <label for="confirm_password">Confirm password</label>
                <div class="pw-wrap">
                  <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter your password" autocomplete="new-password"/>
                  <button type="button" class="toggle-pw" data-for="confirm_password" tabindex="-1" aria-label="Show password"><i class="fa-regular fa-eye"></i></button>
                </div>
                <div class="field-err" id="cpwErr">Passwords do not match.</div>
              </div>
              <div class="su-nav">
                <button type="button" class="btn-ghost su-back" data-go="0"><i class="fa-solid fa-arrow-left"></i> Back</button>
                <button type="button" class="btn-submit su-next" data-go="2">Next <i class="fa-solid fa-arrow-right"></i></button>
              </div>
            </section>

            <?php /* STEP 3: confirm */ ?>
            <section class="su-panel" data-panel="2" aria-hidden="true">
              <dl class="su-review">
                <div><dt>Name</dt><dd id="rvName">—</dd></div>
                <div><dt>Email</dt><dd id="rvEmail">—</dd></div>
                <div><dt>Student no.</dt><dd id="rvId">—</dd></div>
                <div><dt>Account</dt><dd>Student</dd></div>
              </dl>
              <div class="cf-turnstile" data-sitekey="<?= $h(CF_TURNSTILE_SITE_KEY) ?>" data-theme="light"></div>
              <div class="terms-row">
                <input type="checkbox" id="acceptTerms"/>
                <label for="acceptTerms">I agree to the <a href="terms.php" target="_blank">Terms of Use</a> and the <a href="privacy-policy.php" target="_blank">Privacy Policy</a>.</label>
              </div>
              <div class="field-err" id="termsErr">Please agree to the Terms of Use to continue.</div>
              <div class="su-nav">
                <button type="button" class="btn-ghost su-back" data-go="1"><i class="fa-solid fa-arrow-left"></i> Back</button>
                <button type="submit" class="btn-submit" id="submitBtn">
                  <span class="btn-label"><i class="fa-solid fa-user-plus"></i> Create account</span>
                  <div class="btn-spinner"></div>
                </button>
              </div>
            </section>

          </div>
        </div>
      </form>

      <p class="su-login">Already have an account? <a href="login.php">Sign in</a></p>
    </div>

    <?php /* ══════════ PHOTO HALF ══════════ */ ?>
    <div class="su-image-half" aria-hidden="true">
      <img class="su-photo" src="../assets/images/backgrounds/auth-lab.jpg" alt="" onerror="this.style.display='none'">
      <div class="su-emblem">
        <img src="../assets/images/brand/logo-mark.png" alt="">
        <div class="su-emblem-shadow"></div>
        <h3>S.P.O.T.-IT</h3>
        <p>Lost something in a CEAT lab? Start here.</p>
      </div>
    </div>

  </div>
</main>

<?php include __DIR__ . '/partials/public-footer.php'; ?>

<div class="toast-stack" id="toastStack"></div>

<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/password-rules.js') ?>"></script>
<script src="<?= spotit_asset('js/pages/signup.js') ?>"></script>
</body>
</html>
