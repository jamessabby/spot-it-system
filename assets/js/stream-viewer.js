/* =============================================================
   S.P.O.T.-IT — Reusable Live Stream Viewer Library
   Enforces the Single RTSP Owner Pattern with Double Buffering
   ============================================================= */

function initLiveFrameStream(containerId, roomId) {
  const container = document.getElementById(containerId);
  if (!container) return;

  // Ensure double-buffered images exist inside the container
  let img1 = container.querySelector('#cam1Stream');
  let img2 = container.querySelector('#cam2Stream');
  let offlineOverlay = container.querySelector('#camOfflineOverlay');

  // Create image elements if they don't exist
  if (!img1) {
    img1 = document.createElement('img');
    img1.id = 'cam1Stream';
    img1.style.cssText = 'position:absolute; inset:0; width:100%; height:100%; object-fit:contain; opacity:0; z-index:1; border-radius:8px;';
    container.appendChild(img1);
  }
  if (!img2) {
    img2 = document.createElement('img');
    img2.id = 'cam2Stream';
    img2.style.cssText = 'position:absolute; inset:0; width:100%; height:100%; object-fit:contain; opacity:0; z-index:1; border-radius:8px;';
    container.appendChild(img2);
  }
  // ── Placeholder shown whenever there is no live frame ──────────────────────
  // The old version said "Daemon Offline (Standby)" over a dark green box, which
  // told an operator nothing about what had gone wrong or what to do about it.
  // It also decided which icon to show by string-matching the message text,
  // which broke the moment the wording changed.
  //
  // Now there are three explicit states, each saying what happened and what the
  // next action is. Styled with the dashboard's own theme variables so it works
  // in light and dark mode instead of being hardcoded near-black.
  if (!offlineOverlay) {
    offlineOverlay = document.createElement('div');
    offlineOverlay.id = 'camOfflineOverlay';
    offlineOverlay.style.cssText =
      'position:absolute; inset:0; display:none; flex-direction:column; align-items:center;' +
      'justify-content:center; gap:2px; text-align:center; padding:24px; border-radius:8px;' +
      'z-index:10; background:var(--bg-elevated,#12181f);' +
      'background-image:radial-gradient(circle at 50% 42%, rgba(255,255,255,.05), transparent 62%);';
    offlineOverlay.innerHTML = `
      <div class="ov-icon" style="width:62px; height:62px; border-radius:50%; display:flex;
           align-items:center; justify-content:center; margin-bottom:16px;
           background:var(--bg-base,rgba(255,255,255,.05));
           border:1px solid var(--border,rgba(255,255,255,.12));">
        <div class="ov-spin" style="width:26px; height:26px; border-radius:50%;
             border:2.5px solid var(--border,rgba(255,255,255,.15));
             border-top-color:var(--green-main,#2ea86a);
             animation:spotit-ov-spin .9s linear infinite;"></div>
        <i class="ov-glyph fa-solid fa-video-slash"
           style="display:none; font-size:1.5rem; color:var(--text-muted,#8b98a5);"></i>
      </div>
      <div class="ov-title" style="font-family:var(--font-display,inherit); font-size:.95rem;
           font-weight:800; color:var(--text-primary,#e8eef4); margin-bottom:6px;">Connecting</div>
      <div class="ov-desc" style="font-size:.79rem; color:var(--text-muted,#8b98a5);
           max-width:340px; line-height:1.55;">Waiting for the first frame from the camera.</div>
      <div class="ov-hint" style="display:none; margin-top:14px; padding:7px 13px; border-radius:7px;
           font-family:var(--font-mono,monospace); font-size:.68rem; line-height:1.5;
           color:var(--text-muted,#8b98a5); background:var(--bg-base,rgba(255,255,255,.04));
           border:1px solid var(--border,rgba(255,255,255,.1));"></div>
    `;
    container.appendChild(offlineOverlay);

    if (!document.getElementById('spotit-ov-style')) {
      const st = document.createElement('style');
      st.id = 'spotit-ov-style';
      st.textContent = '@keyframes spotit-ov-spin{to{transform:rotate(360deg)}}';
      document.head.appendChild(st);
    }
  }

  let activeImgId = 1;
  let livePollInterval = null;
  let consecutiveErrors = 0;
  let presenceTimer = null;

  // ── Tell the server somebody is watching ───────────────────────────────────
  // In a remote deployment the detector runs in the lab and pushes frames here
  // over the internet. Pushing 1 fps continuously would be roughly 5 GB per room
  // per day, almost all of it while nobody is looking. So the detector asks the
  // server "is anyone watching?" and only pushes at full rate when the answer is
  // yes. This ping is what makes the answer yes.
  //
  // Deliberately less frequent than the frame poll — the server keeps the flag
  // alive for LIVE_VIEWER_TTL_SEC (15s), so once every 10s is enough, and it
  // stops as soon as the tab is hidden or the viewer is torn down.
  function pingPresence() {
    if (document.hidden) return;
    fetch(`../auth/detector_heartbeat.php?room_id=${encodeURIComponent(roomId)}&watching=1`,
          { cache: 'no-store' }).catch(() => {});
  }

  // Each state says what happened and what to do about it. The hint line carries
  // the actual fix, because the person looking at a dead feed is usually the
  // person who has to go and restart something.
  const OVERLAY_STATES = {
    connecting: {
      spin: true,
      title: 'Connecting',
      desc: 'Waiting for the first frame from the camera.',
      hint: ''
    },
    offline: {
      spin: false,
      glyph: 'fa-video-slash',
      image: true,
      title: 'No live feed',
      desc: 'The detector for this room is not sending frames. Monitoring is paused, '
          + 'so items are not being checked right now.',
      hint: 'Switch the Detector on in Room Cameras (on the lab PC),\n'
          + 'or as a Windows service:  nssm restart SpotItDetector'
    },
    standby: {
      spin: false,
      glyph: 'fa-camera-rotate',
      title: 'Waiting for calibration',
      desc: 'The system was reset and has no baseline photo yet. Capture one to '
          + 'start monitoring this room again.',
      hint: 'Camera Setup  ->  Capture Baseline'
    },
    // WEB-07 — the detector is running but the picture is not live.
    camera_offline: {
      spin: false,
      glyph: 'fa-video-slash',
      image: true,
      title: 'Camera offline — not live',
      desc: 'The detector is running, but the camera has stopped sending new frames. '
          + 'Items are not being checked right now.',
      hint: 'Check the camera power and network. The detector keeps retrying automatically.'
    },
    reconnecting: {
      spin: true,
      title: 'Reconnecting to camera',
      desc: 'The camera stopped sending frames. The detector is reconnecting.',
      hint: ''
    },
    no_camera: {
      image: true,
      spin: false,
      glyph: 'fa-video-slash',
      title: 'No camera assigned',
      desc: 'The detector is running, but no camera is assigned to this room.',
      hint: 'Room Setup  ->  assign a camera to this room'
    }
  };

  // Lights off on this camera (detector heartbeat "lighting"): a strip over the
  // picture saying detection is on hold. It goes away by itself when the light is back.
  let lightBanner = container.querySelector('.sv-lights-off');
  if (!lightBanner) {
    lightBanner = document.createElement('div');
    lightBanner.className = 'sv-lights-off';
    lightBanner.setAttribute('role', 'status');
    lightBanner.style.cssText =
      'position:absolute; left:10px; right:10px; bottom:10px; z-index:8; display:none; align-items:center; gap:10px;' +
      'padding:9px 12px; border-radius:8px; background:rgba(20,16,4,.86); color:#ffd666;' +
      'font-size:.82rem; line-height:1.35; box-shadow:0 2px 10px rgba(0,0,0,.35);';
    lightBanner.innerHTML = '<i class="fa-solid fa-lightbulb" style="font-size:1rem;opacity:.9"></i>' +
      '<span><b style="color:#ffe08a">Lights off.</b> Detection on hold; it resumes when the light is back.</span>';
    container.appendChild(lightBanner);
  }
  function showLightsOff(on) { lightBanner.style.display = on ? 'flex' : 'none'; }

  // detector_heartbeat.php feed_state -> overlay. LIVE shows the picture.
  const FEED_TO_OVERLAY = {
    DETECTOR_OFFLINE: 'offline',
    CAMERA_OFFLINE: 'camera_offline',
    RECONNECTING: 'reconnecting',
    NO_CAMERA: 'no_camera',
  };
  let feedState = 'LIVE';   // until the server says otherwise

  let lastOverlay = null;
  // Re-lay the overlay when the tile changes size (full screen, one/two-camera view).
  if (window.ResizeObserver) {
    new ResizeObserver(() => { if (lastOverlay) showOverlay(...lastOverlay); }).observe(container);
  }

  function showOverlay(stateName, detail = '') {
    lastOverlay = stateName === null ? null : [stateName, detail];
    if (stateName === null) { offlineOverlay.style.display = 'none'; return; }

    const s = OVERLAY_STATES[stateName] || OVERLAY_STATES.connecting;
    const spin  = offlineOverlay.querySelector('.ov-spin');
    const glyph = offlineOverlay.querySelector('.ov-glyph');
    const hint  = offlineOverlay.querySelector('.ov-hint');

    // States marked `image` use the "Camera Offline" picture, which already
    // carries the icon and heading; only the cause and the fix are added, in a
    // strip along the bottom, so nothing is said twice.
    const pic = !!s.image;
    offlineOverlay.style.backgroundImage = pic
      ? "linear-gradient(to top, rgba(8,12,16,.94) 0%, rgba(8,12,16,.6) 30%, rgba(8,12,16,0) 55%), url('../assets/images/icons/camera-offline.jpg')"
      : 'radial-gradient(circle at 50% 42%, rgba(255,255,255,.05), transparent 62%)';
    offlineOverlay.style.backgroundSize = 'cover';
    offlineOverlay.style.backgroundPosition = 'center';
    offlineOverlay.style.justifyContent = pic ? 'flex-end' : 'center';
    offlineOverlay.querySelector('.ov-icon').style.display  = pic ? 'none' : 'flex';
    offlineOverlay.querySelector('.ov-title').style.display = pic ? 'none' : '';
    offlineOverlay.querySelector('.ov-desc').style.color = pic ? '#e6ebef' : '';
    // Compact strip over the picture so it stays clear of the picture's own heading.
    offlineOverlay.style.paddingBottom = pic ? '12px' : '';
    offlineOverlay.querySelector('.ov-desc').style.fontSize = pic ? '.72rem' : '';
    offlineOverlay.querySelector('.ov-desc').style.maxWidth = pic ? '520px' : '';
    hint.style.marginTop = pic ? '6px' : '';
    hint.style.padding = pic ? '4px 10px' : '';
    hint.style.fontSize = pic ? '.62rem' : '';
    hint.style.color      = pic ? '#c9d1d8' : '';
    hint.style.background = pic ? 'rgba(255,255,255,.08)' : '';
    hint.style.borderColor = pic ? 'rgba(255,255,255,.18)' : '';
    // Small tiles (two cameras side by side): the strip would run into the
    // picture's own heading, so keep two short lines and put the rest in a tooltip.
    const compact = pic && container.clientWidth > 0 && container.clientWidth < 640;
    const desc = offlineOverlay.querySelector('.ov-desc');
    desc.style.display = compact ? '-webkit-box' : '';
    desc.style.webkitLineClamp = compact ? '2' : '';
    desc.style.webkitBoxOrient = compact ? 'vertical' : '';
    desc.style.overflow = compact ? 'hidden' : '';
    if (compact) desc.style.fontSize = '.66rem';

    spin.style.display  = s.spin ? 'block' : 'none';
    glyph.style.display = s.spin ? 'none'  : 'block';
    if (s.glyph) glyph.className = 'ov-glyph fa-solid ' + s.glyph;

    offlineOverlay.querySelector('.ov-title').textContent = s.title;
    offlineOverlay.querySelector('.ov-desc').textContent  = detail ? `${s.desc} ${detail}` : s.desc;

    offlineOverlay.title = compact ? s.desc + (s.hint ? '\n\n' + s.hint : '') : '';
    if (s.hint && !compact) {
      hint.style.display = 'block';
      // Camera 2 runs as its own service (deploy/windows/install-service.ps1 -Camera 2).
      hint.textContent = /_CAM02$/.test(roomId) ? s.hint.replace('SpotItDetector', 'SpotItDetector-CAM02') : s.hint;
      hint.style.whiteSpace = 'pre-line';
    } else {
      hint.style.display = 'none';
    }

    offlineOverlay.style.display = 'flex';
  }

  // Kept so existing callers keep working; maps the old boolean API onto states.
  function setOfflineState(isOffline, message = '') {
    if (!isOffline) return showOverlay(null);
    showOverlay(/connect/i.test(message) ? 'connecting' : 'offline');
  }

  function pollNext() {
    const timestamp = Date.now();
    const liveSrc = `../uploads/snapshots/live_${roomId}.jpg?t=${timestamp}`;

    const targetImg = activeImgId === 1 ? img2 : img1;
    const currentImg = activeImgId === 1 ? img1 : img2;

    targetImg.onload = () => {
      consecutiveErrors = 0;
      // A successful load only proves the FILE exists — main.py rewrites it with
      // the last cached frame after the camera stops. Only clear the overlay
      // while the detector reports the feed as LIVE (see checkFeedState).
      if (feedState === 'LIVE') showOverlay(null);

      targetImg.style.zIndex = 2;
      targetImg.style.opacity = 1;
      currentImg.style.zIndex = 1;

      setTimeout(() => {
        currentImg.style.opacity = 0;
      }, 50);

      activeImgId = activeImgId === 1 ? 2 : 1;
      livePollInterval = setTimeout(pollNext, 120);
    };

    targetImg.onerror = () => {
      consecutiveErrors++;
      // A few misses are normal - the file is being rewritten as we read it.
      // Only call it offline once the frame has genuinely stopped arriving.
      if (consecutiveErrors > 5) {
        // No frame file at all usually means the system was reset and is waiting
        // for a baseline, rather than the detector being dead. Ask the server
        // which it is so the overlay gives the right instruction.
        fetch(`../auth/detector_heartbeat.php?room_id=${encodeURIComponent(roomId)}`,
              { cache: 'no-store' })
          .then(r => r.json())
          .then(d => showOverlay(d && d.health && d.health.online ? 'standby' : 'offline'))
          .catch(() => showOverlay('offline'));
      }
      livePollInterval = setTimeout(pollNext, 300);
    };

    targetImg.src = liveSrc;
  }

  // WEB-07 — ask the detector whether the picture is actually live. Polled
  // separately from the image: a frozen frame loads exactly like a live one.
  function checkFeedState() {
    fetch(`../auth/detector_heartbeat.php?room_id=${encodeURIComponent(roomId)}`, { cache: 'no-store' })
      .then(r => r.json())
      .then(d => {
        const h = (d && d.health) || {};
        if (!h.feed_state) return;           // older server: keep previous behaviour
        feedState = h.feed_state;
        showLightsOff(feedState === 'LIVE' && h.lighting === 'off');
        if (feedState === 'LIVE') {
          if (consecutiveErrors === 0) showOverlay(null);
          return;
        }
        const detail = h.last_frame_time
          ? `Last frame: ${h.last_frame_time} (${svAge(h.frame_age_seconds)}).`
          : '';
        showOverlay(FEED_TO_OVERLAY[feedState] || 'offline', detail);
      })
      .catch(() => { /* our own connection failed; says nothing about the camera */ });
  }

  // Start polling
  showOverlay('connecting');
  pollNext();
  checkFeedState();
  const feedTimer = setInterval(checkFeedState, 4000);

  // Presence: immediately, then every 10s while the tab is visible.
  pingPresence();
  presenceTimer = setInterval(pingPresence, 10000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) pingPresence();
  });

  // Return controls to stop stream if needed
  return {
    stop: () => {
      if (livePollInterval) clearTimeout(livePollInterval);
      clearInterval(feedTimer);
      if (presenceTimer) clearInterval(presenceTimer);
    }
  };
}

// "45 s ago", "12 min ago", "3 h ago", "6 days ago" for the offline overlay.
function svAge(sec) {
  sec = Math.max(0, Math.round(+sec || 0));
  if (sec < 60) return `${sec} s ago`;
  if (sec < 3600) return `${Math.round(sec / 60)} min ago`;
  if (sec < 172800) return `${Math.round(sec / 3600)} h ago`;
  return `${Math.round(sec / 86400)} days ago`;
}
