<?php
/**
 * S.P.O.T.-IT — User Management (RBAC)
 * pages/user-management.php   ·   styles: assets/css/pages/user-management.css
 *
 * Every account with its role and status (migration 21); search, filter, and
 * per account: archive, ban (reason required), restore, delete (personal data
 * erased, row kept for the records), make admin / make student.
 * Actions go to auth/manage_user.php, which re-checks every rule (admin only,
 * CSRF, never your own account, never the last active admin).
 * No SQL here: services/auth/db.php (am_users, am_user_counts).
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_admin();

$active_page = 'users';
$meId = (int)$_SESSION['user_id'];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$filters = [
    'q'      => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
    'role'   => in_array($_GET['role'] ?? '', ['admin', 'student'], true) ? $_GET['role'] : '',
    'status' => in_array($_GET['status'] ?? '', ['active', 'archived', 'banned', 'deleted'], true) ? $_GET['status'] : '',
];
$users  = am_users($authPdo, $filters);
$counts = am_user_counts($authPdo);
$filtered = $filters['q'] !== '' || $filters['role'] !== '' || $filters['status'] !== '';

$statusTxt = ['active' => 'Active', 'archived' => 'Archived', 'banned' => 'Banned', 'deleted' => 'Deleted'];
$when = fn(?string $ts) => $ts ? date('M j, Y', strtotime($ts)) : '—';
$whenT = fn(?string $ts) => $ts ? date('M j, Y · g:i A', strtotime($ts)) : 'Never';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>User Management | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/pages/user-management.css') ?>"/>
  
  <link rel="icon" href="../assets/images/brand/favicon.ico" sizes="any">
  <link rel="apple-touch-icon" href="../assets/images/brand/apple-touch-icon.png">
</head>
<body>
<div class="app-shell">
  <?php include __DIR__ . '/partials/sidebar.php'; ?>
  <div class="main-content">
    <div class="topbar">
      <button class="tb-btn tb-hamburger" id="hamburgerBtn" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
      <div><span class="topbar-title">User Management</span><span class="topbar-sub">Accounts and roles</span></div>
      <div class="topbar-right"></div>
    </div>

    <div class="page-body um-page">
      <dl class="um-stats" aria-label="Accounts">
        <div><dt>Accounts</dt><dd><?= $counts['total'] ?? 0 ?></dd></div>
        <div><dt>Active admins</dt><dd><?= $counts['admins'] ?? 0 ?></dd></div>
        <div><dt>Active students</dt><dd><?= $counts['students'] ?? 0 ?></dd></div>
      </dl>

      <form class="um-filters" method="get" action="user-management.php">
        <label class="um-search"><i class="fa-solid fa-magnifying-glass"></i>
          <input type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="Search name, email or university ID" aria-label="Search accounts"/></label>
        <label><span>Role</span>
          <select name="role" onchange="this.form.submit()">
            <option value="">All roles</option>
            <option value="admin"<?= $filters['role'] === 'admin' ? ' selected' : '' ?>>Admins</option>
            <option value="student"<?= $filters['role'] === 'student' ? ' selected' : '' ?>>Students</option>
          </select></label>
        <label><span>Status</span>
          <select name="status" onchange="this.form.submit()">
            <option value="">All statuses</option>
            <?php foreach ($statusTxt as $k => $l): ?><option value="<?= $k ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
          </select></label>
        <button class="btn btn-primary" type="submit">Search</button>
        <?php if ($filtered): ?><a class="um-reset" href="user-management.php">Reset</a><?php endif; ?>
        <span class="um-count"><?= count($users) ?> account<?= count($users) === 1 ? '' : 's' ?></span>
      </form>

      <section class="um-table-wrap">
        <?php if (!$users): ?>
          <div class="um-empty"><i class="fa-solid fa-user-slash"></i> <?= $filtered ? 'No accounts match these filters.' : 'No accounts yet.' ?></div>
        <?php else: ?>
        <table class="um-table">
          <thead><tr><th>Account</th><th>University ID</th><th>Role</th><th>Status</th><th>Last sign-in</th><th>Joined</th><th><span class="visually-hidden">Manage</span></th></tr></thead>
          <tbody>
          <?php foreach ($users as $u):
            $uid = (int)$u['id']; $isMe = $uid === $meId; $st = $u['account_status'];
            $admin = in_array($u['role'], ['admin', 'staff'], true); ?>
            <tr id="u-<?= $uid ?>" class="is-<?= $e($st) ?>">
              <td><div class="um-who">
                <span class="um-avatar"><?= $e(mb_strtoupper(mb_substr($u['full_name'], 0, 1))) ?></span>
                <span><b><?= $e($u['full_name']) ?><?= $isMe ? ' <em class="um-you">You</em>' : '' ?></b><small><?= $e($u['email']) ?></small></span>
              </div></td>
              <td class="um-mono"><?= $e($u['id_number'] ?: '—') ?></td>
              <td><span class="um-role is-<?= $admin ? 'admin' : 'student' ?>"><?= $admin ? 'Admin' : 'Student' ?></span></td>
              <td><span class="um-status is-<?= $e($st) ?>"><span class="dot"></span><?= $e($statusTxt[$st] ?? $st) ?></span>
                <?php if ($st !== 'active' && $u['status_reason']): ?><small class="um-reason" title="<?= $e($u['status_reason']) ?>"><?= $e($u['status_reason']) ?></small><?php endif; ?></td>
              <td class="um-when"><?= $e($whenT($u['last_login_at'])) ?></td>
              <td class="um-when"><?= $e($when($u['created_at'])) ?></td>
              <td class="um-act">
                <?php if (!$isMe && $st !== 'deleted'): ?>
                <details class="um-menu">
                  <summary class="btn btn-sm">Manage <i class="fa-solid fa-chevron-down"></i></summary>
                  <div class="um-menu-list" data-id="<?= $uid ?>" data-name="<?= $e($u['full_name']) ?>">
                    <?php if ($st === 'active'): ?>
                      <button type="button" onclick="umAct(this,'archive')"><i class="fa-solid fa-box-archive"></i> Archive</button>
                      <button type="button" onclick="umAct(this,'ban')"><i class="fa-solid fa-ban"></i> Ban…</button>
                      <?php if ($admin): ?>
                        <button type="button" onclick="umAct(this,'make_student')"><i class="fa-solid fa-user-graduate"></i> Make student</button>
                      <?php else: ?>
                        <button type="button" onclick="umAct(this,'make_admin')"><i class="fa-solid fa-user-shield"></i> Make admin</button>
                      <?php endif; ?>
                    <?php else: ?>
                      <button type="button" onclick="umAct(this,'restore')"><i class="fa-solid fa-rotate-left"></i> Restore access</button>
                    <?php endif; ?>
                    <button type="button" class="is-danger" onclick="umAct(this,'delete')"><i class="fa-solid fa-trash"></i> Delete…</button>
                  </div>
                </details>
                <?php elseif ($isMe): ?><span class="um-sub">Your account</span>
                <?php else: ?><span class="um-sub">Data erased</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </section>
      <p class="um-note"><i class="fa-solid fa-circle-info"></i> Archived and banned accounts cannot sign in and are signed out at once. Deleting erases the person's name, email, university ID and password; their claims and posts stay as records.</p>
    </div>
  </div>
</div>

<?php /* Ban needs a reason. */ ?>
<div class="modal-overlay" id="banModal" onclick="if(event.target===this)closeModal('banModal')">
  <div class="modal-box" style="max-width:460px;">
    <div class="modal-head"><div class="modal-title" id="banTitle">Ban account</div><div class="modal-close" onclick="closeModal('banModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <p class="um-modal-text">The person cannot sign in and is signed out at once. You can lift the ban later with <b>Restore access</b>.</p>
      <label class="form-label" for="banReason">Reason (shown in this list)</label>
      <textarea class="form-control" id="banReason" rows="3" maxlength="255" placeholder="e.g. Posted false found-item reports"></textarea>
      <div class="modal-actions">
        <button class="modal-btn dismiss" type="button" onclick="closeModal('banModal')">Go back</button>
        <button class="modal-btn confirm" type="button" id="banConfirm"><i class="fa-solid fa-ban"></i> Ban account</button>
      </div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
// Every rule is enforced again by auth/manage_user.php; this only asks first.
async function umPost(id, action, reason) {
  try {
    const res = await fetch('../auth/manage_user.php', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.SPOTIT_CSRF || '' },
      body: new URLSearchParams({ user_id: id, action, reason: reason || '' }),
    });
    return await res.json().catch(() => ({ success: false, message: `The server answered ${res.status}.` }));
  } catch (e) { return { success: false, message: 'Could not reach the server.' }; }
}

async function umAct(btn, action) {
  const box = btn.closest('.um-menu-list'), id = box.dataset.id, name = box.dataset.name;
  btn.closest('details').open = false;
  if (action === 'ban') {
    document.getElementById('banTitle').textContent = `Ban ${name}?`;
    const reason = document.getElementById('banReason'); reason.value = '';
    document.getElementById('banConfirm').onclick = async () => {
      if (!reason.value.trim()) { showToast('error', 'Give a reason for the ban.'); reason.focus(); return; }
      const r = await umPost(id, 'ban', reason.value.trim());
      if (r.success) { closeModal('banModal'); umDone(r); } else showToast('error', r.message || 'Not saved.');
    };
    openModal('banModal'); setTimeout(() => reason.focus(), 50);
    return;
  }
  const ask = {
    archive:      [`Archive ${name}?`, 'They cannot sign in and are signed out now. Everything is kept; you can restore access later.', 'Archive', false],
    restore:      [`Restore ${name}?`, 'They can sign in again.', 'Restore access', false],
    make_admin:   [`Make ${name} an admin?`, 'They get every admin page: monitoring, alerts, user management. It applies at their next sign-in.', 'Make admin', false],
    make_student: [`Make ${name} a student?`, 'They lose the admin pages and are signed out now.', 'Make student', true],
    delete:       [`Delete ${name}?`, 'This erases their name, email, university ID and password, and cannot be undone. Their claims and posts stay as records.', 'Delete account', true],
  }[action];
  if (!(await spotitConfirm(ask[1], { title: ask[0], ok: ask[2], cancel: 'Go back', danger: ask[3] }))) return;
  const r = await umPost(id, action);
  if (r.success) umDone(r); else showToast('error', r.message || 'Not saved.');
}

function umDone(r) {
  showToast('success', r.message || 'Saved.');
  setTimeout(() => location.reload(), 900);
}

// The menu is fixed to the viewport so the table's scroll box cannot clip it;
// it opens upward when there is no room below. One open at a time.
document.querySelectorAll('details.um-menu').forEach(d => d.addEventListener('toggle', () => {
  if (!d.open) return;
  document.querySelectorAll('details.um-menu[open]').forEach(o => { if (o !== d) o.open = false; });
  const r = d.querySelector('summary').getBoundingClientRect(), list = d.querySelector('.um-menu-list');
  list.style.right = Math.max(8, innerWidth - r.right) + 'px';
  const h = list.offsetHeight, below = innerHeight - r.bottom - 6;
  list.style.top = (below >= h + 8 ? r.bottom + 6 : Math.max(8, r.top - 6 - h)) + 'px';
}));
const umCloseAll = () => document.querySelectorAll('details.um-menu[open]').forEach(d => { d.open = false; });
document.addEventListener('click', (e) => {
  document.querySelectorAll('details.um-menu[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; });
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') umCloseAll(); });
window.addEventListener('resize', umCloseAll);
document.querySelector('.um-table-wrap')?.addEventListener('scroll', umCloseAll);
document.querySelector('.main-content')?.addEventListener('scroll', umCloseAll);
window.addEventListener('scroll', umCloseAll, true);
</script>
</body>
</html>
