<?php
/**
 * S.P.O.T.-IT — Login Page
 * pages/login.php
 *
 * MICROSERVICES: This page has zero SQL. All auth goes through auth/ handlers.
 */
require_once __DIR__ . '/../config/env.php';

// Already logged in? redirect by role
if (!empty($_SESSION['user_id'])) {
    $role = $_SESSION['user_role'] ?? 'student';
    $dest = match($role) {
        'admin'  => 'dashboard-admin.php',
        'staff'  => 'dashboard-staff.php',
        default  => 'dashboard-student.php',
    };
    header("Location: {$dest}"); exit();
}

// Flash error from handler redirect
$flash_error = $_GET['error'] ?? '';
// Which Microsoft account was refused (set by auth/microsoft_callback.php, shown once).
$rejectedEmail = (string)($_SESSION['ms_rejected_email'] ?? '');
unset($_SESSION['ms_rejected_email']);
$flash_msg   = match($flash_error) {
    'invalid_domain'    => $rejectedEmail !== ''
        ? "You signed in to Microsoft as {$rejectedEmail}. Only @dlsud.edu.ph accounts are allowed. Choose your DLSU-D account and try again."
        : 'Only @dlsud.edu.ph accounts are allowed.',
    'oauth_network'     => 'Could not reach Microsoft to finish signing you in (slow or interrupted connection). Please try again.',
    'oauth_expired'     => 'That Microsoft sign-in took too long or was started in another tab. Please click "Sign in with Microsoft" again.',
    'oauth_failed'      => 'Microsoft login failed. Please try again.',
    'account_inactive'  => 'Your account is inactive. Contact an administrator.',
    'account_banned'    => 'This account has been suspended by an administrator.',
    'account_archived'  => 'This account is archived. Contact the lab administrator to restore it.',
    'unauthorized'      => 'You do not have permission to access that page.',
    default             => '',
};
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sign In | S.P.O.T.-IT</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css" />
  <link rel="stylesheet" href="<?= spotit_asset('css/layout/public-nav.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/login.css') ?>" />
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>" />
  <link rel="stylesheet" href="<?= spotit_asset('css/components/onboarding.css') ?>" />
  <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/auth.css') ?>"/>
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body data-skeleton="none">
<?php $pub_nav_active = 'login'; include __DIR__ . '/partials/public-nav.php'; ?>
<script src="<?= spotit_asset('js/skeleton.js') ?>"></script>

<main class="au-split">

  <?php /* ══════════ FORM SIDE ══════════ */ ?>
  <section class="au-form-side">
    <div class="au-dots"></div>
    <span class="au-orb au-orb-1"></span><span class="au-orb au-orb-2"></span>
    <span class="au-corner au-corner-tr"></span><span class="au-corner au-corner-bl"></span>

    <div class="au-card">
      <div class="au-badge"><span class="au-badge-dot"></span> DLSU-D secure portal</div>
      <h1 class="au-title">Welcome back!</h1>
      <p class="au-sub">Sign in with your DLSU-D account to continue.</p>

      <?php if ($flash_msg): ?>
      <div class="domain-warning show" style="margin-bottom:1rem;">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= htmlspecialchars($flash_msg) ?></span>
      </div>
      <?php endif; ?>

      <?php /* PRIMARY: Microsoft OAuth (CLAUDE.md §2 rule 3) */ ?>
      <a href="../auth/microsoft_login.php" class="btn-microsoft">
        <div class="ms-logo"><span></span><span></span><span></span><span></span></div>
        <div class="ms-meta">
          <span class="ms-main">Continue with Microsoft</span>
          <span class="ms-sub">@dlsud.edu.ph accounts only</span>
        </div>
      </a>

      <div class="au-divider">or sign in with email</div>

      <div class="domain-warning" id="domainWarning">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span>Only <strong>@dlsud.edu.ph</strong> addresses are accepted.</span>
      </div>

      <div class="cooldown-banner" id="cooldownBanner">
        <i class="fa-solid fa-clock cooldown-icon"></i>
        <div>
          <div class="cooldown-title" id="cooldownTitle">Too many attempts</div>
          <div class="cooldown-sub" id="cooldownSub">Please wait before trying again.</div>
          <div class="cooldown-timer" id="cooldownTimer"></div>
        </div>
      </div>

      <div class="attempt-dots" id="attemptDots" style="display:none;">
        <?php for($i=1;$i<=5;$i++): ?>
        <div class="attempt-dot" id="dot<?= $i ?>"></div>
        <?php endfor; ?>
      </div>

      <form id="loginForm" novalidate>
        <input type="hidden" name="csrf_token" id="csrfToken" value="<?= htmlspecialchars(spotit_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />

        <div class="au-field">
          <label for="email">Email address</label>
          <input type="email" id="email" name="email" class="au-input"
                 placeholder="yourname@dlsud.edu.ph" autocomplete="email"
                 oninput="onEmailInput(this)" />
          <div class="field-error" id="emailError">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span id="emailErrorMsg">Enter your @dlsud.edu.ph email.</span>
          </div>
        </div>

        <div class="au-field">
          <div class="au-field-meta">
            <label for="password">Password</label>
            <a href="forgot-password.php" class="au-forgot">Forgot password?</a>
          </div>
          <div class="au-input-wrap">
            <input type="password" id="password" name="password" class="au-input"
                   placeholder="Enter your password" autocomplete="current-password"
                   oninput="updateSubmit()" />
            <button type="button" class="au-eye" onclick="togglePw()" aria-label="Show/hide password">
              <i class="fa-regular fa-eye" id="pwEye"></i>
            </button>
          </div>
          <div class="field-error" id="pwError">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span>Password is required.</span>
          </div>
        </div>

        <label class="au-remember">
          <input type="checkbox" id="rememberMe" name="remember" /> Remember me
        </label>

        <?php /* Shown only after login is refused for an unconfirmed address. */ ?>
        <div id="resendVerifyBox" style="display:none;margin-bottom:1rem;padding:12px 14px;
             border:1px solid rgba(183,121,31,.35);background:rgba(183,121,31,.07);
             border-radius:10px;font-size:.8rem;line-height:1.6;color:var(--text-muted);">
          <i class="fa-solid fa-envelope-circle-check" style="color:#b7791f;"></i>
          Your email address is not confirmed yet.
          <button type="button" id="resendVerifyBtn" onclick="resendVerification()"
                  style="background:none;border:none;padding:0;margin-left:2px;
                         color:var(--green-main);font-weight:700;cursor:pointer;font-size:.8rem;">
            Resend confirmation
          </button>
        </div>

        <div class="cf-turnstile" data-sitekey="<?= htmlspecialchars(CF_TURNSTILE_SITE_KEY, ENT_QUOTES, 'UTF-8') ?>" data-theme="light"></div>

        <button type="submit" class="au-btn" id="submitBtn" disabled>
          <span class="btn-label">Sign in</span>
          <div class="btn-spinner"></div>
        </button>
      </form>

      <p class="au-cta">Don't have an account? <a href="signup.php">Sign up</a></p>
    </div>
  </section>

  <?php /* ══════════ PHOTO SIDE ══════════ */ ?>
  <aside class="au-photo-side" aria-hidden="true">
    <img src="../assets/images/backgrounds/auth-lab.jpg" alt="" onerror="this.style.display='none'">
    <div class="au-caption">
      <div class="au-caption-tag">De La Salle University &ndash; Dasmari&ntilde;as</div>
      <h3>Every lab item,<br>accounted for.</h3>
      <p>CCTV item monitoring and lost &amp; found for CEAT laboratories.</p>
    </div>
    <div class="au-watermark"><img src="../assets/images/brand/logo-mark.png" alt=""></div>
  </aside>
</main>

<?php include __DIR__ . '/partials/public-footer.php'; ?>

<?php /* Toast container */ ?>
<div class="toast-stack" id="toastStack"></div>

<script>
/* ── Constants ── */
const ALLOWED_DOMAIN = '@dlsud.edu.ph';
const MAX_ATTEMPTS   = 5;
const WARN_AT        = 3;

/* ── State ── */
let failedAttempts = 0;
let cooldownActive = false;
let cooldownSecs   = 0;
let cooldownTimer  = null;


/* ── Live clock ── */
function tick() {
  const el = document.getElementById('liveTime');
  if (el) el.textContent = new Date().toLocaleTimeString('en-GB', { hour12: false, timeZone: 'Asia/Manila' });
}
setInterval(tick, 1000); tick();

/* ── Email domain check ── */
function onEmailInput(input) {
  const val = input.value.trim().toLowerCase();
  const warning = document.getElementById('domainWarning');
  input.classList.remove('invalid');
  document.getElementById('emailError').classList.remove('show');
  warning.classList.remove('show');
  // Warn only once a full domain has been typed and it is not DLSU-D's.
  const domain = val.includes('@') ? val.split('@').slice(1).join('@') : '';
  if (domain && domain.includes('.') && !ALLOWED_DOMAIN.startsWith('@' + domain)) {
    warning.classList.add('show'); input.classList.add('invalid');
  }
  updateSubmit();
}

function isValidEmail(email) {
  return email.toLowerCase().endsWith(ALLOWED_DOMAIN) && email.includes('@');
}

/* Set when login is refused for an unconfirmed address, so the resend button
   targets the address that was actually rejected. */
let pendingVerifyEmail = '';

async function resendVerification() {
  const btn = document.getElementById('resendVerifyBtn');
  btn.disabled = true;
  btn.textContent = 'Sending...';
  try {
    const fd = new FormData();
    fd.append('csrf_token', document.getElementById('csrfToken').value);
    fd.append('email', pendingVerifyEmail);
    const res  = await fetch('../auth/resend_verification.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data && data.csrf_invalid) {
      showToast('error', data.message || 'Session expired. Reloading...');
      setTimeout(() => window.location.reload(), 1600);
      return;
    }
    /* Deliberately uniform: the endpoint says the same thing whether the
       address exists, is already confirmed, or was throttled. */
    showToast('success', (data && data.message) || 'If that address needs confirming, a new link is on its way.');
  } catch (e) {
    showToast('error', 'Network error. Please try again.');
  }
  btn.disabled = false;
  btn.textContent = 'Resend confirmation';
}

/* ── Cloudflare Turnstile ── */
function resetCaptcha() {
  if (window.turnstile) {
    try { turnstile.reset(); } catch (e) {}
  }
}
function refreshCaptcha() {
  resetCaptcha();
}

/* ── Submit button state ── */
function updateSubmit() {
  const email = document.getElementById('email').value.trim();
  const pw    = document.getElementById('password').value;
  const btn   = document.getElementById('submitBtn');
  btn.disabled = !(isValidEmail(email) && pw.length >= 1 && !cooldownActive);
}

document.getElementById('email').addEventListener('input', updateSubmit);
document.getElementById('password').addEventListener('input', updateSubmit);

/* ── Attempt dots ── */
function updateDots() {
  const wrap = document.getElementById('attemptDots');
  if (failedAttempts > 0) wrap.style.display = 'flex';
  for (let i = 1; i <= MAX_ATTEMPTS; i++) {
    const d = document.getElementById('dot' + i);
    d.className = 'attempt-dot';
    if (i <= failedAttempts) d.classList.add(failedAttempts >= WARN_AT ? 'used' : 'warn');
  }
}

/* ── Cooldown ── */
function startCooldown(seconds, isLockout = false) {
  cooldownActive = true; cooldownSecs = seconds;
  const banner = document.getElementById('cooldownBanner');
  const title  = document.getElementById('cooldownTitle');
  const sub    = document.getElementById('cooldownSub');
  const timerEl= document.getElementById('cooldownTimer');

  banner.classList.remove('lockout');
  if (isLockout) { banner.classList.add('lockout'); title.textContent = 'Account Temporarily Locked'; }
  else { title.textContent = 'Too Many Attempts'; }
  sub.textContent = 'Please wait before trying again.';
  banner.classList.add('show');
  updateSubmit();

  clearInterval(cooldownTimer);
  cooldownTimer = setInterval(() => {
    cooldownSecs--;
    const m = String(Math.floor(cooldownSecs / 60)).padStart(2,'0');
    const s = String(cooldownSecs % 60).padStart(2,'0');
    timerEl.textContent = `Wait ${m}:${s}`;
    if (cooldownSecs <= 0) {
      clearInterval(cooldownTimer);
      cooldownActive = false;
      banner.classList.remove('show','lockout');
      timerEl.textContent = '';
      resetCaptcha();
      if (isLockout) { failedAttempts = 0; updateDots(); }
      updateSubmit();
    }
  }, 1000);
  const m = String(Math.floor(seconds/60)).padStart(2,'0');
  const s = String(seconds%60).padStart(2,'0');
  timerEl.textContent = `Wait ${m}:${s}`;
}

/* ── Form submit ── */
document.getElementById('loginForm').addEventListener('submit', async function(e) {
  e.preventDefault();
  if (cooldownActive) return;

  const email = document.getElementById('email').value.trim();
  const pw    = document.getElementById('password').value;
  const btn   = document.getElementById('submitBtn');

  // Clear previous errors
  document.getElementById('emailError').classList.remove('show');
  document.getElementById('pwError').classList.remove('show');
  document.getElementById('email').classList.remove('invalid');
  document.getElementById('password').classList.remove('invalid');

  let valid = true;
  if (!isValidEmail(email)) {
    document.getElementById('email').classList.add('invalid');
    document.getElementById('emailErrorMsg').textContent = email.includes('@')
      ? 'Only @dlsud.edu.ph addresses are accepted.'
      : 'Enter your @dlsud.edu.ph email address.';
    document.getElementById('emailError').classList.add('show');
    valid = false;
  }
  if (!pw) {
    document.getElementById('password').classList.add('invalid');
    document.getElementById('pwError').classList.add('show');
    valid = false;
  }
  if (!valid) return;

  const turnstileResponse = document.querySelector('[name="cf-turnstile-response"]')?.value;
  if (!turnstileResponse) {
    showToast('error', 'Please complete the Cloudflare security verification.');
    return;
  }

  btn.classList.add('loading'); btn.disabled = true;

  try {
    const fd = new FormData(this);
    const res = await fetch('../auth/login_handler.php', { method: 'POST', body: fd });
    const data = await res.json();

    btn.classList.remove('loading');

    if (data.success) {
      showToast('success', 'Signed in successfully. Redirecting…');
      setTimeout(() => { window.location.href = data.redirect || 'dashboard-admin.php'; }, 900);
    } else {
      /* A rejected CSRF token or a failed Turnstile check is not a failed
         CREDENTIAL attempt - counting it would burn the user's 5 tries and
         eventually lock an account whose password was never even submitted.
         The server rejects both before it looks at the password. */
      if (data.csrf_invalid) {
        showToast('error', data.message || 'Your session expired. Reloading…');
        setTimeout(() => window.location.reload(), 1600);
        return;
      }
      if (data.captcha_failed) {
        resetCaptcha();
        btn.disabled = false;
        showToast('error', data.message || 'Security check failed. Please verify again.');
        return;
      }

      /* Correct password, unconfirmed address. Not a failed credential attempt
         either - they proved they know the password, so counting it toward the
         lockout would punish the one case we are certain is legitimate. */
      if (data.unverified) {
        resetCaptcha();
        pendingVerifyEmail = data.email || document.getElementById('email').value.trim();
        document.getElementById('resendVerifyBox').style.display = '';
        showToast('error', data.message || 'Please confirm your email address first.');
        return;
      }

      failedAttempts++;
      updateDots();
      resetCaptcha();
      btn.disabled = true;

      if (data.locked) {
        const secs = data.seconds_left || 300;
        startCooldown(secs, secs >= 60);
        showToast('error', secs >= 60
          ? `Account locked for ${Math.ceil(secs/60)} min after ${MAX_ATTEMPTS} failed attempts.`
          : `Too many attempts. Wait ${secs}s.`
        );
      } else {
        const left = MAX_ATTEMPTS - failedAttempts;
        showToast('error', data.message || `Incorrect credentials. ${left} attempt(s) left.`);
        if (failedAttempts >= WARN_AT) startCooldown(30);
        else updateSubmit();
      }
    }
  } catch (err) {
    btn.classList.remove('loading'); btn.disabled = false;
    showToast('error', 'Network error. Please try again.');
  }
});

/* ── Password toggle ── */
function togglePw() {
  const inp = document.getElementById('password');
  const ico = document.getElementById('pwEye');
  if (inp.type === 'password') { inp.type = 'text'; ico.className = 'fa-regular fa-eye-slash'; }
  else { inp.type = 'password'; ico.className = 'fa-regular fa-eye'; }
}

/* ── Toast ── */
function showToast(type, msg) {
  const stack = document.getElementById('toastStack');
  const t = document.createElement('div');
  t.className = `spotit-toast t-${type}`;
  const icon = type === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check';
  t.innerHTML = `<i class="fa-solid ${icon} t-icon"></i><div class="t-text">${msg}</div>`;
  stack.appendChild(t);
  setTimeout(() => t.remove(), 4500);
}

/* ── Arrival banners ──
   Signup and the verification link both redirect here with a flag, and until
   now the page ignored all of them - so a user who had just confirmed their
   email landed on a plain login form with no confirmation that anything had
   happened. */
(function () {
  const q = new URLSearchParams(window.location.search);

  if (q.get('verified') === '1') {
    showToast('success', 'Email confirmed. You can sign in now.');
  } else if (q.get('registered') === '1') {
    if (q.get('mail_failed') === '1') {
      showToast('error', 'Account created, but the confirmation email could not be sent. Sign in to resend it.');
    } else {
      showToast('success', 'Account created. Check your DLSU-D email for the confirmation link.');
    }
  } else if (q.get('closed') === '1') {
    showToast('success', 'Your account is closed. An admin can reopen it if you change your mind.');
  } else if (q.get('error') === 'login_required') {
    showToast('error', 'Please sign in to continue.');
  }

  /* Strip the flags so a refresh does not replay the toast. */
  if (q.toString() !== '' && window.history.replaceState) {
    window.history.replaceState({}, '', window.location.pathname);
  }
})();
</script>
</body>
</html>
