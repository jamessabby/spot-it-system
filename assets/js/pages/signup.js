/* S.P.O.T.-IT — Sign-up: 3-step slider (details → password → confirm).
   Every rule here is re-checked by auth/signup_handler.php; this only gives
   feedback early. Rules: config/security.php (password, 9-digit ID). */
(function () {
  const $ = (id) => document.getElementById(id);
  const form = $('signupForm');
  if (!form) return;
  const track = $('suTrack');
  const steps = document.querySelectorAll('.su-steps li');
  let current = 0;

  function showErr(inputId, errId, on, msg) {
    const inp = $(inputId), err = $(errId);
    if (inp) inp.classList.toggle('err', on);
    if (err) { if (msg) err.textContent = msg; err.classList.toggle('show', on); }
    return !on;
  }

  function checkDetails() {
    const name = $('full_name').value.trim();
    const email = $('email').value.trim().toLowerCase();
    const id = $('id_number').value.replace(/[\s-]/g, '');
    const a = showErr('full_name', 'nameErr', !name);
    const b = showErr('email', 'emailErr', !/^[^@\s]+@dlsud\.edu\.ph$/.test(email));
    const c = showErr('id_number', 'idErr', !/^\d{9}$/.test(id));
    return a && b && c;
  }
  function checkPassword() {
    const pw = $('password').value, cpw = $('confirm_password').value;
    const ok = spotitCheckPasswordRules(pw, $('pwRules'));
    $('password').classList.toggle('err', pw.length > 0 && !ok);
    const match = showErr('confirm_password', 'cpwErr', cpw.length > 0 && cpw !== pw);
    return ok && match && cpw.length > 0;
  }

  function go(n) {
    if (n > current) {                      // only validate moving forward
      if (current === 0 && !checkDetails()) return;
      if (current === 1 && !checkPassword()) {
        if (!$('confirm_password').value) showErr('confirm_password', 'cpwErr', true, 'Please confirm your password.');
        return;
      }
    }
    current = n;
    track.style.transform = 'translateX(' + (-100 * n) + '%)';
    steps.forEach((li, i) => { li.classList.toggle('is-on', i <= n); li.classList.toggle('is-current', i === n); });
    document.querySelectorAll('.su-panel').forEach((p, i) => p.setAttribute('aria-hidden', i !== n));
    if (n === 2) {
      $('rvName').textContent = $('full_name').value.trim();
      $('rvEmail').textContent = $('email').value.trim().toLowerCase();
      $('rvId').textContent = $('id_number').value.replace(/[\s-]/g, '');
    }
    const first = document.querySelector('.su-panel[data-panel="' + n + '"] input:not([readonly]):not([type=hidden])');
    if (first) setTimeout(() => first.focus({ preventScroll: true }), 320);
  }

  document.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => go(+b.dataset.go)));

  // Enter moves to the next step instead of submitting early
  form.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && current < 2 && e.target.tagName === 'INPUT') { e.preventDefault(); go(current + 1); }
  });

  // Live feedback
  $('id_number').addEventListener('input', function () {
    this.value = this.value.replace(/[^\d]/g, '').slice(0, 9);
    if (this.classList.contains('err')) showErr('id_number', 'idErr', !/^\d{9}$/.test(this.value));
  });
  $('password').addEventListener('input', checkPassword);
  $('confirm_password').addEventListener('input', checkPassword);

  // One eye toggle per password field
  document.querySelectorAll('.toggle-pw').forEach((btn) => btn.addEventListener('click', () => {
    const inp = $(btn.dataset.for), show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    btn.querySelector('i').className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
  }));

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (current !== 2) { go(current + 1); return; }
    $('errorBox').classList.remove('show');
    if (!showErr('acceptTerms', 'termsErr', !$('acceptTerms').checked)) return;
    const token = document.querySelector('[name="cf-turnstile-response"]')?.value;
    if (!token) { showToast('error', 'Please complete the security check.'); return; }

    const btn = $('submitBtn');
    btn.classList.add('loading'); btn.disabled = true;
    const fd = new FormData(form);
    fd.set('id_number', $('id_number').value.replace(/[\s-]/g, ''));
    try {
      const res = await fetch('../auth/signup_handler.php', { method: 'POST', body: fd });
      const data = await res.json();
      btn.classList.remove('loading');
      if (data.success) {
        showToast('success', data.message || 'Account created.');
        setTimeout(() => { window.location.href = data.redirect || 'login.php?registered=1'; }, 1400);
        return;
      }
      if (data.csrf_invalid) { showToast('error', data.message); setTimeout(() => location.reload(), 1600); return; }
      if (window.turnstile) { try { turnstile.reset(); } catch (_) {} }
      btn.disabled = false;
      if (data.field === 'id_number') { go(0); showErr('id_number', 'idErr', true, data.message); return; }
      $('errorMsg').textContent = data.message || 'Registration failed. Please try again.';
      $('errorBox').classList.add('show');
    } catch (_) {
      btn.classList.remove('loading'); btn.disabled = false;
      $('errorMsg').textContent = 'Connection error. Please check your internet and try again.';
      $('errorBox').classList.add('show');
    }
  });
})();
