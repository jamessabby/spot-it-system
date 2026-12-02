<?php
/**
 * S.P.O.T.-IT — Profile Page
 * pages/profile.php
 * MICROSERVICES: No SQL. Data fetched from auth/get_profile.php via JS.
 */
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();

$active_page = 'profile';
$user_role   = $_SESSION['user_role'] ?? 'student';
$uname       = $_SESSION['user_name']  ?? 'User';
$uemail      = $_SESSION['user_email'] ?? '';
$uid         = $_SESSION['user_id']    ?? 0;
$initials    = strtoupper(substr($uname,0,1).(strpos($uname,' ')!==false?substr($uname,strpos($uname,' ')+1,1):''));
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Profile | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/profile.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/onboarding.css') ?>"/>
  
<link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body data-skeleton="dashboard">
<script src="<?= spotit_asset('js/skeleton.js') ?>"></script>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">My Profile</span><span class="topbar-sub">Account &amp; Identity</span></div>
      <div class="topbar-right">
      </div>
    </div>

    <div class="page-body">
      <div style="display:grid;grid-template-columns:300px 1fr;gap:20px;align-items:start;">

        <?php /* LEFT: Avatar card */ ?>
        <div style="display:flex;flex-direction:column;gap:16px;">
          <div class="card profile-avatar-card">
            <div class="avatar-bg"></div>
            <div class="avatar-content">
              <div class="profile-avatar-wrap">
                <div class="profile-avatar-circle" id="avatarCircle"><?= htmlspecialchars($initials) ?></div>
                <button class="avatar-edit-btn" onclick="document.getElementById('avatarInput').click()" title="Change photo">
                  <i class="fa-solid fa-camera"></i>
                </button>
                <input type="file" id="avatarInput" accept="image/jpeg,image/png,image/webp" style="display:none;" onchange="uploadAvatar(this)"/>
              </div>
              <button type="button" class="pf-photo-remove" id="avatarRemove" onclick="removeAvatar()" hidden><i class="fa-regular fa-trash-can"></i> Remove photo</button>
              <div class="profile-name"><?= htmlspecialchars($uname) ?></div>
              <div class="profile-email"><?= htmlspecialchars($uemail) ?></div>
              <span class="badge <?= $user_role==='admin'?'badge-alert':($user_role==='staff'?'badge-warn':'badge-green') ?>" style="margin-top:6px;">
                <span class="bdot"></span><?= ucfirst($user_role) ?>
              </span>
            </div>
          </div>

          <?php /* Microsoft link status */ ?>
          <div class="card">
            <div class="card-head"><div class="card-title"><i class="fa-brands fa-microsoft" style="color:#0078d4;"></i> Microsoft Account</div></div>
            <div style="padding:14px;">
              <div class="ms-link-status linked">
                <div class="ms-link-icon"><i class="fa-solid fa-circle-check"></i></div>
                <div>
                  <div style="font-size:.86rem;font-weight:600;color:var(--text-primary);">Microsoft sign-in available</div>
                  <div style="font-size:.72rem;color:var(--text-muted);"><?= htmlspecialchars($uemail) ?></div>
                </div>
              </div>
              <div style="font-size:.72rem;color:var(--text-dim);margin-top:10px;line-height:1.5;">
                <strong>Continue with Microsoft</strong> on the sign-in page works for this email, so you can use either it or your S.P.O.T.-IT password.
              </div>
            </div>
          </div>

          <?php /* Quick stats */ ?>
          <div class="card">
            <div class="card-head"><div class="card-title"><i class="fa-solid fa-chart-bar"></i> Activity Summary</div></div>
            <div style="padding:0;">
              <?php
              $stats = [
                ['Claims Submitted','claims_submitted','fa-hand-holding','ok'],
                ['Items Claimed','items_recovered','fa-circle-check','ok'],
                ['Posts Published','posts_published','fa-pen-to-square','info'],
                ['Account Age','account_age','fa-calendar','green'],
              ];
              foreach ($stats as [$label,$key,$icon,$cls]): ?>
              <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;border-bottom:1px solid var(--border);">
                <div class="stat-icon <?= $cls ?>" style="width:32px;height:32px;border-radius:8px;font-size:.76rem;">
                  <i class="fa-solid <?= $icon ?>"></i>
                </div>
                <span style="font-size:.78rem;color:var(--text-muted);flex:1;"><?= $label ?></span>
                <?php /* Filled by loadProfile() from the real auth/get_profile.php — these were hardcoded fake numbers identical for every account. */ ?>
                <span style="font-family:var(--font-display);font-size:.88rem;font-weight:800;color:var(--text-primary);" id="stat-<?= $key ?>">—</span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <?php /* RIGHT: Edit form */ ?>
        <div style="display:flex;flex-direction:column;gap:16px;">

          <?php /* Personal info */ ?>
          <div class="card">
            <div class="card-head">
              <div class="card-title"><i class="fa-solid fa-user"></i> Personal Information</div>
              <button class="btn btn-primary btn-sm" id="saveProfileBtn" onclick="saveProfile()"><i class="fa-solid fa-floppy-disk"></i> Save changes</button>
            </div>
            <div style="padding:20px;">
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
                <div class="form-group">
                  <label class="form-label">Full Name</label>
                  <input type="text" class="form-control" id="pFullName" value="<?= htmlspecialchars($uname) ?>" maxlength="200"/>
                </div>
                <div class="form-group">
                  <label class="form-label">University Email</label>
                  <div style="position:relative;">
                    <input type="email" class="form-control" value="<?= htmlspecialchars($uemail) ?>" readonly style="background:var(--bg-base);color:var(--text-dim);padding-right:90px;"/>
                    <span style="position:absolute;right:10px;top:50%;transform:translateY(-50%);font-family:var(--font-mono);font-size:.6rem;color:var(--green-main);background:var(--green-pale);padding:2px 7px;border-radius:4px;border:1px solid rgba(0,86,49,.2);">VERIFIED</span>
                  </div>
                  <div style="font-size:.78rem;color:var(--text-dim);margin-top:.25rem;"><i class="fa-solid fa-lock" style="font-size:.66rem;"></i> Your sign-in email cannot be changed</div>
                </div>
                <div class="form-group">
                  <?php /* Real column (auth_db.users.id_number) — was a hardcoded "2021-00001" shown identically for every account. */ ?>
                  <label class="form-label">Student number</label>
                  <input type="text" class="form-control" id="pIdNumber" value="" placeholder="e.g. 202330005" maxlength="9" inputmode="numeric"/>
                </div>
                <div class="form-group">
                  <label class="form-label">Contact Number</label>
                  <input type="tel" class="form-control" id="pContact" value="" placeholder="Not on file"/>
                </div>
                <div class="form-group">
                  <label class="form-label">Course &amp; Program</label>
                  <select class="form-control" id="pCourse">
                    <option value="">— Select your course —</option>
                    <optgroup label="CEAT"><option>BS Civil Engineering</option><option>BS Computer Engineering</option><option>BS Electrical Engineering</option><option>BS Electronics Engineering</option><option>BS Industrial Engineering</option><option>BS Mechanical Engineering</option><option>BS Chemical Engineering</option><option>BS Environmental and Sanitary Engineering</option><option>BS Architecture</option></optgroup>
                    <optgroup label="CICS"><option>BS Computer Science</option><option>BS Information Technology</option><option>BS Entertainment and Multimedia Computing</option></optgroup>
                    <optgroup label="CAS"><option>BS Biology</option><option>BS Psychology</option><option>BS Communication</option><option>AB English Language Studies</option><option>BS Mathematics</option></optgroup>
                    <optgroup label="CBA"><option>BS Accountancy</option><option>BS Business Administration</option><option>BS Management Accounting</option></optgroup>
                    <optgroup label="CED"><option>Bachelor of Elementary Education</option><option>Bachelor of Secondary Education</option><option>Bachelor of Physical Education</option></optgroup>
                    <optgroup label="CN"><option>BS Nursing</option></optgroup>
                    <optgroup label="COC"><option>BS Criminology</option></optgroup>
                    <optgroup label="CITHM"><option>BS Tourism Management</option><option>BS Hotel and Restaurant Management</option></optgroup>
                    <optgroup label="CCJE"><option>BS Criminal Justice</option></optgroup>
                  </select>
                </div>
                <div class="form-group">
                  <label class="form-label">Year Level</label>
                  <select class="form-control" id="pYear"><option value="">— Select year level —</option><option>1st Year</option><option>2nd Year</option><option>3rd Year</option><option>4th Year</option><option>5th Year</option><option>Irregular</option><option>Graduate</option></select>
                </div>
              </div>
            </div>
          </div>

          <?php /* Change password */ ?>
          <div class="card">
            <div class="card-head">
              <div class="card-title"><i class="fa-solid fa-lock"></i> Change password</div>
            </div>
            <div style="padding:20px;">
              <p class="pf-note">This is your S.P.O.T.-IT password. "Continue with Microsoft" keeps using your DLSU-D Microsoft password.</p>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
                <div class="form-group" style="grid-column:1/-1;">
                  <label class="form-label">Current Password</label>
                  <div style="position:relative;">
                    <i class="fa-solid fa-lock" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--text-dim);font-size:.78rem;"></i>
                    <input type="password" class="form-control" id="pwCurrent" placeholder="••••••••" style="padding-left:34px;"/>
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">New Password</label>
                  <div style="position:relative;">
                    <i class="fa-solid fa-lock" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--text-dim);font-size:.78rem;"></i>
                    <input type="password" class="form-control" id="pwNew" placeholder="New password" style="padding-left:34px;" oninput="checkPwStrength(this.value)"/>
                  </div>
                  <ul class="pw-rules" id="pfRules">
                    <li data-rule="len"><i class="fa-solid fa-circle"></i>8+ characters</li>
                    <li data-rule="upper"><i class="fa-solid fa-circle"></i>Uppercase</li>
                    <li data-rule="lower"><i class="fa-solid fa-circle"></i>Lowercase</li>
                    <li data-rule="num"><i class="fa-solid fa-circle"></i>Number</li>
                    <li data-rule="special"><i class="fa-solid fa-circle"></i>Symbol</li>
                  </ul>
                </div>
                <div class="form-group">
                  <label class="form-label">Confirm New Password</label>
                  <div style="position:relative;">
                    <i class="fa-solid fa-lock" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--text-dim);font-size:.78rem;"></i>
                    <input type="password" class="form-control" id="pwConfirm" placeholder="Re-enter new password" style="padding-left:34px;"/>
                  </div>
                </div>
              </div>
              <button class="btn btn-primary" style="margin-top:4px;" onclick="changePassword()">
                <i class="fa-solid fa-key"></i> Update Password
              </button>
            </div>
          </div>

          <?php /* Delete account (auth/delete_account.php): closes the account, keeps claim records */ ?>
          <div class="card pf-danger">
            <div class="pf-danger-row">
              <div class="pf-danger-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
              <div>
                <div class="pf-danger-title">Delete account</div>
                <p>Closes your account and clears your phone, course, year and photo. Records of items you
                   claimed or handed over are kept by the lab. An admin can reopen the account later.</p>
              </div>
              <button class="btn pf-danger-btn" onclick="openDeleteAccount()"><i class="fa-solid fa-trash"></i> Delete my account</button>
            </div>
          </div>

        </div>
      </div>
    </div>
  </div>
</div>

<?php /* Deactivate modal */ ?>
<div class="toast-stack" id="toastStack"></div>
<div class="modal-overlay" id="deleteAccountModal" onclick="if(event.target===this)closeModal('deleteAccountModal')">
  <div class="modal-box" style="max-width:420px;">
    <div class="modal-head"><div class="modal-title">Delete your account?</div><div class="modal-close" onclick="closeModal('deleteAccountModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="pf-note">You will be signed out and will not be able to sign in again unless an admin reopens the account.</p>
      <div class="form-group">
        <label class="form-label" for="delPassword">Type your password to confirm</label>
        <input type="password" class="form-control" id="delPassword" autocomplete="current-password" placeholder="Your current password"/>
      </div>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('deleteAccountModal')">Cancel</button>
        <button class="modal-btn pf-danger-btn" id="delConfirmBtn" onclick="confirmDeleteAccount()"><i class="fa-solid fa-trash"></i> Delete my account</button>
      </div>
    </div>
  </div>
</div>

<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script src="<?= spotit_asset('js/password-rules.js') ?>"></script>
<script>
startLiveClock('liveClock');

// Loads the signed-in account's real data (auth/get_profile.php).
async function loadProfile() {
  const res = await spotitFetch('../auth/get_profile.php');
  if (!res || !res.success) return;
  const p = res.profile;
  const set = (id, val) => { const el = document.getElementById(id); if (el) el.value = val || ''; };
  set('pIdNumber', p.id_number);
  set('pContact', p.phone);
  setSelect('pCourse', p.course);
  setSelect('pYear', p.year_level);
  showAvatar(p.avatar_url);
  const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
  setText('stat-claims_submitted', p.claims_submitted);
  setText('stat-items_recovered', p.items_recovered);
  setText('stat-posts_published', p.posts_published);
  setText('stat-account_age', p.account_age_days + (p.account_age_days === 1 ? ' day' : ' days'));
}
document.addEventListener('DOMContentLoaded', loadProfile);

// A value saved before the dropdowns existed (free text) is kept as its own option.
function setSelect(id, val) {
  const el = document.getElementById(id);
  if (!el || !val) return;
  if (![...el.options].some((o) => o.value === val)) el.add(new Option(val, val));
  el.value = val;
}

function showAvatar(url) {
  const circle = document.getElementById('avatarCircle');
  document.getElementById('avatarRemove').hidden = !url;
  if (!url) return;
  circle.style.backgroundImage = 'url("' + url + '")';
  circle.style.backgroundSize = 'cover';
  circle.style.backgroundPosition = 'center';
  circle.textContent = '';
}

// Shrink to a 256 px square JPEG in the browser (centre crop). This PHP build has
// no GD, so the server cannot resize; re-encoding here also drops photo metadata.
function shrinkToJpeg(file) {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => {
      const s = Math.min(img.width, img.height), c = document.createElement('canvas');
      c.width = c.height = 256;
      c.getContext('2d').drawImage(img, (img.width - s) / 2, (img.height - s) / 2, s, s, 0, 0, 256, 256);
      c.toBlob((b) => (b ? resolve(b) : reject()), 'image/jpeg', 0.86);
      URL.revokeObjectURL(img.src);
    };
    img.onerror = reject;
    img.src = URL.createObjectURL(file);
  });
}

async function uploadAvatar(input) {
  const file = input.files[0];
  input.value = '';
  if (!file) return;
  if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { showToast('error', 'Use a JPEG, PNG or WebP image.'); return; }
  let blob;
  try { blob = await shrinkToJpeg(file); } catch (_) { showToast('error', 'That image could not be read.'); return; }
  const fd = new FormData();
  fd.append('avatar', blob, 'avatar.jpg');
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/upload_avatar.php', { method: 'POST', body: fd });
  if (r && r.success) { showAvatar(r.url + '?t=' + Date.now()); showToast('success', r.message); }
  else showToast('error', (r && r.message) || 'Could not upload the photo.');
}

async function removeAvatar() {
  if (!confirm('Remove your profile photo?')) return;
  const r = await postForm('../auth/upload_avatar.php', { action: 'remove' });
  if (r && r.success) { showToast('success', r.message); setTimeout(() => location.reload(), 600); }
  else showToast('error', (r && r.message) || 'Could not remove the photo.');
}

function openDeleteAccount() {
  document.getElementById('delPassword').value = '';
  openModal('deleteAccountModal');
  setTimeout(() => document.getElementById('delPassword').focus(), 50);
}
async function confirmDeleteAccount() {
  const pw = document.getElementById('delPassword').value;
  if (!pw) { showToast('error', 'Type your password to confirm.'); return; }
  const btn = document.getElementById('delConfirmBtn');
  btn.disabled = true;
  const r = await postForm('../auth/delete_account.php', { password: pw });
  if (r && r.success) { window.location.href = r.redirect || 'login.php'; return; }
  btn.disabled = false;
  showToast('error', (r && r.message) || 'Could not delete the account.');
}

function checkPwStrength(pw) { spotitCheckPasswordRules(pw, document.getElementById('pfRules')); }

function postForm(url, data) {
  const fd = new FormData();
  Object.keys(data).forEach((k) => fd.append(k, data[k]));
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  return spotitFetch(url, { method: 'POST', body: fd });
}

async function saveProfile() {
  const v = (id) => document.getElementById(id).value.trim();
  const id = v('pIdNumber').replace(/[\s-]/g, '');
  if (!v('pFullName')) { showToast('error', 'Enter your full name.'); return; }
  if (id && !/^\d{9}$/.test(id)) { showToast('error', 'Student number must be exactly 9 digits.'); return; }
  const r = await postForm('../auth/update_profile.php', {
    full_name: v('pFullName'), id_number: id, phone: v('pContact'), course: v('pCourse'), year_level: v('pYear'),
  });
  if (r && r.success) { showToast('success', 'Profile saved.'); setTimeout(() => location.reload(), 800); }
  else showToast('error', (r && r.message) || 'Could not save your profile.');
}

async function changePassword() {
  const v = (id) => document.getElementById(id).value;
  if (!spotitCheckPasswordRules(v('pwNew'), document.getElementById('pfRules'))) { showToast('error', 'The new password does not meet every rule yet.'); return; }
  if (v('pwNew') !== v('pwConfirm')) { showToast('error', 'The new passwords do not match.'); return; }
  const r = await postForm('../auth/change_password.php', { current_password: v('pwCurrent'), password: v('pwNew'), confirm_password: v('pwConfirm') });
  if (r && r.success) {
    showToast('success', 'Password updated.');
    ['pwCurrent', 'pwNew', 'pwConfirm'].forEach((i) => { document.getElementById(i).value = ''; });
    checkPwStrength('');
  } else showToast('error', (r && r.message) || 'Could not update your password.');
}
</script>
</body>
</html>
