/* S.P.O.T.-IT — Claiming Station (pages/claiming-station.php)
   Approve → auth/approve_claim.php, Reject → auth/reject_claim.php,
   Hand over → auth/complete_claim.php (the only call that marks a claim claimed).
   All three are admin-only + CSRF on the server; this file only asks first. */
(function () {
  const panel = document.getElementById('claimsPanel');
  if (!panel) return;

  async function post(url, data) {
    const fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    fd.append('csrf_token', window.SPOTIT_CSRF || '');
    return spotitFetch(url, { method: 'POST', body: fd });
  }
  function busy(row, on) { row.querySelectorAll('button, input').forEach(function (b) { b.disabled = on; }); }

  panel.addEventListener('click', async function (ev) {
    const btn = ev.target.closest('[data-act]');
    if (!btn) return;
    const row = btn.closest('.cs-row');
    const c = JSON.parse(row.dataset.claim);
    const form = row.querySelector('.cs-reject-form');

    switch (btn.dataset.act) {
      case 'approve': {
        const ok = await spotitConfirm(
          'The student is told to bring their ID to the Dispensing Room. The item is handed over only when they come, with a photo.',
          { title: 'Approve ' + c.name + "'s claim for " + c.item + '?', ok: 'Approve', cancel: 'Go back' });
        if (!ok) return;
        busy(row, true);
        const r = await post('../auth/approve_claim.php', { claim_id: c.id });
        if (r && r.success) { showToast('success', 'Claim approved. Waiting for the owner to come.'); setTimeout(function () { location.reload(); }, 700); }
        else { busy(row, false); showToast('error', (r && r.message) || 'Could not approve this claim.'); }
        break;
      }
      case 'handover': openHandoff(c); break;
      case 'reject':   form.hidden = false; form.querySelector('input').focus(); break;
      case 'cancel':   form.hidden = true; break;
    }
  });

  panel.addEventListener('submit', async function (ev) {
    const form = ev.target.closest('.cs-reject-form');
    if (!form) return;
    ev.preventDefault();
    const row = form.closest('.cs-row');
    const c = JSON.parse(row.dataset.claim);
    const reason = form.reason.value.trim();
    if (!reason) { form.reason.focus(); return; }
    busy(row, true);
    const r = await post('../auth/reject_claim.php', { claim_id: c.id, reason: reason });
    if (r && r.success) { showToast('success', 'Claim rejected. The item can be claimed again.'); setTimeout(function () { location.reload(); }, 700); }
    else { busy(row, false); showToast('error', (r && r.message) || 'Could not reject this claim.'); }
  });
})();

/* ── Hand over pop-up ─────────────────────────────────────────────────────── */
let hoClaim = null, hoStream = null, hoShot = false;
const hoEl = (id) => document.getElementById(id);

function openHandoff(c) {
  hoClaim = c; hoShot = false;
  hoEl('hoTitle').textContent = 'Hand over · ' + c.item;
  hoEl('hoName').textContent = c.name || '—';
  hoEl('hoId').textContent = c.idNo || '—';
  hoEl('hoContact').textContent = c.contact || '—';
  hoEl('hoRoom').textContent = c.room || 'Handed in at the Dispensing Room';
  hoEl('hoDesc').textContent = c.desc || '—';
  hoEl('hoItemPhoto').innerHTML = c.photo
    ? '<img src="' + c.photo.replace(/"/g, '&quot;') + '" alt="Photo of the item"/>'
    : '<i class="fa-regular fa-image"></i>';
  hoEl('hoChkId').checked = false; hoEl('hoChkDesc').checked = false; hoEl('hoNote').value = '';
  hoResetCam();
  openModal('handoffModal');
  hoUpdate();
}

function closeHandoff() { hoStopCam(); closeModal('handoffModal'); }

function hoStopCam() { if (hoStream) { hoStream.getTracks().forEach(function (t) { t.stop(); }); hoStream = null; } }

function hoResetCam() {
  hoStopCam(); hoShot = false;
  hoEl('hoVideo').hidden = true; hoEl('hoCanvas').hidden = true; hoEl('hoCamOff').hidden = false;
  hoEl('hoCamStart').hidden = false; hoEl('hoCamShot').hidden = true; hoEl('hoCamRetake').hidden = true;
}

async function hoStartCam() {
  try {
    hoStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: 640, height: 480 } });
    hoEl('hoVideo').srcObject = hoStream;
    hoEl('hoVideo').hidden = false; hoEl('hoCanvas').hidden = true; hoEl('hoCamOff').hidden = true;
    hoEl('hoCamStart').hidden = true; hoEl('hoCamShot').hidden = false; hoEl('hoCamRetake').hidden = true;
  } catch (e) {
    showToast('error', 'Could not open the camera. Allow camera access in the browser and try again.');
  }
}

function hoCapture() {
  const v = hoEl('hoVideo'), cv = hoEl('hoCanvas');
  cv.width = v.videoWidth || 640; cv.height = v.videoHeight || 480;
  cv.getContext('2d').drawImage(v, 0, 0, cv.width, cv.height);
  hoStopCam();
  v.hidden = true; cv.hidden = false;
  hoEl('hoCamShot').hidden = true; hoEl('hoCamRetake').hidden = false;
  hoShot = true; hoUpdate();
}

function hoRetake() { hoShot = false; hoUpdate(); hoStartCam(); }

function hoUpdate() {
  const ready = hoEl('hoChkId').checked && hoEl('hoChkDesc').checked && hoShot;
  hoEl('hoDone').disabled = !ready;
  hoEl('hoHint').hidden = ready;
}
document.addEventListener('change', function (e) { if (e.target.id === 'hoChkId' || e.target.id === 'hoChkDesc') hoUpdate(); });

async function hoComplete() {
  if (!hoClaim || hoEl('hoDone').disabled) return;
  const btn = hoEl('hoDone');
  btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
  const fd = new FormData();
  fd.append('claim_id', hoClaim.id);
  fd.append('staff_note', hoEl('hoNote').value.trim());
  const blob = await new Promise(function (res) { hoEl('hoCanvas').toBlob(res, 'image/jpeg', 0.85); });
  if (blob) fd.append('webcam_snapshot', blob, 'claim_photo.jpg');
  let r = null;
  try {
    const res = await fetch('../auth/complete_claim.php', { method: 'POST', headers: { 'X-CSRF-Token': window.SPOTIT_CSRF || '' }, body: fd });
    r = await res.json();
  } catch (e) { r = null; }
  if (r && r.success) {
    closeHandoff();
    showToast('success', 'Claimed. Receipt ' + (r.receipt_no || '') + '.');
    setTimeout(function () { location.reload(); }, 1200);
  } else {
    // Nothing is saved when this fails; say so and let them try again.
    showToast('error', (r && r.message) || 'Not saved: the server could not be reached. Try again.');
    btn.innerHTML = '<i class="fa-solid fa-circle-check"></i> Mark as claimed';
    hoUpdate();
  }
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && document.getElementById('handoffModal').classList.contains('open')) closeHandoff(); });
