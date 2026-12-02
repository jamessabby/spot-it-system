<?php
/**
 * S.P.O.T.-IT — Shared Sidebar + Account Menu
 * pages/partials/sidebar.php
 *
 * The admin sidebar had ~27 visible rows (6 labelled
 * sections + an Account section), which needed the browser zoomed to 50% to
 * see whole. It is now 6 primary items. Each group shows its pages in a
 * flyout panel on hover / keyboard focus / tap (and as an inline accordion on
 * narrow screens), so nothing was removed — every destination, active_page
 * key, badge id and role gate is the same as before.
 *
 * Account actions (Profile, Notifications, Settings, Theme, Sign Out) moved
 * out of the sidebar into the account menu, which spotit.js mounts into the
 * right side of every page's topbar (template #sbAccountMenu below).
 *
 * Inputs: $active_page, $user_role (both optional).
 */
$active  = $active_page  ?? '';
$role    = $user_role    ?? ($_SESSION['user_role'] ?? 'student');
$uname   = $_SESSION['user_name']  ?? 'User';
$uemail  = $_SESSION['user_email'] ?? '';
$uavatar = !empty($_SESSION['user_avatar']) && preg_match('#^uploads/avatars/[A-Za-z0-9_.-]+$#', $_SESSION['user_avatar'])
         ? '../' . $_SESSION['user_avatar'] : null;
$initials = strtoupper(
  substr($uname, 0, 1) .
  (strpos($uname, ' ') !== false ? substr($uname, strpos($uname,' ')+1, 1) : '')
);
$isAdmin = in_array($role, ['admin', 'staff'], true);

/**
 * Navigation model. A group with one entry renders as a plain link.
 * Each entry: [active_page key, href, icon, label, badge id|null]
 */
if ($isAdmin) {
  $nav = [
    ['key' => 'overview', 'label' => 'Overview', 'icon' => 'fa-gauge-high', 'badge' => 'sb-badge-alerts', 'items' => [
      ['dashboard', 'dashboard-admin.php', 'fa-gauge-high', 'Overview', null],
    ]],
    ['key' => 'monitoring', 'label' => 'Monitoring', 'icon' => 'fa-video', 'items' => [
      ['rooms',     'room-monitor.php',      'fa-video',                'Room Cameras',      null],
      ['alerts',    'alerts.php',            'fa-triangle-exclamation', 'Alerts',            null],
      ['inventory', 'inventory-monitor.php', 'fa-boxes-stacked',        'Inventory Monitor', 'sb-badge-warn'],
    ]],
    ['key' => 'lostfound', 'label' => 'Lost & Found', 'icon' => 'fa-box-open', 'items' => [
      ['thread',    'lost-thread.php',     'fa-list-check',         'Listings & Review',    null],
      ['claiming',  'claiming-station.php', 'fa-hand-holding',      'Claiming Station',     'sb-badge-claims'],
      ['surrender', 'surrender-log.php',   'fa-inbox',              'Surrender Log',        null],
    ]],
    ['key' => 'social', 'label' => 'Social Feed', 'icon' => 'fa-comments', 'items' => [
      ['forum',         'forum.php',            'fa-comments',     'Social Feed',      null],
      ['posts',         'my-posts.php',         'fa-pen-to-square', 'My Posts',        null],
      ['announcements', 'announcements.php',    'fa-bullhorn',     'Announcements',    'sb-badge-ann'],
    ]],
    ['key' => 'setup', 'label' => 'Setup', 'icon' => 'fa-sliders', 'items' => [
      ['setup',       'room-setup.php',   'fa-sliders', 'Room Setup',        null],
      ['camerasetup', 'camera-setup.php', 'fa-camera',  'Camera Setup',      null],
    ]],
    ['key' => 'records', 'label' => 'Records', 'icon' => 'fa-chart-line', 'items' => [
      ['analytics', 'analytics.php',       'fa-chart-line', 'Analytics',         null],
      ['logs',      'system-logs.php',     'fa-database',   'System Logs',       null],
      ['users',     'user-management.php', 'fa-users',      'Users',             null],
      ['audit',     'admin-audit.php',     'fa-clipboard-list', 'Audit Log',       null],
    ]],
  ];
} else {
  $nav = [
    ['key' => 'browse', 'label' => 'Lost & Found', 'icon' => 'fa-box-open', 'items' => [
      ['thread', 'lost-thread.php', 'fa-box-open', 'Lost & Found', null],
    ]],
    ['key' => 'social', 'label' => 'Social Feed', 'icon' => 'fa-comments', 'items' => [
      ['forum', 'forum.php',    'fa-comments',      'Social Feed', null],
      ['posts', 'my-posts.php', 'fa-pen-to-square', 'My Posts',    null],
    ]],
    ['key' => 'claims', 'label' => 'My Claims', 'icon' => 'fa-receipt', 'items' => [
      ['claims', 'my-claims.php', 'fa-receipt', 'My Claims', null],
    ]],
    ['key' => 'ann', 'label' => 'Announcements', 'icon' => 'fa-bullhorn', 'items' => [
      ['announcements', 'announcements.php', 'fa-bullhorn', 'Announcements', 'sb-badge-ann'],
    ]],
  ];
}

$esc = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<script>window.SPOTIT_CSRF = <?= json_encode(spotit_csrf_token()) ?>;</script>
<aside class="sidebar" id="sidebar" aria-label="Main navigation">
  <div class="sb-brand">
    <a href="<?= $isAdmin ? 'dashboard-admin.php' : 'lost-thread.php' ?>" class="sb-logo">
      <img class="sb-logo-icon sb-logo-img" src="../assets/images/brand/logo-mark.png" alt="" width="36" height="36">
      <div>
        <div class="sb-logo-name">S.P.O.T.-IT</div>
        <div class="sb-logo-sub"><?= $isAdmin ? 'CEAT Monitoring' : 'Lost &amp; Found' ?></div>
      </div>
    </a>
  </div>

  <nav class="sb-nav">
    <?php foreach ($nav as $g):
      $keys     = array_column($g['items'], 0);
      $isActive = in_array($active, $keys, true);
      $single   = count($g['items']) === 1;
    ?>
      <?php if ($single):
        [$k, $href, $icon, $label, $badge] = $g['items'][0]; ?>
        <a href="<?= $href ?>" class="sb-item<?= $isActive ? ' active' : '' ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
          <i class="fa-solid <?= $icon ?>"></i><span><?= $esc($label) ?></span>
          <?php if ($badge || !empty($g['badge'])): ?>
            <span class="sb-badge sb-badge-alert" id="<?= $badge ?: $g['badge'] ?>" style="display:none">0</span>
          <?php endif; ?>
        </a>
      <?php else: ?>
        <div class="sb-group<?= $isActive ? ' is-active' : '' ?>" data-group="<?= $g['key'] ?>">
          <button type="button" class="sb-item sb-group-btn<?= $isActive ? ' active' : '' ?>"
                  aria-haspopup="true" aria-expanded="false">
            <i class="fa-solid <?= $g['icon'] ?>"></i><span><?= $esc($g['label']) ?></span>
            <span class="sb-group-dot" aria-hidden="true"></span>
            <i class="fa-solid fa-chevron-right sb-chev" aria-hidden="true"></i>
          </button>
          <div class="sb-flyout" role="menu" aria-label="<?= $esc($g['label']) ?>">
            <div class="sb-flyout-title"><?= $esc($g['label']) ?></div>
            <?php foreach ($g['items'] as [$k, $href, $icon, $label, $badge]):
              $on = $active === $k; ?>
              <a href="<?= $href ?>" role="menuitem" class="sb-sub<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid <?= $icon ?>"></i><span><?= $esc($label) ?></span>
                <?php if ($badge): ?>
                  <span class="sb-badge <?= $badge === 'sb-badge-warn' ? 'sb-badge-warn' : ($badge === 'sb-badge-claims' ? 'sb-badge-ok' : 'sb-badge-alert') ?>" id="<?= $badge ?>" style="display:none">0</span>
                <?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
          <?php if ($isActive):
            // Show where you are without opening the flyout.
            foreach ($g['items'] as [$k, , , $label]) if ($k === $active) { ?>
              <div class="sb-current"><?= $esc($label) ?></div>
          <?php } endif; ?>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <div class="sb-footer">
    <a href="profile.php" class="sb-user">
      <div class="sb-avatar"><?= $esc($initials) ?></div>
      <div class="sb-user-info">
        <div class="sb-user-name"><?= $esc($uname) ?></div>
        <div class="sb-user-role"><?= $isAdmin ? 'Administrator' : 'Student' ?></div>
      </div>
    </a>
  </div>
</aside>

<?php /* Account menu, mounted into .topbar-right by spotit.js (mountAccountMenu). */ ?>
<template id="sbAccountMenu">
  <div class="tb-account">
    <?php /* Bell: quick preview of the latest notifications, then "View all" */ ?>
    <div class="tb-bell">
      <button type="button" class="tb-icon-link tb-bell-btn" aria-haspopup="true" aria-expanded="false"
              title="Notifications" aria-label="Notifications">
        <i class="fa-solid fa-bell"></i>
        <span class="sb-badge sb-badge-alert tb-count" id="sb-badge-notif" style="display:none">0</span>
      </button>
      <div class="tb-bell-menu" role="dialog" aria-label="Recent notifications">
        <div class="tb-bell-head">
          <strong>Notifications</strong>
          <button type="button" class="tb-bell-markall" onclick="spotitBellMarkAll()">Mark all read</button>
        </div>
        <div class="tb-bell-list" id="tbBellList"><div class="tb-bell-empty">Loading…</div></div>
        <a class="tb-bell-all" href="notifications.php">View all notifications <i class="fa-solid fa-arrow-right"></i></a>
      </div>
    </div>
    <button type="button" class="tb-account-btn" aria-haspopup="true" aria-expanded="false" title="<?= $esc($uname) ?>" aria-label="Account menu for <?= $esc($uname) ?>">
      <span class="tb-avatar<?= $uavatar ? ' has-photo' : '' ?>"><?php if ($uavatar): ?><img src="<?= $esc($uavatar) ?>" alt="" onerror="this.remove();this.parentNode.classList.remove('has-photo')"/><?php endif; ?><span class="tb-avatar-initials"><?= $esc($initials) ?></span></span>
    </button>
    <div class="tb-account-menu" role="menu">
      <div class="tb-account-head">
        <span class="tb-avatar tb-avatar-lg<?= $uavatar ? ' has-photo' : '' ?>"><?php if ($uavatar): ?><img src="<?= $esc($uavatar) ?>" alt="" onerror="this.remove();this.parentNode.classList.remove('has-photo')"/><?php endif; ?><span class="tb-avatar-initials"><?= $esc($initials) ?></span></span>
        <div class="tb-account-who">
          <div class="tb-account-full"><?= $esc($uname) ?></div>
          <div class="tb-account-mail"><?= $esc($uemail) ?></div>
          <span class="tb-account-role"><i class="fa-solid <?= $isAdmin ? 'fa-shield-halved' : 'fa-graduation-cap' ?>" aria-hidden="true"></i><?= $isAdmin ? 'Administrator' : 'Student' ?></span>
        </div>
      </div>
      <a href="profile.php" role="menuitem"><i class="fa-solid fa-circle-user"></i>Profile</a>
      <a href="settings.php" role="menuitem"><i class="fa-solid fa-gear"></i>Settings</a>
      <a href="../auth/logout.php" role="menuitem" class="is-danger"><i class="fa-solid fa-right-from-bracket"></i>Sign out</a>
    </div>
  </div>
</template>
