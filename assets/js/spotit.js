/**
 * S.P.O.T.-IT — Shared JS Utilities
 * assets/js/spotit.js
 *
 * Included on every dashboard page.
 * Provides: theme toggle, toast, timers, modals, sidebar toggle,
 *           badge polling, shared notification panel controller.
 */

/* ══════════════════════════════════════
   TIMEZONE: Philippines (Asia/Manila, GMT+8) everywhere
   The server stores and sends "YYYY-MM-DD HH:MM:SS" in Philippine time with
   no zone mark. Read without one, a browser treats it as ITS OWN local time,
   so on a PC set to another zone every duration and date would shift.
   spotitParseTs() reads it as +08:00; the shim below makes every
   toLocale*String() call without an explicit timeZone display Manila time.
══════════════════════════════════════ */
const SPOTIT_TZ = 'Asia/Manila';
function spotitParseTs(s) {
  if (s instanceof Date) return s;
  const str = String(s || '').trim();
  if (!str) return new Date(NaN);
  // Already carries a zone (ISO "Z" or "+hh:mm"): trust it.
  if (/[zZ]$|[+-]\d\d:?\d\d$/.test(str)) return new Date(str);
  return new Date(str.replace(' ', 'T') + '+08:00');
}
/** "YYYY-MM-DD" of a moment, in Philippine time. */
function spotitDayKey(d) {
  return new Date(d).toLocaleDateString('en-CA', { timeZone: SPOTIT_TZ });
}
(function () {
  ['toLocaleString', 'toLocaleDateString', 'toLocaleTimeString'].forEach(fn => {
    const orig = Date.prototype[fn];
    if (orig.__spotitTz) return;
    const wrapped = function (locales, opts) {
      return orig.call(this, locales, Object.assign({ timeZone: SPOTIT_TZ }, opts || {}));
    };
    wrapped.__spotitTz = true;
    Date.prototype[fn] = wrapped;
  });
})();

/* ══════════════════════════════════════
   THEME
══════════════════════════════════════ */
// The site has one theme (light). A choice saved by an older version is cleared.
document.documentElement.setAttribute('data-theme', 'light');
try { localStorage.removeItem('spotit_theme'); } catch (e) { /* storage blocked */ }


/* ══════════════════════════════════════
   TOAST
══════════════════════════════════════ */
function showToast(type, msg, duration = 4500) {
  let stack = document.getElementById('toastStack');
  if (!stack) {
    stack = document.createElement('div');
    stack.id = 'toastStack';
    stack.className = 'toast-stack';
    document.body.appendChild(stack);
  }
  const icons = {
    error:   'fa-circle-exclamation',
    success: 'fa-circle-check',
    warn:    'fa-triangle-exclamation',
    info:    'fa-circle-info',
  };
  const t = document.createElement('div');
  t.className = `spotit-toast t-${type}`;
  t.innerHTML = `<i class="fa-solid ${icons[type] || 'fa-circle-info'} t-icon"></i>
                 <div class="t-text">${msg}</div>`;
  stack.appendChild(t);
  setTimeout(() => {
    t.style.opacity = '0';
    t.style.transition = 'opacity .3s';
    setTimeout(() => t.remove(), 320);
  }, duration);
}


/* ══════════════════════════════════════
   CONFIRM DIALOG
   Styled, in-page replacement for the browser's confirm():
     if (!(await spotitConfirm('Stop the detector?\n\nDetails…', { ok: 'Stop', danger: true }))) return;
   Resolves true (confirmed) / false (cancelled: button, Esc, click outside).
   Without opts.title, the message's first paragraph becomes the title.
   Text is inserted as text, never as HTML.
══════════════════════════════════════ */
function spotitConfirm(message, opts = {}) {
  let title = opts.title || '';
  let body = String(message || '');
  if (!title) {
    const parts = body.split(/\n\s*\n/);
    title = parts.shift().trim();
    body = parts.join('\n\n').trim();
  }
  return new Promise(resolve => {
    const prevFocus = document.activeElement;
    const wrap = document.createElement('div');
    wrap.className = 'sp-confirm';
    wrap.innerHTML = `
      <div class="sp-confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="spConfirmTitle">
        <div class="sp-confirm-icon${opts.danger ? ' is-danger' : ''}"><i class="fa-solid ${opts.danger ? 'fa-triangle-exclamation' : 'fa-circle-question'}"></i></div>
        <h3 class="sp-confirm-title" id="spConfirmTitle"></h3>
        <p class="sp-confirm-body"></p>
        <div class="sp-confirm-actions">
          <button type="button" class="sp-confirm-btn is-cancel"></button>
          <button type="button" class="sp-confirm-btn is-ok${opts.danger ? ' is-danger' : ''}"></button>
        </div>
      </div>`;
    wrap.querySelector('.sp-confirm-title').textContent = title;
    const p = wrap.querySelector('.sp-confirm-body');
    if (body) p.textContent = body; else p.remove();
    const okBtn = wrap.querySelector('.is-ok');
    const cancelBtn = wrap.querySelector('.is-cancel');
    okBtn.textContent = opts.ok || 'Confirm';
    cancelBtn.textContent = opts.cancel || 'Cancel';

    const close = (result) => {
      document.removeEventListener('keydown', onKey, true);
      wrap.classList.remove('is-open');
      setTimeout(() => wrap.remove(), 160);
      if (prevFocus && prevFocus.focus) { try { prevFocus.focus(); } catch (_) {} }
      resolve(result);
    };
    const onKey = (e) => {
      if (e.key === 'Escape') { e.preventDefault(); close(false); }
      else if (e.key === 'Enter') { e.preventDefault(); close(document.activeElement !== cancelBtn); }
    };
    okBtn.onclick = () => close(true);
    cancelBtn.onclick = () => close(false);
    wrap.addEventListener('mousedown', (e) => { if (e.target === wrap) close(false); });
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(wrap);
    requestAnimationFrame(() => wrap.classList.add('is-open'));
    // Destructive actions focus Cancel, so Enter alone never deletes anything.
    (opts.danger ? cancelBtn : okBtn).focus();
  });
}


/* ══════════════════════════════════════
   LIVE CLOCK
══════════════════════════════════════ */
function startLiveClock(elementId = 'liveClock') {
  function tick() {
    const el = document.getElementById(elementId);
    if (el) el.textContent = new Date().toLocaleTimeString('en-GB', { hour12: false });
  }
  tick();
  setInterval(tick, 1000);
}


/* ══════════════════════════════════════
   COUNTUP TIMERS  (elapsed since a start time)
   Usage: startCountup('my-timer-id', '2026-06-15 14:03:44');
══════════════════════════════════════ */
const _countupIntervals = {};

function startCountup(elementId, startISOString) {
  const startMs = spotitParseTs(startISOString).getTime();
  if (isNaN(startMs)) return;
  function update() {
    const el = document.getElementById(elementId);
    if (!el) { clearInterval(_countupIntervals[elementId]); return; }
    const elapsed = Math.max(0, Math.floor((Date.now() - startMs) / 1000));
    const h = String(Math.floor(elapsed / 3600)).padStart(2, '0');
    const m = String(Math.floor((elapsed % 3600) / 60)).padStart(2, '0');
    const s = String(elapsed % 60).padStart(2, '0');
    el.textContent = `${h}:${m}:${s}`;
    const mins = elapsed / 60;
    el.className = 'countdown ' + (mins >= 60 ? 'alert' : mins >= 30 ? 'warn' : 'ok');
  }
  update();
  _countupIntervals[elementId] = setInterval(update, 1000);
}

function stopCountup(elementId) {
  clearInterval(_countupIntervals[elementId]);
}


/* ══════════════════════════════════════
   MODAL
══════════════════════════════════════ */
function openModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.add('open');
}
function closeModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.remove('open');
}
document.addEventListener('click', function (e) {
  if (e.target.classList.contains('modal-overlay')) e.target.classList.remove('open');
});
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape')
    document.querySelectorAll('.modal-overlay.open').forEach(m => m.classList.remove('open'));
});


/* ══════════════════════════════════════
   SIDEBAR TOGGLE (mobile)
══════════════════════════════════════ */
function toggleSidebar() {
  const sb = document.getElementById('sidebar');
  if (sb) sb.classList.toggle('open');
}
document.addEventListener('click', function (e) {
  const sb  = document.getElementById('sidebar');
  const btn = document.getElementById('hamburgerBtn');
  if (sb && sb.classList.contains('open')) {
    if (!sb.contains(e.target) && e.target !== btn && !btn?.contains(e.target))
      sb.classList.remove('open');
  }
});


/* ══════════════════════════════════════
   FILTER TABS
══════════════════════════════════════ */
function setFilterTab(el) {
  el.closest('.filter-tabs').querySelectorAll('.filter-tab').forEach(t => t.classList.remove('active'));
  el.classList.add('active');
}


let _consecutiveFetchFailures = 0;

async function spotitFetch(url, opts = {}) {
  try {
    const res = await fetch(url, {
      ...opts,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': window.SPOTIT_CSRF || '',
        ...(opts.headers || {}),
      },
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    _consecutiveFetchFailures = 0;
    return await res.json();
  } catch (err) {
    _consecutiveFetchFailures++;
    console.warn('[S.P.O.T.-IT fetch]', url, err);
    if (_consecutiveFetchFailures === 3) {
      showToast('warn', 'Connection unstable. Reconnecting to server...', 4000);
    }
    return null;
  }
}


/* ══════════════════════════════════════
   DETECTOR CONNECTIVITY LABEL (Phase 1B)
   One shared reading of auth/detector_heartbeat.php's `health` object, so
   every page's LIVE/OFFLINE/STALE badge agrees with every other page's.
   `health` is detector_health() from auth/detector_state.php — see that
   file for what each feed_state means and why STALE exists.
══════════════════════════════════════ */
function spotitConnectivityLabel(health) {
  const h = health || {};
  if (!h.online) {
    return {
      text: 'DETECTOR OFFLINE',
      color: '#dc3545',
      severity: 'alert',
      title: h.last_seen
        ? `No heartbeat since ${h.last_seen}. Check that main.py is running.`
        : 'This detector has never checked in.',
    };
  }
  const notLive = {
    CAMERA_OFFLINE: ['CAMERA OFFLINE', '#dc3545', 'alert'],
    RECONNECTING:   ['RECONNECTING',   '#e6a700', 'warn'],
    NO_CAMERA:      ['NO CAMERA',      '#888',    'muted'],
    // STALE: detector is alive and the camera last reported live, but the
    // heartbeat itself is old enough that "LIVE" would overclaim freshness.
    STALE:          ['STALE',          '#e6a700', 'warn'],
  };
  if (notLive[h.feed_state]) {
    const [text, color, severity] = notLive[h.feed_state];
    return {
      text: h.last_frame_time ? `${text} · last frame ${h.last_frame_time}` : text,
      color, severity,
      title: h.feed_message || text,
    };
  }
  return {
    text: h.fps ? `LIVE · ${h.fps} FPS` : 'LIVE',
    color: '#00ff88',
    severity: 'ok',
    title: `Detector online — last seen ${h.seconds_ago}s ago.`,
  };
}


/* ══════════════════════════════════════
   TIME AGO HELPER
══════════════════════════════════════ */
function spotitTimeAgo(dateStr) {
  const diff = Math.floor((Date.now() - spotitParseTs(dateStr)) / 1000);
  if (diff < 5)    return 'just now';
  if (diff < 60)   return diff + 's ago';
  if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
  if (diff < 86400)return Math.floor(diff / 3600) + 'h ago';
  if (diff < 604800)return Math.floor(diff / 86400) + 'd ago';
  return spotitParseTs(dateStr).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
}


/* ══════════════════════════════════════
   NOTIFICATION TYPE METADATA
   Centralised so panel + page use the same config.
══════════════════════════════════════ */
const NOTIF_META = {
  // Detection events
  potential_lost:     { icon: 'fa-clock',                  color: 'warn',  label: 'Potentially Lost',    url: 'inventory-monitor.php' },
  confirmed_missing:  { icon: 'fa-triangle-exclamation',   color: 'alert', label: 'Confirmed Missing',   url: 'inventory-monitor.php' },
  auto_escalation:    { icon: 'fa-arrow-up-right-dots',    color: 'warn',  label: 'Auto-Escalated',      url: 'inventory-monitor.php' },
  // Acknowledgment / validation
  detection_verified: { icon: 'fa-circle-check',           color: 'ok',    label: 'Detection Verified',  url: 'dashboard-admin.php'   },
  detection_rejected: { icon: 'fa-ban',                    color: 'dim',   label: 'False Alarm',         url: 'dashboard-admin.php'   },
  // Item recovery
  item_recovered:     { icon: 'fa-box-open',               color: 'ok',    label: 'Item Recovered',      url: 'lost-thread.php'       },
  // Claims
  new_claim:          { icon: 'fa-hand-holding',           color: 'info',  label: 'New Claim',           url: 'claiming-station.php'  },
  claim_approved:     { icon: 'fa-star',                   color: 'ok',    label: 'Claim Approved',      url: 'claiming-station.php'  },
  claim_rejected:     { icon: 'fa-circle-xmark',           color: 'alert', label: 'Claim Rejected',      url: 'lost-thread.php'       },
  claim_completed:    { icon: 'fa-circle-check',           color: 'ok',    label: 'Claim Completed',     url: 'claiming-station.php'  },
  // Student-to-student handoffs (migration 12)
  handoff_request:    { icon: 'fa-inbox',                  color: 'info',  label: 'Handoff Request',     url: 'my-claims.php'         },
  handoff_accepted:   { icon: 'fa-handshake',              color: 'ok',    label: 'Request Accepted',    url: 'my-claims.php'         },
  handoff_declined:   { icon: 'fa-circle-xmark',           color: 'dim',   label: 'Request Declined',    url: 'my-claims.php'         },
  handoff_cancelled:  { icon: 'fa-ban',                    color: 'dim',   label: 'Handoff Cancelled',   url: 'my-claims.php'         },
  handoff_confirmed:  { icon: 'fa-hand-holding',           color: 'warn',  label: 'Confirm Handover',    url: 'my-claims.php'         },
  handoff_completed:  { icon: 'fa-circle-check',           color: 'ok',    label: 'Handoff Complete',    url: 'my-claims.php'         },
  // Announcements
  new_announcement:   { icon: 'fa-bullhorn',               color: 'green', label: 'New Announcement',    url: 'announcements.php'     },
  // Posts — Lost & Found and Social Feed
  listing_review:     { icon: 'fa-list-check',             color: 'warn',  label: 'Post to Review',      url: 'lost-thread.php?tab=review' },
  post_approved:      { icon: 'fa-circle-check',           color: 'ok',    label: 'Post Approved',       url: 'lost-thread.php?tab=listings' },
  post_rejected:      { icon: 'fa-circle-xmark',           color: 'alert', label: 'Post Rejected',       url: 'my-posts.php'          },
  post_archived:      { icon: 'fa-folder-closed',          color: 'dim',   label: 'Post Archived',       url: 'my-posts.php'          },
  post_removed:       { icon: 'fa-ban',                    color: 'alert', label: 'Post Deleted',        url: 'my-posts.php'          },
  post_comment:       { icon: 'fa-comment',                color: 'info',  label: 'New Comment',         url: 'my-posts.php'          },
  post_upvotes:       { icon: 'fa-arrow-up',               color: 'ok',    label: 'Upvotes',             url: 'my-posts.php'          },
  post_reported:      { icon: 'fa-flag',                   color: 'alert', label: 'Post Reported',       url: 'forum.php?tab=reported' },
};

function _notifMeta(type) {
  return NOTIF_META[type] || { icon: 'fa-bell', color: 'info', label: 'Notification', url: '#' };
}


/* ══════════════════════════════════════
   BADGE POLLING — every 10s
   Updates sidebar badges AND topbar bell dot.
══════════════════════════════════════ */
async function pollBadges() {
  // Detection summary badges (admin/staff sidebar)
  const detData = await spotitFetch('../auth/get_detections.php?summary=1');
  if (detData) {
    _setBadge('sb-badge-alerts', detData.confirmed_missing);
    _setBadge('sb-badge-warn',   detData.potential_lost);
    _setBadge('sb-badge-claims', detData.pending_claims);
  }

  // Notification unread count → topbar bell dot + count badge
  const notifData = await spotitFetch('../auth/get_notifications.php?unread=1');
  if (notifData) {
    const count = notifData.unread_count || 0;
    // Topbar bell dot (all dashboards)
    ['notifDot', 'notifDotStaff', 'notifDotStudent'].forEach(id => {
      const dot = document.getElementById(id);
      if (dot) dot.style.display = count > 0 ? '' : 'none';
    });
    // Topbar bell count badge (notifications page uses this)
    const bellCount = document.getElementById('bellUnreadCount');
    if (bellCount) {
      bellCount.textContent = count;
      bellCount.style.display = count > 0 ? '' : 'none';
    }
    // Update open panel header count if panel is open
    const panelCount = document.getElementById('notifCount');
    if (panelCount) {
      panelCount.textContent = count;
      panelCount.style.display = count > 0 ? '' : 'none';
    }
  }

  // Sidebar notifications badge
  _setBadge('sb-badge-notif', (notifData?.unread_count || 0));

  // Announcement unread badge
  const annData = await spotitFetch('../auth/get_announcements.php?unread=1');
  if (annData) {
    const annBadge = document.getElementById('sb-badge-ann');
    if (annBadge) {
      annBadge.textContent = annData.unread_count || 0;
      annBadge.style.display = annData.unread_count > 0 ? '' : 'none';
      if (annData.unread_count > 0) annBadge.classList.add('sb-badge-new');
    }
  }
}

function _setBadge(id, count) {
  const el = document.getElementById(id);
  if (!el) return;
  if (count > 0) { el.textContent = count; el.style.display = ''; }
  else el.style.display = 'none';
}

if (document.getElementById('sidebar')) {
  pollBadges();
  setInterval(pollBadges, 10000);
}


/* ══════════════════════════════════════
   SHARED NOTIFICATION PANEL CONTROLLER
   Works with any page that has #notifPanel + #notifList.
   All dashboards and the dedicated notifications page use this.
══════════════════════════════════════ */
window._notifPanelOpen = false;

function toggleNotifPanel() {
  const panel    = document.getElementById('notifPanel');
  const backdrop = document.getElementById('notifBackdrop');
  if (!panel) return;
  window._notifPanelOpen = !window._notifPanelOpen;
  panel.style.right      = window._notifPanelOpen ? '0' : '-400px';
  if (backdrop) backdrop.style.display = window._notifPanelOpen ? 'block' : 'none';
  if (window._notifPanelOpen) loadNotifPanel();
}

async function loadNotifPanel(typeFilter) {
  const list   = document.getElementById('notifList');
  const empty  = document.getElementById('notifEmpty');
  const loader = document.getElementById('notifLoader');
  if (!list) return;

  if (loader) loader.style.display = '';
  list.style.opacity = '.5';

  const url = '../auth/get_notifications.php?limit=30' + (typeFilter ? '&type=' + typeFilter : '');
  const data = await spotitFetch(url);
  if (loader) loader.style.display = 'none';
  list.style.opacity = '1';

  if (!data || !data.success) return;

  // Update badge counts
  const count    = data.unread_count || 0;
  const countEl  = document.getElementById('notifCount');
  if (countEl) { countEl.textContent = count; countEl.style.display = count > 0 ? '' : 'none'; }
  ['notifDot','notifDotStaff','notifDotStudent'].forEach(id => {
    const d = document.getElementById(id);
    if (d) d.style.display = count > 0 ? '' : 'none';
  });

  if (!data.notifications.length) {
    if (empty) empty.style.display = '';
    list.innerHTML = '';
    return;
  }
  if (empty) empty.style.display = 'none';

  list.innerHTML = data.notifications.map(n => _renderNotifRow(n)).join('');
}

function _renderNotifRow(n) {
  const meta   = _notifMeta(n.type);
  const unread = !parseInt(n.is_read);
  const ago    = spotitTimeAgo(n.created_at);
  const colorVar = {
    ok: 'var(--ok)', alert: 'var(--alert)', warn: 'var(--warn)',
    info: 'var(--info)', green: 'var(--green-main)', dim: 'var(--text-dim)',
  }[meta.color] || 'var(--info)';

  // The stored title is written once at ingest; the server adds the event's
  // CURRENT state so a recovered/dismissed event no longer reads as a new one.
  let stateChip = '';
  if (n.event_status_label && (n.event_missing || n.event_status !== 'pending')) {
    const sc = n.event_missing ? 'var(--text-dim)'
             : n.event_closed ? 'var(--ok)'
             : n.event_status === 'confirmed_missing' ? 'var(--alert)' : 'var(--warn)';
    stateChip = `<span class="notif-state-chip" style="color:${sc};border:1px solid ${sc};border-radius:4px;padding:0 4px;font-size:.68rem;">Now: ${_esc(n.event_status_label)}</span>`;
  }
  const link = n.link || n.action_url || meta.url;

  return `<div class="notif-row ${unread ? 'notif-unread' : ''}"
               data-url="${_esc(link)}"
               onclick="handleNotifClick(${parseInt(n.notification_id)}, this.dataset.url, this)"
               role="button" tabindex="0"${n.event_closed || n.event_missing ? ' style="opacity:.72;"' : ''}>
    <div class="notif-icon-wrap" style="background:${colorVar}1a;border:1px solid ${colorVar}33;">
      <i class="fa-solid ${meta.icon}" style="color:${colorVar};font-size:.82rem;"></i>
    </div>
    <div class="notif-text-wrap">
      <div class="notif-title">${_esc(n.title)}</div>
      <div class="notif-body">${_esc(n.body)}</div>
      <div class="notif-meta">
        <span class="notif-type-chip" style="color:${colorVar};">${meta.label}</span>
        ${stateChip}
        <span class="notif-ago">${ago}</span>
        ${n.room_id ? `<span class="notif-room">${_esc(n.room_id)}</span>` : ''}
      </div>
    </div>
    ${unread ? '<div class="notif-unread-dot"></div>' : ''}
  </div>`;
}

function _esc(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

async function handleNotifClick(id, url, el) {
  // Mark as read immediately
  el.classList.remove('notif-unread');
  el.querySelector('.notif-unread-dot')?.remove();
  el.classList.remove('is-unread');
  el.querySelector('.tb-bell-dot')?.remove();
  await spotitFetch('../auth/mark_notifications_read.php', {
    method: 'POST',
    body: new URLSearchParams({ notification_id: id }),
  });
  // Refresh the bell/sidebar counts now instead of on the next 10 s poll.
  if (typeof pollBadges === 'function' && document.getElementById('sidebar')) pollBadges();
  // Navigate if url provided
  if (url && url !== '#') {
    setTimeout(() => { window.location.href = url; }, 120);
  }
}

async function markAllNotifsRead() {
  await spotitFetch('../auth/mark_notifications_read.php', {
    method: 'POST',
    body: new URLSearchParams({ all: '1' }),
  });
  document.querySelectorAll('.notif-row').forEach(r => {
    r.classList.remove('notif-unread');
    r.querySelector('.notif-unread-dot')?.remove();
  });
  const countEl = document.getElementById('notifCount');
  if (countEl) countEl.style.display = 'none';
  ['notifDot','notifDotStaff','notifDotStudent'].forEach(id => {
    const d = document.getElementById(id);
    if (d) d.style.display = 'none';
  });
  // The sidebar badge is owned by pollBadges(); refresh it now rather than
  // leaving the old count up until the next 10 s poll.
  _setBadge('sb-badge-notif', 0);
  if (typeof pollBadges === 'function' && document.getElementById('sidebar')) pollBadges();
  showToast('success', 'All notifications marked as read.');
}


/* ══════════════════════════════════════
   EVIDENCE LIGHTBOX
   Full-resolution viewer for CCTV snapshots. Shared by the admin dashboard,
   Alerts and Inventory Monitor; images come from auth/snapshot.php.
══════════════════════════════════════ */
function spotitOpenImage(url, caption) {
  let box = document.getElementById('spotitLightbox');
  if (!box) {
    box = document.createElement('div');
    box.id = 'spotitLightbox';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-label', 'Snapshot viewer');
    box.innerHTML = `
      <button type="button" class="lb-close" aria-label="Close" onclick="spotitCloseImage()"><i class="fa-solid fa-xmark"></i></button>
      <figure>
        <img alt="CCTV snapshot" onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'lb-error',textContent:'The image could not be loaded.'}))">
        <figcaption></figcaption>
      </figure>`;
    box.addEventListener('click', e => { if (e.target === box) spotitCloseImage(); });
    document.body.appendChild(box);
  }
  const img = box.querySelector('img');
  if (img) img.src = url;
  box.querySelector('figcaption').textContent = caption || '';
  box.classList.add('open');
  document.addEventListener('keydown', _spotitLightboxKey);
}
function spotitCloseImage() {
  const box = document.getElementById('spotitLightbox');
  if (box) box.classList.remove('open');
  document.removeEventListener('keydown', _spotitLightboxKey);
}
function _spotitLightboxKey(e) { if (e.key === 'Escape') spotitCloseImage(); }


/* ══════════════════════════════════════
   NAV FLYOUTS + ACCOUNT MENU
   - Sidebar groups open on hover / focus (CSS). Click/tap toggles .open so
     touch screens and the mobile drawer work too; Escape closes.
   - The account menu is rendered once in partials/sidebar.php as a
     <template> and mounted into each page's .topbar-right, so the 23
     hand-written topbars did not each need editing.
══════════════════════════════════════ */
(function () {
  function closeAll(except) {
    document.querySelectorAll('.sb-group.open, .tb-account.open, .tb-bell.open').forEach(el => {
      if (el !== except) {
        el.classList.remove('open');
        el.querySelector('[aria-expanded]')?.setAttribute('aria-expanded', 'false');
      }
    });
  }

  function mountAccountMenu() {
    const tpl = document.getElementById('sbAccountMenu');
    const right = document.querySelector('.topbar .topbar-right');
    if (!tpl || !right || right.querySelector('.tb-account')) return;
    const node = tpl.content.firstElementChild.cloneNode(true);
    // One bell everywhere: the older per-page slide-panel bells are
    // hidden so every page shows the same preview dropdown.
    right.querySelectorAll('.notif-bell-wrap').forEach(w => { w.style.display = 'none'; });
    right.appendChild(node);
  }

  document.addEventListener('DOMContentLoaded', mountAccountMenu);
  if (document.readyState !== 'loading') mountAccountMenu();

  document.addEventListener('click', function (e) {
    const groupBtn = e.target.closest('.sb-group-btn');
    if (groupBtn) {
      const g = groupBtn.parentElement;
      const willOpen = !g.classList.contains('open');
      closeAll(g);
      g.classList.toggle('open', willOpen);
      groupBtn.setAttribute('aria-expanded', String(willOpen));
      return;
    }
    const bellBtn = e.target.closest('.tb-bell-btn');
    if (bellBtn) {
      const bell = bellBtn.parentElement;
      const willOpen = !bell.classList.contains('open');
      closeAll(bell);
      bell.classList.toggle('open', willOpen);
      bellBtn.setAttribute('aria-expanded', String(willOpen));
      if (willOpen) spotitLoadBellPreview();
      return;
    }
    const accBtn = e.target.closest('.tb-account-btn');
    if (accBtn) {
      const acc = accBtn.parentElement;
      const willOpen = !acc.classList.contains('open');
      closeAll(acc);
      acc.classList.toggle('open', willOpen);
      accBtn.setAttribute('aria-expanded', String(willOpen));
      return;
    }
    if (!e.target.closest('.sb-flyout, .tb-account-menu, .tb-bell-menu')) closeAll(null);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeAll(null);
  });

  const canHover = window.matchMedia('(hover: hover) and (min-width: 801px)');
  document.addEventListener('mouseover', function (e) {
    if (!canHover.matches) return;
    const g = e.target.closest('.sb-group');
    if (!g) return;
    document.querySelectorAll('.sb-group.open').forEach(o => {
      if (o !== g) { o.classList.remove('open'); o.querySelector('[aria-expanded]')?.setAttribute('aria-expanded', 'false'); }
    });
    const a = document.activeElement;
    if (a && a.closest && a.closest('.sb-group') && a.closest('.sb-group') !== g) a.blur();
  });
})();

/* ══════════════════════════════════════
   BELL PREVIEW
   The six latest notifications in a dropdown under the bell; clicking one
   marks it read and opens it, "View all" goes to notifications.php.
══════════════════════════════════════ */
async function spotitLoadBellPreview() {
  const list = document.getElementById('tbBellList');
  if (!list) return;
  const data = await spotitFetch('../auth/get_notifications.php?limit=6');
  if (!data || !Array.isArray(data.notifications)) {
    list.innerHTML = '<div class="tb-bell-empty">Could not load notifications.</div>';
    return;
  }
  if (!data.notifications.length) {
    list.innerHTML = '<div class="tb-bell-empty"><i class="fa-regular fa-bell-slash"></i>You are all caught up.</div>';
    return;
  }
  list.innerHTML = data.notifications.map((n) => {
    const meta = _notifMeta(n.type);
    const unread = !parseInt(n.is_read);
    const link = n.link || n.action_url || meta.url;
    return `<div class="tb-bell-row${unread ? ' is-unread' : ''}" role="button" tabindex="0" data-url="${_esc(link)}"
                 onclick="handleNotifClick(${parseInt(n.notification_id)}, this.dataset.url, this)">
      <span class="tb-bell-ico is-${_esc(meta.color)}"><i class="fa-solid ${_esc(meta.icon)}"></i></span>
      <span class="tb-bell-txt"><strong>${_esc(n.title)}</strong><span>${_esc(n.body)}</span>
        <em>${_esc(spotitTimeAgo(n.created_at))}</em></span>
      ${unread ? '<span class="tb-bell-dot"></span>' : ''}
    </div>`;
  }).join('');
}

async function spotitBellMarkAll() {
  await markAllNotifsRead();
  spotitLoadBellPreview();
}


/* ══════════════════════════════════════
   ONLINE NOW: check-in
   Every signed-in page (the sidebar sets SPOTIT_CSRF) tells the server it is
   open, every 30 s while the tab is visible. The Social Feed lists who checked
   in during the last 90 s (auth/presence.php). Failures are silent.
══════════════════════════════════════ */
(function () {
  if (!window.SPOTIT_CSRF) return;
  const ping = () => {
    if (document.hidden) return;
    fetch('../auth/presence.php', { method: 'POST', headers: { 'X-CSRF-Token': window.SPOTIT_CSRF, 'X-Requested-With': 'XMLHttpRequest' } }).catch(() => {});
  };
  ping();
  setInterval(ping, 30000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) ping(); });
})();
