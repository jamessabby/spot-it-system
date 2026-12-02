<?php
/**
 * S.P.O.T.-IT — Announcements
 * pages/announcements.php
 */
require_once __DIR__ . '/../auth/service_bootstrap.php';
require_once __DIR__ . '/partials/guard.php';
spotit_require_login();

$active_page = 'announcements';
$user_role   = $_SESSION['user_role'] ?? 'student';
$is_admin    = in_array($user_role, ['admin', 'staff'], true);
$userId      = (int)$_SESSION['user_id'];

$anns    = cm_announcements($communityPdo, $is_admin);
$readIds = array_flip(cm_read_announcement_ids($communityPdo, $userId));
$catLbl  = ['laboratory_advisory' => 'Laboratory advisory', 'lost_and_found' => 'Lost & Found',
            'claiming_schedule' => 'Claiming schedule', 'maintenance' => 'Maintenance',
            'system_update' => 'System update', 'general' => 'General'];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if ($is_admin) {
    $published = array_filter($anns, fn($a) => $a['published']);
    $reach = 0; foreach ($published as $a) $reach += (int)$a['views'];
    $weekAgo = time() - 7 * 86400;
    $stats = [
        ['Published', count($published), 'fa-bullhorn', 'green'],
        ['Pinned', count(array_filter($published, fn($a) => $a['pinned'])), 'fa-thumbtack', 'warn'],
        ['Posted this week', count(array_filter($published, fn($a) => strtotime($a['created_at']) >= $weekAgo)), 'fa-calendar-week', 'info'],
        ['Unique reads', $reach, 'fa-eye', 'ok'],
    ];
}
$payload = [];
foreach ($anns as $a) {
    $payload[(int)$a['id']] = [
        'title' => $a['title'], 'content' => $a['content'], 'category' => $a['category'],
        'cat' => $catLbl[$a['category']] ?? 'General', 'author' => $a['author'],
        'date' => date('F j, Y · g:i A', strtotime($a['created_at'])),
        'pinned' => (bool)$a['pinned'], 'published' => (bool)$a['published'],
    ];
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Announcements | S.P.O.T.-IT</title>
  <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Atkinson+Hyperlegible+Next:ital,wght@0,300..800;1,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/community.css') ?>"/>
  <link rel="stylesheet" href="<?= spotit_asset('css/components/skeleton.css') ?>"/>
  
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
      <div><span class="topbar-title">Announcements</span></div>
      <div class="topbar-right">

      </div>
    </div>

    <div class="page-body ann-page">
      <?php if ($is_admin): ?>
      <div class="pg-bar">
        <p>News and notices for everyone who uses S.P.O.T.-IT.</p>
        <div class="pg-actions"><button class="btn btn-primary btn-sm" onclick="openCompose()"><i class="fa-solid fa-plus"></i> New announcement</button></div>
      </div>
      <?php endif; ?>
      <?php if ($is_admin): ?>
      <div class="stat-grid ann-stats">
        <?php foreach ($stats as [$l, $n, $i, $c]): ?>
        <div class="stat-card"><div class="stat-icon <?= $c ?>"><i class="fa-solid <?= $i ?>"></i></div><div><div class="stat-num"><?= $n ?></div><div class="stat-label"><?= $l ?></div></div></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (!$anns): ?>
        <div class="ann-empty">
          <i class="fa-solid fa-bullhorn"></i>
          <h3>No announcements yet</h3>
          <p>Updates from the CEAT laboratory office will appear here.</p>
        </div>
      <?php endif; ?>

      <div class="ann-list">
        <?php foreach ($anns as $a):
          $unread = $a['published'] && !isset($readIds[(int)$a['id']]); ?>
        <article class="ann-item<?= $a['pinned'] ? ' is-pinned' : '' ?><?= $unread ? ' is-unread' : '' ?><?= $a['published'] ? '' : ' is-hidden' ?>"
                 id="ann-<?= (int)$a['id'] ?>" tabindex="0" role="button"
                 onclick="openAnn(<?= (int)$a['id'] ?>)" onkeydown="if(event.key==='Enter')openAnn(<?= (int)$a['id'] ?>)">
          <div class="ann-item-top">
            <?php if ($unread): ?><span class="ann-unread-dot" title="New"></span><?php endif; ?>
            <?php if ($a['pinned']): ?><span class="ann-tag is-pin"><i class="fa-solid fa-thumbtack"></i> Pinned</span><?php endif; ?>
            <span class="ann-tag"><?= $e($catLbl[$a['category']] ?? 'General') ?></span>
            <?php if (!$a['published']): ?><span class="ann-tag is-off">Unpublished</span><?php endif; ?>
            <time><?= $e(date('M j, Y', strtotime($a['created_at']))) ?></time>
          </div>
          <h2 class="ann-item-title"><?= $e($a['title']) ?></h2>
          <p class="ann-item-excerpt"><?= $e(mb_strimwidth(preg_replace('/\s+/', ' ', $a['content']), 0, 220, '…')) ?></p>
          <div class="ann-item-foot">
            <span><i class="fa-regular fa-user"></i> <?= $e($a['author']) ?></span>
            <?php if ($is_admin): ?>
            <span><i class="fa-regular fa-eye"></i> <?= (int)$a['views'] ?> read<?= (int)$a['views'] === 1 ? '' : 's' ?></span>
            <span class="ann-admin" onclick="event.stopPropagation()">
              <button class="btn-claim" onclick="openCompose(<?= (int)$a['id'] ?>)"><i class="fa-solid fa-pencil"></i> Edit</button>
              <button class="btn-claim" onclick="annAct(<?= (int)$a['id'] ?>,'<?= $a['pinned'] ? 'unpin' : 'pin' ?>')"><i class="fa-solid fa-thumbtack"></i> <?= $a['pinned'] ? 'Unpin' : 'Pin' ?></button>
              <button class="btn-claim<?= $a['published'] ? ' is-danger' : '' ?>" onclick="annAct(<?= (int)$a['id'] ?>,'<?= $a['published'] ? 'unpublish' : 'republish' ?>')"><i class="fa-solid <?= $a['published'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i> <?= $a['published'] ? 'Unpublish' : 'Publish again' ?></button>
            </span>
            <?php else: ?>
            <span class="ann-open">Read <i class="fa-solid fa-arrow-right"></i></span>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php /* Reader */ ?>
<div class="modal-overlay" id="annDetailModal" onclick="if(event.target===this)closeModal('annDetailModal')">
  <div class="modal-box" style="max-width:640px;">
    <div class="modal-head"><div class="modal-title" id="annDetailTitle">Announcement</div><div class="modal-close" onclick="closeModal('annDetailModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <div class="ann-detail-meta"><span class="ann-tag" id="annDetailCat"></span><span id="annDetailDate"></span><span id="annDetailAuthor"></span></div>
      <div class="ann-detail-body" id="annDetailContent"></div>
    </div>
  </div>
</div>

<?php if ($is_admin): ?>
<?php /* Compose / edit */ ?>
<div class="modal-overlay" id="composeAnnModal" onclick="if(event.target===this)closeModal('composeAnnModal')">
  <div class="modal-box" style="max-width:580px;">
    <div class="modal-head"><div class="modal-title" id="composeAnnTitle">New announcement</div><div class="modal-close" onclick="closeModal('composeAnnModal')"><i class="fa-solid fa-xmark"></i></div></div>
    <div class="modal-body">
      <div class="form-group"><label class="form-label">Category</label>
        <select class="form-control" id="annComposeCategory">
          <?php foreach ($catLbl as $k => $l): ?><option value="<?= $k ?>"<?= $k === 'general' ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
        </select></div>
      <div class="form-group"><label class="form-label">Title</label><input type="text" class="form-control" id="annComposeTitle" maxlength="300"/></div>
      <div class="form-group"><label class="form-label">Message</label><textarea class="form-control" id="annComposeContent" rows="6"></textarea></div>
      <label class="ann-pin-check" id="annPinRow"><input type="checkbox" id="annComposePin"/> Pin to the top</label>
      <div class="modal-actions">
        <button class="modal-btn dismiss" onclick="closeModal('composeAnnModal')">Cancel</button>
        <button class="modal-btn recover" id="annSaveBtn" onclick="saveAnn()"><i class="fa-solid fa-paper-plane"></i> Publish</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="toast-stack" id="toastStack"></div>
<script src="<?= spotit_asset('js/spotit.js') ?>"></script>
<script>
const ANN = <?= json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const IS_ADMIN = <?= $is_admin ? 'true' : 'false' ?>;
let editingAnn = null;

function post(url, data) {
  const fd = new FormData();
  Object.keys(data).forEach((k) => fd.append(k, data[k]));
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  return spotitFetch(url, { method: 'POST', body: fd });
}

function openAnn(id) {
  const a = ANN[id]; if (!a) return;
  document.getElementById('annDetailTitle').textContent = a.title;
  document.getElementById('annDetailCat').textContent = a.cat;
  document.getElementById('annDetailDate').textContent = a.date;
  document.getElementById('annDetailAuthor').textContent = a.author;
  const body = document.getElementById('annDetailContent');
  body.innerHTML = '';
  a.content.split(/\n{2,}/).forEach((para) => { const p = document.createElement('p'); p.textContent = para; body.appendChild(p); });
  openModal('annDetailModal');
  const card = document.getElementById('ann-' + id);
  if (card && card.classList.contains('is-unread')) {
    card.classList.remove('is-unread');
    card.querySelector('.ann-unread-dot')?.remove();
    post('../auth/announcement_action.php', { action: 'read', announcement_id: id })
      .then(() => { if (typeof pollBadges === 'function') pollBadges(); });
  }
}

<?php if ($is_admin): ?>
function openCompose(id) {
  editingAnn = id || null;
  const a = id ? ANN[id] : null;
  document.getElementById('composeAnnTitle').textContent = a ? 'Edit announcement' : 'New announcement';
  document.getElementById('annComposeTitle').value = a ? a.title : '';
  document.getElementById('annComposeContent').value = a ? a.content : '';
  document.getElementById('annComposeCategory').value = a ? a.category : 'general';
  document.getElementById('annPinRow').hidden = !!a;
  document.getElementById('annSaveBtn').lastChild.textContent = a ? ' Save changes' : ' Publish';
  openModal('composeAnnModal');
}
async function saveAnn() {
  const title = document.getElementById('annComposeTitle').value.trim();
  const content = document.getElementById('annComposeContent').value.trim();
  const category = document.getElementById('annComposeCategory').value;
  if (!title || !content) { showToast('error', 'Title and message are required.'); return; }
  const r = editingAnn
    ? await post('../auth/announcement_action.php', { action: 'update', announcement_id: editingAnn, title, content, category })
    : await post('../auth/create_announcement.php', { title, content, category, pinned: document.getElementById('annComposePin').checked ? 1 : 0 });
  if (r && r.success) { showToast('success', editingAnn ? 'Saved.' : 'Published. Everyone has been notified.'); setTimeout(() => location.reload(), 800); }
  else showToast('error', (r && r.message) || 'Could not save.');
}
async function annAct(id, action) {
  if (action === 'unpublish' && !confirm('Unpublish this announcement? Students stop seeing it; you can publish it again later.')) return;
  const r = await post('../auth/announcement_action.php', { action, announcement_id: id });
  if (r && r.success) location.reload(); else showToast('error', (r && r.message) || 'Action failed.');
}
<?php endif; ?>
</script>
</body>
</html>
