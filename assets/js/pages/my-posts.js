/* S.P.O.T.-IT — My Posts (pages/my-posts.php): tab filter and delete. */
document.querySelectorAll('.mp-tabs .seg-tab').forEach((b) => b.addEventListener('click', () => {
  document.querySelectorAll('.mp-tabs .seg-tab').forEach((x) => x.classList.toggle('active', x === b));
  const k = b.dataset.kind;
  let shown = 0;
  document.querySelectorAll('.mp-row').forEach((r) => {
    const ok = k === 'all' || (k === 'attention' ? r.dataset.attention === '1' : r.dataset.kind === k);
    r.hidden = !ok; if (ok) shown++;
  });
  const none = document.getElementById('mpNone');
  if (none) none.hidden = shown > 0 || !document.querySelector('.mp-row');
}));

async function deletePost(id) {
  if (!(await spotitConfirm('It is removed for everyone and cannot be restored.', { title: 'Delete this post?', ok: 'Delete', danger: true }))) return;
  const fd = new FormData();
  fd.append('post_id', id);
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  const r = await spotitFetch('../auth/forum_delete_post.php', { method: 'POST', body: fd });
  if (r && r.success) { showToast('success', 'Post deleted.'); setTimeout(() => location.reload(), 600); }
  else showToast('error', (r && r.message) || 'Could not delete the post.');
}
