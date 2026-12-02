/* S.P.O.T.-IT — Social Feed (pages/forum.php)
 *
 * One render function draws every post, whether it came with the page, from
 * "Load more", from the "new posts" banner or right after posting.
 * Live: every POLL_MS while the tab is visible, auth/feed_live.php returns the
 * votes and comment counts of the posts on screen, new comments of the threads
 * that are open, and how many newer posts exist. Nothing needs a reload.
 * All user text is inserted with textContent, never as HTML.
 */
(function () {
  const BOOT = window.SF_BOOT || { posts: [] };
  const POLL_MS = 4000;
  const feed = document.getElementById('sfFeed');
  const posts = new Map();          // id -> post data
  const lastComment = new Map();    // open thread id -> newest comment id shown
  let scope = 'all';
  let polling = null;
  let reportFor = 0, takedownFor = 0;

  /* ── small helpers ─────────────────────────────────────────────────────── */
  const $ = (sel, root = document) => root.querySelector(sel);
  function el(tag, cls, text) {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
  }
  function ago(ts) {
    const t = new Date(String(ts).replace(' ', 'T') + '+08:00').getTime();
    const s = Math.max(0, (Date.now() - t) / 1000);
    if (s < 45) return 'Just now';
    if (s < 3600) return Math.round(s / 60) + 'm';
    if (s < 86400) return Math.round(s / 3600) + 'h';
    if (s < 86400 * 7) return Math.round(s / 86400) + 'd';
    return new Date(t).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
  }
  function initial(name) { return (String(name || '?').trim()[0] || '?').toUpperCase(); }
  async function post(url, data) {
    const fd = new FormData();
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    fd.append('csrf_token', window.SPOTIT_CSRF || '');
    return spotitFetch(url, { method: 'POST', body: fd });
  }
  function bump(node) { node.classList.remove('sf-bump'); void node.offsetWidth; node.classList.add('sf-bump'); }

  /* ── render one post ───────────────────────────────────────────────────── */
  function renderPost(p) {
    const mine = p.user_id === BOOT.me;
    const card = el('article', 'sf-card sf-post');
    card.id = 'post-' + p.id;
    card.dataset.id = p.id;
    card.dataset.mine = mine ? '1' : '0';

    // header
    const head = el('header', 'sf-card-head');
    const av = el('div', 'sf-avatar' + (p.role !== 'student' ? ' is-staff' : '') + (mine ? ' is-me' : ''), initial(p.author));
    const who = el('div', 'sf-who');
    const name = el('strong', null, p.author);
    if (p.role === 'admin' || p.role === 'staff') name.append(' ', el('span', 'sf-role', 'Admin'));
    if (mine) name.append(' ', el('span', 'sf-role is-you', 'You'));
    const meta = el('span', 'sf-meta');
    const time = el('time', 'sf-time', ago(p.created_at));
    time.dataset.ts = p.created_at;
    time.title = p.created_at;
    meta.append(time);
    if (p.category === 'question') meta.append(' · ', el('span', 'sf-chip is-q', 'Question'));
    if (p.category === 'lost_item') {
      meta.append(' · ', el('span', 'sf-chip is-lost', 'Lost item'));
      meta.append(' · ', el('span', 'sf-lost-room', p.item_location && p.item_location !== 'UNKNOWN'
        ? 'Last seen in ' + p.item_location : 'Room not remembered'));
    }
    if (p.category === 'detection_thread') meta.append(' · ', el('span', 'sf-chip is-det', 'CCTV alert'));
    who.append(name, meta);
    head.append(av, who, renderMenu(p, mine));
    card.append(head);

    // detection link (admin posts about a CCTV event; status is live)
    if (p.detection_id) {
      const box = el('div', 'sf-det' + (p.detection_closed ? ' is-closed' : ''));
      box.append(el('i', 'fa-solid fa-video'));
      const t = el('div');
      t.append(el('strong', null, p.detection_item || 'Item'), ' in ', el('strong', null, p.detection_room || '—'),
               ' — ', el('span', 'sf-det-status', p.detection_status || 'Detected'));
      box.append(t);
      card.append(box);
    }

    // text (long posts fold behind "See more")
    const text = el('div', 'sf-text', p.content);
    card.append(text);
    if (p.content.length > 420 || (p.content.match(/\n/g) || []).length > 6) {
      text.classList.add('is-folded');
      const more = el('button', 'sf-see-more', 'See more');
      more.onclick = () => { text.classList.remove('is-folded'); more.remove(); };
      card.append(more);
    }

    // reactions bar
    const bar = el('footer', 'sf-bar');
    const votes = el('div', 'sf-votes');
    const up = el('button', 'sf-vote is-up' + (p.my_vote === 1 ? ' active' : ''));
    up.title = 'Upvote'; up.setAttribute('aria-label', 'Upvote');
    up.append(el('i', 'fa-solid fa-arrow-up'), el('span', 'n', p.upvotes));
    const down = el('button', 'sf-vote is-down' + (p.my_vote === -1 ? ' active' : ''));
    down.title = 'Downvote'; down.setAttribute('aria-label', 'Downvote');
    down.append(el('i', 'fa-solid fa-arrow-down'), el('span', 'n', p.downvotes));
    up.onclick = () => vote(p.id, 1);
    down.onclick = () => vote(p.id, -1);
    votes.append(up, down);
    const cbtn = el('button', 'sf-act sf-cbtn');
    cbtn.append(el('i', 'fa-regular fa-comment'), el('span', 'n', p.comments), el('span', 'lbl', p.comments === 1 ? ' comment' : ' comments'));
    cbtn.onclick = () => toggleThread(p.id);
    bar.append(votes, cbtn);
    card.append(bar);

    // comments (filled when opened)
    const thread = el('section', 'sf-thread');
    thread.hidden = true;
    card.append(thread);
    return card;
  }

  function renderMenu(p, mine) {
    const wrap = el('div', 'sf-menu');
    const btn = el('button', 'sf-menu-btn');
    btn.setAttribute('aria-label', 'More options');
    btn.append(el('i', 'fa-solid fa-ellipsis'));
    const list = el('div', 'sf-menu-list');
    const add = (icon, label, fn, danger) => {
      const b = el('button', danger ? 'is-danger' : '');
      b.append(el('i', 'fa-solid ' + icon), ' ' + label);
      b.onclick = () => { wrap.classList.remove('open'); fn(); };
      list.append(b);
    };
    add('fa-link', 'Copy link', () => copyLink(p.id));
    if (mine) add('fa-trash-can', 'Delete post', () => deletePost(p.id), true);
    else if (BOOT.admin) add('fa-ban', 'Take down', () => SF.openTakedown(p.id), true);
    else if (!p.i_reported) add('fa-flag', 'Report post', () => openReport(p.id), true);
    else { const b = el('button', 'is-muted'); b.disabled = true; b.append(el('i', 'fa-solid fa-flag'), ' Reported'); list.append(b); }
    btn.onclick = (e) => {
      e.stopPropagation();
      document.querySelectorAll('.sf-menu.open').forEach((m) => m !== wrap && m.classList.remove('open'));
      wrap.classList.toggle('open');
    };
    wrap.append(btn, list);
    return wrap;
  }
  document.addEventListener('click', () => document.querySelectorAll('.sf-menu.open').forEach((m) => m.classList.remove('open')));

  function renderComment(c) {
    const row = el('div', 'sf-cmt');
    row.id = 'cmt-' + c.id;
    const mine = c.user_id === BOOT.me;
    row.append(el('div', 'sf-avatar sm' + (c.role !== 'student' ? ' is-staff' : '') + (mine ? ' is-me' : ''), initial(c.author)));
    const body = el('div', 'sf-cmt-body');
    const bubble = el('div', 'sf-bubble');
    const nm = el('strong', null, c.author);
    if (c.role === 'admin' || c.role === 'staff') nm.append(' ', el('span', 'sf-role', 'Admin'));
    bubble.append(nm, el('div', 'sf-cmt-text', c.text));
    const meta = el('div', 'sf-cmt-meta');
    const t = el('time', 'sf-time', ago(c.created_at));
    t.dataset.ts = c.created_at;
    meta.append(t);
    if (mine || BOOT.admin) {
      const rm = el('button', 'sf-link-btn', mine ? 'Delete' : 'Remove');
      rm.onclick = () => removeComment(c.id);
      meta.append(' · ', rm);
    }
    body.append(bubble, meta);
    row.append(body);
    return row;
  }

  /* ── feed list ─────────────────────────────────────────────────────────── */
  function addPosts(list, where = 'end') {
    const frag = document.createDocumentFragment();
    list.forEach((p) => {
      if (posts.has(p.id)) return;
      posts.set(p.id, p);
      frag.append(renderPost(p));
    });
    if (where === 'start') feed.prepend(frag); else feed.append(frag);
    syncEmpty();
  }
  function syncEmpty() {
    const empty = $('#sfEmpty');
    if (empty) empty.hidden = feed.children.length > 0;
  }
  function newestId() { let m = 0; posts.forEach((_, id) => { if (id > m) m = id; }); return m; }
  function oldestId() { let m = 0; posts.forEach((_, id) => { if (!m || id < m) m = id; }); return m; }

  async function loadMore() {
    const btn = $('#sfMore');
    btn.disabled = true; btn.textContent = 'Loading…';
    const r = await spotitFetch(`../auth/feed_posts.php?before=${oldestId()}${scope === 'mine' ? '&mine=1' : ''}`);
    btn.disabled = false; btn.textContent = 'Load more posts';
    if (r && r.success) { addPosts(r.posts); btn.hidden = !r.more; }
    else showToast('error', 'Could not load more posts.');
  }

  async function reloadScope() {
    feed.innerHTML = ''; posts.clear(); lastComment.clear();
    const r = await spotitFetch(`../auth/feed_posts.php?before=0${scope === 'mine' ? '&mine=1' : ''}`);
    if (r && r.success) { addPosts(r.posts); $('#sfMore').hidden = !r.more; }
    const nb = $('#sfNewer'); if (nb) nb.hidden = true;
  }

  async function showNewer() {
    const r = await spotitFetch(`../auth/feed_posts.php?after=${newestId()}${scope === 'mine' ? '&mine=1' : ''}`);
    $('#sfNewer').hidden = true;
    if (r && r.success) {
      addPosts(r.posts, 'start');   // newest first, prepended as a block
      document.querySelector('.sf-main')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  /* ── composer ──────────────────────────────────────────────────────────── */
  const composer = $('#sfComposer');
  if (composer) {
    const counter = $('#sfCounter'), btn = $('#sfPostBtn');
    const sync = () => {
      composer.style.height = 'auto';
      composer.style.height = Math.min(composer.scrollHeight, 320) + 'px';
      counter.textContent = composer.value.length + ' / 3000';
      btn.disabled = composer.value.trim().length < 2;
    };
    composer.addEventListener('input', sync);
    // Lost item: show the room row; "I don't remember" disables the room field.
    const lostRow = $('#sfLostRow'), room = $('#sfRoom'), unknown = $('#sfRoomUnknown');
    document.querySelectorAll('input[name="sfKind"]').forEach((r) => r.addEventListener('change', () => {
      if (lostRow) lostRow.hidden = r.value !== 'lost_item' || !r.checked;
    }));
    if (unknown) unknown.addEventListener('change', () => { room.disabled = unknown.checked; if (unknown.checked) room.value = ''; });
    if (room) room.addEventListener('input', () => { room.value = room.value.toUpperCase().replace(/\s+/g, ''); });
    composer.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) submitPost(); });
    sync();
  }
  async function submitPost() {
    const text = composer.value.trim();
    if (text.length < 2) return;
    const btn = $('#sfPostBtn');
    btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Posting';
    const kind = document.querySelector('input[name="sfKind"]:checked')?.value || 'general';
    const data = { content: text, category: kind };
    if (kind === 'lost_item') {
      const unknown = $('#sfRoomUnknown')?.checked, room = ($('#sfRoom')?.value || '').trim().toUpperCase();
      if (!unknown && !/^ML[BH][0-9]{0,4}$/.test(room)) {
        btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Post';
        showToast('error', room ? 'Enter a CEAT room code with MLB or MLH, e.g. MLB101.' : 'Enter the last room you left it in, or tick "I don\'t remember".');
        $('#sfRoom')?.focus();
        return;
      }
      if (unknown) data.room_unknown = '1'; else data.room = room;
    }
    const r = await post('../auth/forum_submit_post.php', data);
    btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Post';
    if (r && r.success) {
      composer.value = ''; composer.dispatchEvent(new Event('input'));
      if ($('#sfRoom')) { $('#sfRoom').value = ''; $('#sfRoom').disabled = false; $('#sfRoomUnknown').checked = false; }
      addPosts([r.post], 'start');
      bump($('#post-' + r.post.id));
      showToast('success', 'Posted.');
    } else { btn.disabled = false; showToast('error', (r && r.message) || 'Could not post.'); }
  }

  /* ── votes ─────────────────────────────────────────────────────────────── */
  async function vote(id, dir) {
    const card = $('#post-' + id); if (!card) return;
    const up = $('.sf-vote.is-up', card), down = $('.sf-vote.is-down', card);
    const r = await post('../auth/forum_vote.php', { target_type: 'post', target_id: id, vote_type: dir });
    if (!r || !r.success) { showToast('error', (r && r.message) || 'Vote failed.'); return; }
    up.classList.toggle('active', r.my_vote === 1);
    down.classList.toggle('active', r.my_vote === -1);
    setCount($('.n', up), r.upvotes);
    setCount($('.n', down), r.downvotes);
    const p = posts.get(id); if (p) { p.my_vote = r.my_vote; p.upvotes = r.upvotes; p.downvotes = r.downvotes; }
  }
  function setCount(node, n) {
    if (!node || String(node.textContent) === String(n)) return;
    node.textContent = n; bump(node);
  }

  /* ── comments ──────────────────────────────────────────────────────────── */
  async function toggleThread(id, focus = true) {
    const card = $('#post-' + id); if (!card) return;
    const thread = $('.sf-thread', card);
    if (!thread.hidden) { thread.hidden = true; lastComment.delete(id); return; }
    thread.hidden = false;
    thread.innerHTML = '';
    const list = el('div', 'sf-cmt-list');
    list.append(el('div', 'sf-cmt-loading', 'Loading comments…'));
    thread.append(list, renderCommentBox(id));
    const r = await spotitFetch(`../auth/feed_live.php?open=${id}:0`);
    list.innerHTML = '';
    const cs = (r && r.comments && r.comments[id]) || [];
    cs.forEach((c) => list.append(renderComment(c)));
    if (!cs.length) list.append(el('div', 'sf-cmt-none', 'No comments yet. Start the conversation.'));
    lastComment.set(id, cs.length ? cs[cs.length - 1].id : 0);
    if (focus) $('textarea', thread)?.focus();
  }
  function renderCommentBox(id) {
    const box = el('div', 'sf-cbox');
    box.append(el('div', 'sf-avatar sm is-me', initial(BOOT.name)));
    const ta = el('textarea');
    ta.rows = 1; ta.maxLength = 1000; ta.placeholder = 'Write a comment… (Enter to send, Shift+Enter for a new line)';
    const send = el('button', 'sf-send');
    send.setAttribute('aria-label', 'Send comment');
    send.append(el('i', 'fa-solid fa-paper-plane'));
    const go = async () => {
      const t = ta.value.trim(); if (!t) return;
      send.disabled = true;
      const r = await post('../auth/forum_submit_comment.php', { post_id: id, content: t });
      send.disabled = false;
      if (r && r.success) {
        ta.value = ''; ta.style.height = 'auto';
        appendComments(id, [r.comment]);
      } else showToast('error', (r && r.message) || 'Could not send the comment.');
    };
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); go(); } });
    ta.addEventListener('input', () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 160) + 'px'; });
    send.onclick = go;
    box.append(ta, send);
    return box;
  }
  function appendComments(id, list) {
    const card = $('#post-' + id); if (!card) return;
    const box = $('.sf-cmt-list', card); if (!box) return;
    $('.sf-cmt-none', box)?.remove();
    let added = 0;
    list.forEach((c) => {
      if (document.getElementById('cmt-' + c.id)) return;
      const row = renderComment(c);
      box.append(row); bump(row); added++;
      if (c.id > (lastComment.get(id) || 0)) lastComment.set(id, c.id);
    });
    if (added) {
      const p = posts.get(id);
      const n = Math.max(box.querySelectorAll('.sf-cmt').length, p ? p.comments : 0);
      setCommentCount(card, n);
    }
  }
  function setCommentCount(card, n) {
    setCount($('.sf-cbtn .n', card), n);
    const lbl = $('.sf-cbtn .lbl', card); if (lbl) lbl.textContent = n === 1 ? ' comment' : ' comments';
    const p = posts.get(Number(card.dataset.id)); if (p) p.comments = n;
  }
  async function removeComment(cid) {
    if (!(await spotitConfirm('The comment is hidden for everyone.', { title: 'Remove this comment?', ok: 'Remove', danger: true }))) return;
    const r = await post('../auth/forum_remove_comment.php', { comment_id: cid });
    if (r && r.success) dropComment(cid);
    else showToast('error', (r && r.message) || 'Could not remove the comment.');
  }
  function dropComment(cid) {
    const row = document.getElementById('cmt-' + cid); if (!row) return;
    const card = row.closest('.sf-post');
    row.classList.add('sf-gone');
    setTimeout(() => row.remove(), 250);
    if (card) { const p = posts.get(Number(card.dataset.id)); setCommentCount(card, Math.max(0, (p ? p.comments : 1) - 1)); }
  }

  /* ── post actions ──────────────────────────────────────────────────────── */
  function copyLink(id) {
    const url = location.origin + location.pathname.replace(/[^/]*$/, '') + 'forum.php?post=' + id;
    (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject())
      .then(() => showToast('info', 'Link copied.'), () => showToast('error', 'Could not copy the link.'));
  }
  async function deletePost(id) {
    if (!(await spotitConfirm('It disappears from the feed for everyone.', { title: 'Delete your post?', ok: 'Delete', danger: true }))) return;
    const r = await post('../auth/forum_delete_post.php', { post_id: id });
    if (r && r.success) { dropPost(id, false); showToast('success', 'Post deleted.'); }
    else showToast('error', (r && r.message) || 'Could not delete the post.');
  }
  function dropPost(id, notice) {
    const card = $('#post-' + id); if (!card) return;
    posts.delete(id); lastComment.delete(id);
    if (notice) {
      card.replaceChildren(el('div', 'sf-removed', 'This post is no longer available.'));
      card.classList.add('is-removed');
      setTimeout(() => { card.classList.add('sf-gone'); setTimeout(() => { card.remove(); syncEmpty(); }, 300); }, 2500);
    } else { card.classList.add('sf-gone'); setTimeout(() => { card.remove(); syncEmpty(); }, 300); }
  }
  function openReport(id) {
    reportFor = id;
    document.querySelectorAll('input[name="sfReason"]').forEach((r) => { r.checked = false; });
    $('#sfReportDetails').value = '';
    openModal('sfReportModal');
  }
  async function submitReport() {
    const reason = document.querySelector('input[name="sfReason"]:checked')?.value;
    if (!reason) { showToast('error', 'Choose a reason.'); return; }
    const r = await post('../auth/forum_report.php', { post_id: reportFor, reason, details: $('#sfReportDetails').value.trim() });
    if (r && r.success) {
      closeModal('sfReportModal');
      showToast('success', r.message);
      const p = posts.get(reportFor);
      if (p) { p.i_reported = 1; const old = $('#post-' + reportFor + ' .sf-menu'); old?.replaceWith(renderMenu(p, false)); }
    } else showToast('error', (r && r.message) || 'Could not send the report.');
  }
  function openTakedown(id) {
    takedownFor = id;
    const sel = $('#sfTdReason'); if (sel) sel.selectedIndex = 0;
    const note = $('#sfTdNote'); if (note) note.value = '';
    openModal('sfTakedownModal');
  }
  async function submitTakedown() {
    const base = $('#sfTdReason').value, extra = $('#sfTdNote').value.trim();
    const reason = base ? (extra ? base + ' — ' + extra : base) : extra;
    if (!reason) { showToast('error', 'Write the reason the author will see.'); return; }
    const r = await post('../auth/moderate_post.php', { post_id: takedownFor, action: 'remove', note: reason });
    if (r && r.success) {
      closeModal('sfTakedownModal');
      showToast('success', 'Post taken down. The author was notified.');
      const rep = document.getElementById('rep-' + takedownFor);
      if (rep) { rep.classList.add('sf-gone'); setTimeout(() => rep.remove(), 300); }
      dropPost(takedownFor, false);
    } else showToast('error', (r && r.message) || 'Could not take the post down.');
  }
  async function dismissReports(id) {
    if (!(await spotitConfirm('The post stays up. Its reports are marked as false.', { title: 'Dismiss the reports?', ok: 'Dismiss reports' }))) return;
    const r = await post('../auth/moderate_post.php', { post_id: id, action: 'dismiss_reports' });
    if (r && r.success) {
      showToast('success', 'Reports dismissed.');
      const rep = document.getElementById('rep-' + id);
      if (rep) { rep.classList.add('sf-gone'); setTimeout(() => rep.remove(), 300); }
    } else showToast('error', (r && r.message) || 'Could not dismiss the reports.');
  }

  /* ── live updates ──────────────────────────────────────────────────────── */
  async function poll() {
    if (document.hidden || !feed) return;
    const ids = [...posts.keys()];
    if (!ids.length && BOOT.single) return;
    const open = [...lastComment.entries()].map(([id, since]) => id + ':' + since).join(',');
    const q = new URLSearchParams({ ids: ids.join(',') });
    if (open) q.set('open', open);
    if (!BOOT.single) q.set('newest', newestId() || 0);
    const r = await spotitFetch('../auth/feed_live.php?' + q.toString());
    if (!r || !r.success) return;
    Object.entries(r.posts || {}).forEach(([id, s]) => {
      id = Number(id);
      const card = $('#post-' + id); if (!card) return;
      if (s.removed) { dropPost(id, true); return; }
      setCount($('.sf-vote.is-up .n', card), s.up);
      setCount($('.sf-vote.is-down .n', card), s.down);
      const p = posts.get(id);
      if (p && p.comments !== s.comments && !lastComment.has(id)) setCommentCount(card, s.comments);
    });
    Object.entries(r.comments || {}).forEach(([id, list]) => appendComments(Number(id), list));
    Object.entries(r.removed_comments || {}).forEach(([, list]) => list.forEach(dropComment));
    const nb = $('#sfNewer');
    if (nb && scope === 'all') {
      nb.hidden = !r.newer;
      if (r.newer) $('span', nb).textContent = r.newer === 1 ? '1 new post' : r.newer + ' new posts';
    }
  }
  function startPolling() { if (!polling) polling = setInterval(poll, POLL_MS); }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
  setInterval(() => document.querySelectorAll('.sf-time[data-ts]').forEach((t) => { t.textContent = ago(t.dataset.ts); }), 60000);

  /* ── scope tabs ────────────────────────────────────────────────────────── */
  document.querySelectorAll('.sf-scope .seg-tab').forEach((b) => b.addEventListener('click', () => {
    if (b.classList.contains('active')) return;
    document.querySelectorAll('.sf-scope .seg-tab').forEach((x) => x.classList.toggle('active', x === b));
    scope = b.dataset.scope;
    reloadScope();
  }));

  /* ── boot ──────────────────────────────────────────────────────────────── */
  if (feed) {
    addPosts(BOOT.posts || []);
    const more = $('#sfMore'); if (more) more.hidden = !BOOT.more;
    if (BOOT.single && BOOT.posts && BOOT.posts[0]) toggleThread(BOOT.posts[0].id, false);
    startPolling();
  }

  window.SF = { submitPost, loadMore, showNewer, submitReport, openTakedown, submitTakedown, dismissReports };
})();


/* ── Online now: who has S.P.O.T.-IT open (auth/presence.php), every 5 s while visible ── */
(function () {
  const list = document.getElementById('sfOnline');
  if (!list) return;
  const esc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };
  const initials = (n) => (n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();
  async function load() {
    if (document.hidden) return;
    const r = await spotitFetch('../auth/presence.php?list=1');
    if (!r || !r.success) return;
    const n = r.people.length;
    document.getElementById('sfOnlineN').textContent = n ? n : '';
    list.innerHTML = n ? r.people.map(p => `<li${p.me ? ' class="is-me"' : ''}>
        <span class="sf-online-av">${p.photo ? `<img src="${esc(p.photo)}" alt="" onerror="this.remove()"/>` : ''}<span>${esc(initials(p.name))}</span><i></i></span>
        <span class="sf-online-who"><b>${esc(p.name)}${p.me ? ' <em>(you)</em>' : ''}</b><small>${esc(p.role)}</small></span></li>`).join('')
      : '<li class="sf-online-empty">Nobody else is online right now.</li>';
    document.getElementById('sfOnlineNote').innerHTML = r.hidden_self
      ? 'Only you can see yourself here. Show yourself in <a href="settings.php#privacy">Settings &rsaquo; Privacy</a>.'
      : 'Hide yourself in <a href="settings.php#privacy">Settings &rsaquo; Privacy</a>.';
  }
  load();
  setInterval(load, 5000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
})();
