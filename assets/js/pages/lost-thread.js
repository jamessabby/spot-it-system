/* S.P.O.T.-IT — Lost & Found page (pages/lost-thread.php)
 * Found-item posts with photos, room codes and times.
 *
 * Photos are shrunk in the browser before upload (longest side 1600 px, JPEG):
 * phone photos are 3–8 MB, and redrawing on a canvas also drops the EXIF block,
 * so the phone's GPS location never leaves the device. The server checks the
 * files again regardless (auth/listing_media.php).
 */
const LF = window.LF_BOOT || {};
let claimRecoveryId = null;

function postForm(url, data) {
  const fd = data instanceof FormData ? data : new FormData();
  if (!(data instanceof FormData)) Object.keys(data).forEach((k) => fd.append(k, data[k]));
  fd.append('csrf_token', window.SPOTIT_CSRF || '');
  return spotitFetch(url, { method: 'POST', body: fd });
}

/* Search + chips (client-side; the page already holds every visible card) */
(function () {
  const input = document.getElementById('lfSearch');
  const grid = document.getElementById('lfGrid');
  let chip = 'all';
  function apply() {
    if (!grid) return;
    const q = (input?.value || '').trim().toLowerCase();
    let shown = 0;
    grid.querySelectorAll('.lf-card').forEach((c) => {
      const ok = (!q || c.dataset.search.includes(q)) && (chip === 'all' || c.dataset.status === chip);
      c.hidden = !ok;
      if (ok) shown++;
    });
    const none = document.getElementById('lfNoResults');
    if (none) none.hidden = shown > 0 || !grid.querySelector('.lf-card');
  }
  input?.addEventListener('input', apply);
  document.querySelectorAll('button.lf-chip').forEach((b) => b.addEventListener('click', () => {
    document.querySelectorAll('button.lf-chip').forEach((x) => x.classList.toggle('active', x === b));
    chip = b.dataset.filter;
    apply();
  }));
  apply();   // honours ?q= from the student dashboard search
})();

/* ── Claims (Dispensing Room items) ─────────────────────────────────────── */
function openClaimModal(id, name, room) {
  claimRecoveryId = id;
  document.getElementById('claimItemName').textContent = name;
  document.getElementById('claimItemRoom').textContent = room || '—';
  ['ci_id', 'ci_desc', 'ci_contact'].forEach((i) => { document.getElementById(i).value = ''; });
  openModal('claimModal');
}
async function submitClaim() {
  const v = (id) => document.getElementById(id).value.trim();
  if (!v('ci_name') || !v('ci_id') || !v('ci_desc')) { showToast('error', 'Please fill in every required field.'); return; }
  if (!/^\d{9}$/.test(v('ci_id').replace(/[\s-]/g, ''))) { showToast('error', 'Student number must be exactly 9 digits.'); return; }
  const r = await postForm('../auth/submit_claim.php', {
    recovery_id: claimRecoveryId, full_name: v('ci_name'), id_number: v('ci_id'),
    contact: v('ci_contact'), description: v('ci_desc'),
  });
  if (r && r.success) {
    showToast('success', 'Claim sent. Bring your student ID to the Dispensing Room.');
    closeModal('claimModal'); setTimeout(() => location.reload(), 900);
  } else showToast('error', (r && r.message) || 'Claim could not be submitted.');
}

/* ── Found-item post form ───────────────────────────────────────────────── */
const MAX_PHOTOS = 2;
let liPhotos = [];        // [{blob, url}] new photos to upload
let liKeepOld = [];       // when editing: URLs of the photos already on the post
let liEditId = 0;

function pad(n) { return String(n).padStart(2, '0'); }
// datetime-local value in Philippine time (the server validates against PH time).
function localInput(d) {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit',
    day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d).map(x => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

/* Same rule as ms_parse_room_code(): <building letters><H|B><floor><2-digit room>. */
function parseRoom(code) {
  const m = /^([A-Z]{1,4})([HB])([1-9])(\d{2})$/.exec(String(code).trim().toUpperCase());
  if (!m) return null;
  const n = Number(m[3]);
  const ord = n + (n % 100 >= 11 && n % 100 <= 13 ? 'th' : (['th', 'st', 'nd', 'rd'][n % 10] || 'th'));
  return (m[2] === 'H' ? `${ord} Floor` : `Basement ${n}`) + ' · ' + m[1] + m[2];
}
function syncFloor() {
  const input = document.getElementById('li_room');
  const box = document.getElementById('liFloor');
  input.value = input.value.toUpperCase().replace(/\s+/g, '');
  const f = parseRoom(input.value);
  box.classList.toggle('is-ok', !!f);
  box.classList.toggle('is-bad', !f && input.value.length >= 5);
  box.querySelector('span').textContent = f || (input.value.length >= 5 ? 'Use the room code format, e.g. MLH305 or MLB102' : 'Floor fills in from the room code');
}

function renderPhotos() {
  const zone = document.getElementById('liPhotos');
  zone.querySelectorAll('.lf-thumb').forEach((t) => t.remove());
  const add = document.getElementById('liAddPhoto');
  const all = [...liKeepOld.map((url) => ({ url, old: true })), ...liPhotos.map((p, i) => ({ url: p.url, idx: i }))];
  all.forEach((p) => {
    const t = document.createElement('div');
    t.className = 'lf-thumb';
    const img = document.createElement('img'); img.src = p.url; img.alt = 'Selected photo';
    const x = document.createElement('button'); x.type = 'button'; x.className = 'lf-thumb-x'; x.setAttribute('aria-label', 'Remove photo');
    x.innerHTML = '<i class="fa-solid fa-xmark"></i>';
    x.onclick = () => {
      if (p.old) liKeepOld = [];      // replacing the old photos replaces both
      else { URL.revokeObjectURL(liPhotos[p.idx].url); liPhotos.splice(p.idx, 1); }
      renderPhotos();
    };
    t.append(img, x);
    zone.insertBefore(t, add);
  });
  add.hidden = all.length >= MAX_PHOTOS;
}

/* Shrink to max 1600 px and re-encode as JPEG (also strips EXIF/GPS). */
function shrink(file) {
  return new Promise((resolve, reject) => {
    if (!file.type.startsWith('image/')) { reject(new Error('not an image')); return; }
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      const max = 1600, s = Math.min(1, max / Math.max(img.naturalWidth, img.naturalHeight));
      const c = document.createElement('canvas');
      c.width = Math.round(img.naturalWidth * s); c.height = Math.round(img.naturalHeight * s);
      const ctx = c.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
      ctx.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(url);
      c.toBlob((b) => (b ? resolve(b) : reject(new Error('encode failed'))), 'image/jpeg', 0.85);
    };
    img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('unreadable')); };
    img.src = url;
  });
}
document.getElementById('li_files')?.addEventListener('change', async (e) => {
  const files = [...e.target.files];
  e.target.value = '';
  if (liKeepOld.length) liKeepOld = [];      // new photos replace the post's old ones
  for (const f of files) {
    if (liPhotos.length >= MAX_PHOTOS) { showToast('info', 'You can attach at most 2 photos.'); break; }
    try { const blob = await shrink(f); liPhotos.push({ blob, url: URL.createObjectURL(blob) }); }
    catch (_) { showToast('error', `"${f.name}" could not be read as a photo. Use a JPEG or PNG.`); }
  }
  renderPhotos();
});
document.getElementById('li_room')?.addEventListener('input', syncFloor);
document.getElementById('li_there')?.addEventListener('change', (e) => {
  document.getElementById('liDropWrap').hidden = e.target.checked;
});

function resetListingForm() {
  liEditId = 0; liKeepOld = [];
  liPhotos.forEach((p) => URL.revokeObjectURL(p.url)); liPhotos = [];
  ['li_title', 'li_room', 'li_body', 'li_drop'].forEach((id) => { document.getElementById(id).value = ''; });
  const now = new Date();
  document.getElementById('li_seen').value = localInput(now);
  document.getElementById('li_seen').max = localInput(now);
  const drop = document.getElementById('li_drop');
  drop.min = localInput(now);
  drop.max = localInput(new Date(now.getTime() + 7 * 86400000));
  const there = document.getElementById('li_there');
  if (there) { there.checked = true; document.getElementById('liDropWrap').hidden = true; }
  document.getElementById('liRejectNote').hidden = true;
  document.querySelector('#liSubmit span').textContent = LF.admin ? 'Post' : 'Send for review';
  syncFloor(); renderPhotos();
}
function openListingModal() {
  resetListingForm();
  openModal('listingModal');
  setTimeout(() => document.getElementById('li_title').focus(), 50);
}
function openEditListing(p) {
  resetListingForm();
  liEditId = p.id;
  document.getElementById('li_title').value = p.title;
  document.getElementById('li_room').value = p.room || '';
  document.getElementById('li_body').value = p.details;
  if (p.seen_at) document.getElementById('li_seen').value = p.seen_at;
  if (p.dropoff_at) document.getElementById('li_drop').value = p.dropoff_at;
  liKeepOld = p.photos || [];
  if (p.note) { const n = document.getElementById('liRejectNote'); n.hidden = false; n.querySelector('span').textContent = 'Staff asked you to fix this: ' + p.note; }
  document.querySelector('#liSubmit span').textContent = 'Send again for review';
  syncFloor(); renderPhotos();
  openModal('listingModal');
}

async function submitListing() {
  const v = (id) => document.getElementById(id).value.trim();
  const there = document.getElementById('li_there')?.checked;
  if (!v('li_title')) return showToast('error', 'Say what the item is.');
  if (!parseRoom(v('li_room'))) return showToast('error', 'Enter the room code like MLH305 or MLB102.');
  if (!v('li_seen')) return showToast('error', 'Say when you saw the item.');
  if (v('li_body').length < 10) return showToast('error', 'Describe the item in a few words.');
  if (!liPhotos.length && !liKeepOld.length) return showToast('error', 'Add at least one photo of the item.');
  if (!there && !v('li_drop')) return showToast('error', 'Say when you will bring it to the Dispensing Room.');

  const fd = new FormData();
  fd.append('title', v('li_title')); fd.append('room', v('li_room')); fd.append('details', v('li_body'));
  fd.append('seen_at', v('li_seen'));
  if (there) fd.append('at_dispensing', '1'); else fd.append('dropoff_at', v('li_drop'));
  if (liEditId) fd.append('post_id', liEditId);
  liPhotos.forEach((p, i) => fd.append('photos[]', p.blob, `photo${i + 1}.jpg`));

  const btn = document.getElementById('liSubmit');
  btn.disabled = true;
  const label = btn.querySelector('span').textContent;
  btn.querySelector('span').textContent = 'Sending…';
  const r = await postForm('../auth/listing_submit.php', fd);
  btn.disabled = false; btn.querySelector('span').textContent = label;
  if (r && r.success) {
    showToast('success', r.message || 'Posted.');
    closeModal('listingModal');
    setTimeout(() => { location.href = r.moderation === 'pending' ? 'my-posts.php' : 'lost-thread.php?tab=listings'; }, 1100);
  } else showToast('error', (r && r.message) || 'Could not post.');
}

async function removeListing(id) {
  if (!(await spotitConfirm('It will no longer be shown in Lost & Found.', { title: 'Remove your post?', ok: 'Remove', danger: true }))) return;
  const r = await postForm('../auth/forum_delete_post.php', { post_id: id });
  if (r && r.success) { showToast('success', 'Post removed.'); setTimeout(() => location.reload(), 700); }
  else showToast('error', (r && r.message) || 'Could not remove the post.');
}

/* ── Admin moderation ───────────────────────────────────────────────────── */
const MOD_CONFIRM = {
  approve: ['Approve this post?', 'It becomes visible to everyone in Lost & Found, and the author is notified.', 'Approve', false],
  archive: ['Archive this post?', 'It leaves the board but is kept and can be restored. The author is notified.', 'Archive', false],
  receive: ['Item received at the Dispensing Room?', 'The item becomes claimable under “At the Dispensing Room” with this post\'s photo, and the post is archived. The finder is thanked by notification.', 'Yes, received', false],
};
async function moderate(id, action, note = '') {
  const c = MOD_CONFIRM[action];
  if (c && !(await spotitConfirm(c[1], { title: c[0], ok: c[2], danger: c[3] }))) return;
  const r = await postForm('../auth/moderate_post.php', { post_id: id, action, note });
  if (r && r.success) {
    showToast('success', action === 'receive' ? 'Received — the item is now claimable at the Dispensing Room.' : 'Done — post is now ' + r.new_status + '.');
    setTimeout(() => location.reload(), 800);
  } else showToast('error', (r && r.message) || 'Action failed.');
}
let rejectId = 0;
function openRejectModal(id) {
  rejectId = id;
  document.getElementById('rjReason').selectedIndex = 0;
  document.getElementById('rjNote').value = '';
  openModal('rejectModal');
}
function submitReject() {
  const base = document.getElementById('rjReason').value, extra = document.getElementById('rjNote').value.trim();
  const note = base ? (extra ? `${base} — ${extra}` : base) : extra;
  if (!note) { showToast('error', 'Write the reason the author will see.'); return; }
  closeModal('rejectModal');
  moderate(rejectId, 'reject', note);
}

/* ── Legacy "lost" listings: student-to-student request (migration 12) ──── */
let hoPostId = 0;
function openHandoffModal(id, title) {
  hoPostId = id;
  document.getElementById('hoLead').textContent = 'Tell the poster of "' + title + '" what you found and where. They see your name and this message.';
  document.getElementById('ho_msg').value = '';
  openModal('handoffModal');
  document.getElementById('ho_msg').focus();
}
async function submitHandoff() {
  const msg = document.getElementById('ho_msg').value.trim();
  if (msg.length < 10) { showToast('error', 'Write at least a short description (10+ characters).'); return; }
  const r = await postForm('../auth/listing_handoff.php', { action: 'request', post_id: hoPostId, message: msg });
  if (r && r.success) { showToast('success', r.message); closeModal('handoffModal'); setTimeout(() => location.reload(), 1200); }
  else showToast('error', (r && r.message) || 'Could not send the request.');
}

/* ── Deep links: ?post=1 opens the form, ?edit=<id> reopens the user's post ── */
document.addEventListener('DOMContentLoaded', () => {
  if (LF.edit) openEditListing(LF.edit);
  else if (LF.openForm) openListingModal();
});
