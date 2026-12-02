/* S.P.O.T.-IT — landing page: Three.js Tapo TC65 + scroll choreography.
   */
(function() {
  const canvas = document.getElementById('cctvCanvas');
  if (!canvas || typeof THREE === 'undefined') return;

  // 1. Scene, Camera, Renderer
  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(40, window.innerWidth / window.innerHeight, 0.1, 100);
  camera.position.set(0, 0, 7.8);

  const renderer = new THREE.WebGLRenderer({ canvas: canvas, alpha: true, antialias: true });
  renderer.setSize(window.innerWidth, window.innerHeight);
  renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));

  // 2. Studio Lighting (Tuned for light background)
  const ambientLight = new THREE.AmbientLight(0xffffff, 1.35);
  scene.add(ambientLight);

  const keyLight = new THREE.DirectionalLight(0xffffff, 1.6);
  keyLight.position.set(6, 8, 7);
  scene.add(keyLight);

  const fillLight = new THREE.DirectionalLight(0x0b4e28, 0.45);
  fillLight.position.set(-7, -4, 5);
  scene.add(fillLight);

  const backLight = new THREE.DirectionalLight(0xffffff, 0.8);
  backLight.position.set(0, 5, -6);
  scene.add(backLight);

  // Status LED Green PointLight
  const ledLight = new THREE.PointLight(0x22c55e, 3.2, 3.5);
  ledLight.position.set(0, -0.76, 1.5);

  // 3. Materials
  const whiteMat = new THREE.MeshStandardMaterial({
    color: 0xfcfcfc, roughness: 0.15, metalness: 0.05
  });
  const darkFaceMat = new THREE.MeshStandardMaterial({
    color: 0x121214, roughness: 0.1, metalness: 0.25
  });
  const redRingMat = new THREE.MeshStandardMaterial({
    color: 0xe53935, roughness: 0.25, emissive: 0x660000
  });
  const glassLensMat = new THREE.MeshPhysicalMaterial({
    color: 0x07152b, roughness: 0.04, metalness: 0.92, clearcoat: 1.0, clearcoatRoughness: 0.08, transmission: 0.25
  });

  // PROMINENT BRIGHT WHITE OVAL SPOTLIGHT CAPSULES
  const spotRimMat = new THREE.MeshStandardMaterial({
    color: 0xffffff, roughness: 0.05, metalness: 0.8, emissive: 0x888888
  });
  const spotGlassMat = new THREE.MeshStandardMaterial({
    color: 0xffffff, roughness: 0.02, metalness: 0.1, emissive: 0xeeeeee
  });

  const ledMat = new THREE.MeshBasicMaterial({ color: 0x22c55e });
  const mountMat = new THREE.MeshStandardMaterial({ color: 0xe4e4e7, roughness: 0.35 });

  // 4. Helper: Create Squarish Rounded Box Geometry
  function createRoundedBoxGeometry(width, height, depth, radius, smoothness) {
    const shape = new THREE.Shape();
    const w = width, h = height, r = radius;
    shape.moveTo(-w/2 + r, -h/2);
    shape.lineTo(w/2 - r, -h/2);
    shape.quadraticCurveTo(w/2, -h/2, w/2, -h/2 + r);
    shape.lineTo(w/2, h/2 - r);
    shape.quadraticCurveTo(w/2, h/2, w/2 - r, h/2);
    shape.lineTo(-w/2 + r, h/2);
    shape.quadraticCurveTo(-w/2, h/2, -w/2, h/2 - r);
    shape.lineTo(-w/2, -h/2 + r);
    shape.quadraticCurveTo(-w/2, -h/2, -w/2 + r, -h/2);

    const extrudeSettings = {
      depth: depth,
      bevelEnabled: true,
      bevelSegments: smoothness,
      steps: 1,
      bevelSize: r * 0.4,
      bevelThickness: r * 0.4
    };
    const geo = new THREE.ExtrudeGeometry(shape, extrudeSettings);
    geo.center();
    return geo;
  }

  // 5. Build TAPO TC65 Model Group
  const mainGroup = new THREE.Group();
  scene.add(mainGroup);

  // A. STATIC WALL MOUNT
  const mountGroup = new THREE.Group();
  mountGroup.position.set(0, 1.8, -1.4);

  const basePlateGeo = new THREE.CylinderGeometry(0.9, 0.9, 0.12, 32);
  const basePlateMesh = new THREE.Mesh(basePlateGeo, mountMat);
  basePlateMesh.rotation.x = Math.PI / 2;
  mountGroup.add(basePlateMesh);

  const nutGeo = new THREE.CylinderGeometry(0.5, 0.55, 0.38, 16);
  const nutMesh = new THREE.Mesh(nutGeo, mountMat);
  nutMesh.position.z = 0.26;
  nutMesh.rotation.x = Math.PI / 2;
  mountGroup.add(nutMesh);

  const armGeo = new THREE.CylinderGeometry(0.22, 0.22, 0.8, 16);
  const armMesh = new THREE.Mesh(armGeo, mountMat);
  armMesh.position.set(0, -0.4, 0.45);
  armMesh.rotation.x = Math.PI / 3.8;
  mountGroup.add(armMesh);

  mainGroup.add(mountGroup);

  // B. ROTATING CAMERA HEAD
  const cameraHead = new THREE.Group();
  cameraHead.position.set(0, 0.6, -0.2);

  // Soft Realistic Radial Drop Shadow Plane behind Pure White Camera Body
  const shadowGeo = new THREE.PlaneGeometry(5.2, 5.2);
  const shadowCanvas = document.createElement('canvas');
  shadowCanvas.width = 256; shadowCanvas.height = 256;
  const sctx = shadowCanvas.getContext('2d');
  const grad = sctx.createRadialGradient(128, 128, 10, 128, 128, 120);
  grad.addColorStop(0, 'rgba(0, 0, 0, 0.52)');    // Dark core contact shadow
  grad.addColorStop(0.4, 'rgba(0, 0, 0, 0.22)');  // Soft ambient blur
  grad.addColorStop(1, 'rgba(0, 0, 0, 0)');       // Transparent edge
  sctx.fillStyle = grad; sctx.fillRect(0, 0, 256, 256);

  const shadowTex = new THREE.CanvasTexture(shadowCanvas);
  const shadowMat = new THREE.MeshBasicMaterial({
    map: shadowTex, transparent: true, opacity: 0.88, depthWrite: false
  });
  const shadowMesh = new THREE.Mesh(shadowGeo, shadowMat);
  shadowMesh.position.set(0, -0.4, -0.6);
  cameraHead.add(shadowMesh);

  // Pure Authentic White Tapo TC65 Body
  const bodyGeo = createRoundedBoxGeometry(2.1, 1.9, 2.3, 0.35, 4);
  const bodyMesh = new THREE.Mesh(bodyGeo, whiteMat);
  cameraHead.add(bodyMesh);

  const redRingGeo = createRoundedBoxGeometry(2.14, 1.94, 0.06, 0.36, 3);
  const redRingMesh = new THREE.Mesh(redRingGeo, redRingMat);
  redRingMesh.position.z = 0.3;
  cameraHead.add(redRingMesh);

  const faceGeo = createRoundedBoxGeometry(1.95, 1.75, 0.12, 0.32, 4);
  const faceMesh = new THREE.Mesh(faceGeo, darkFaceMat);
  faceMesh.position.z = 1.18;
  cameraHead.add(faceMesh);

  const bezelGeo = new THREE.CylinderGeometry(0.58, 0.68, 0.18, 32);
  const bezelMesh = new THREE.Mesh(bezelGeo, darkFaceMat);
  bezelMesh.position.z = 1.26;
  bezelMesh.rotation.x = Math.PI / 2;
  cameraHead.add(bezelMesh);

  const lensGeo = new THREE.SphereGeometry(0.5, 32, 16, 0, Math.PI * 2, 0, Math.PI * 0.45);
  const lensMesh = new THREE.Mesh(lensGeo, glassLensMat);
  lensMesh.position.z = 1.25;
  lensMesh.rotation.x = Math.PI / 2;
  cameraHead.add(lensMesh);

  const pupilGeo = new THREE.CircleGeometry(0.24, 32);
  const pupilMat = new THREE.MeshBasicMaterial({ color: 0x02050e });
  const pupilMesh = new THREE.Mesh(pupilGeo, pupilMat);
  pupilMesh.position.z = 1.34;
  cameraHead.add(pupilMesh);

  function createTapoSpotlight(xPos) {
    const spotGroup = new THREE.Group();
    spotGroup.position.set(xPos, 0, 1.32);

    const rimGeo = new THREE.CylinderGeometry(0.14, 0.14, 0.10, 24);
    const rimMesh = new THREE.Mesh(rimGeo, spotRimMat);
    rimMesh.scale.set(1.0, 1.0, 1.5);
    rimMesh.rotation.x = Math.PI / 2;
    spotGroup.add(rimMesh);

    const glassGeo = new THREE.CylinderGeometry(0.10, 0.10, 0.12, 24);
    const glassMesh = new THREE.Mesh(glassGeo, spotGlassMat);
    glassMesh.scale.set(1.0, 1.0, 1.5);
    glassMesh.rotation.x = Math.PI / 2;
    spotGroup.add(glassMesh);

    return spotGroup;
  }

  cameraHead.add(createTapoSpotlight(-0.74));
  cameraHead.add(createTapoSpotlight(0.74));

  const ledGeo = new THREE.SphereGeometry(0.048, 16, 16);
  const ledMesh = new THREE.Mesh(ledGeo, ledMat);
  ledMesh.position.set(0, -0.76, 1.32);
  cameraHead.add(ledMesh);
  cameraHead.add(ledLight);

  function createTapoAntenna(xOffset, angleZ) {
    const antGroup = new THREE.Group();
    antGroup.position.set(xOffset, 0.2, -0.4);

    const bladeGeo = new THREE.BoxGeometry(0.14, 1.9, 0.35);
    const bladeMesh = new THREE.Mesh(bladeGeo, whiteMat);
    bladeMesh.position.y = 0.95;
    antGroup.add(bladeMesh);

    const ribMat = new THREE.MeshStandardMaterial({ color: 0xdddddd });
    for (let i = 0; i < 4; i++) {
      const ribGeo = new THREE.BoxGeometry(0.15, 0.04, 0.36);
      const ribMesh = new THREE.Mesh(ribGeo, ribMat);
      ribMesh.position.set(0, 1.2 + i * 0.15, 0);
      antGroup.add(ribMesh);
    }

    antGroup.rotation.z = angleZ;
    antGroup.rotation.x = -Math.PI / 14;
    return antGroup;
  }

  cameraHead.add(createTapoAntenna(1.22, -Math.PI / 5.5));
  cameraHead.add(createTapoAntenna(-1.22, Math.PI / 5.5));

  mainGroup.add(cameraHead);

  // 6. Real-time Cursor Rotation Logic
  let targetYaw = 0;
  let targetPitch = 0;
  let currentYaw = 0;
  let currentPitch = 0;

  // ── Cursor avoidance + click-to-resize ──
  // The camera drifts away from the pointer, and clicking empty page space
  // steps its size through 5 levels and back (1→2→3→4→5→4→…→1).
  const SCALE_LEVELS = [0.26, 0.32, 0.38, 0.46, 0.54];
  let scaleIdx = 2, scaleDir = 1;
  let mouseNX = 9, mouseNY = 9;          // off-screen until the mouse moves
  let avoidX = 0, avoidY = 0;
  let curScale = SCALE_LEVELS[scaleIdx];

  // ── On/off toggle. Off hides the canvas AND stops the render
  // loop, so a visitor who turns it off is not paying for WebGL every frame.
  const overlay = canvas.closest('.lp-camera-overlay');
  const camBtn = document.getElementById('lpCamToggle');
  let camOn = localStorage.getItem('spotit_lp_cam') !== 'off';
  let looping = false;
  function applyCam() {
    if (overlay) overlay.style.display = camOn ? '' : 'none';
    if (camBtn) {
      camBtn.setAttribute('aria-pressed', camOn);
      camBtn.classList.toggle('is-off', !camOn);
      camBtn.innerHTML = camOn
        ? '<i class="fa-solid fa-video"></i><span>Camera on</span>'
        : '<i class="fa-solid fa-video-slash"></i><span>Camera off</span>';
    }
    if (camOn && !looping) { looping = true; requestAnimationFrame(animate); }
  }
  if (camBtn) camBtn.addEventListener('click', () => {
    camOn = !camOn;
    localStorage.setItem('spotit_lp_cam', camOn ? 'on' : 'off');
    applyCam();
  });

  document.addEventListener('click', (e) => {
    if (!camOn) return;
    if (e.target.closest('a, button, input, textarea, select, label, .lp-spec, .lp-fcard, .lp-pipe, .lp-about-card, nav')) return;
    if (scaleIdx + scaleDir < 0 || scaleIdx + scaleDir >= SCALE_LEVELS.length) scaleDir = -scaleDir;
    scaleIdx += scaleDir;
  });
  document.addEventListener('mouseleave', () => { mouseNX = 9; mouseNY = 9; });

  window.addEventListener('mousemove', (e) => {
    mouseNX = (e.clientX / window.innerWidth) * 2 - 1;
    mouseNY = -((e.clientY / window.innerHeight) * 2 - 1);
    const nx = (e.clientX / window.innerWidth - 0.5) * 2;
    const ny = (e.clientY / window.innerHeight - 0.5) * 2;

    targetYaw = nx * 0.85;   // Extended pan angle left & right (~50 deg)
    targetPitch = ny * 0.45; // Pitch tilt up/down (~25 deg)
  });

  window.addEventListener('resize', () => {
    if (!canvas) return;
    camera.aspect = window.innerWidth / window.innerHeight;
    camera.updateProjectionMatrix();
    renderer.setSize(window.innerWidth, window.innerHeight);
  });

  // 7. MULTI-STAGE SCROLL POSITION ENGINE
  let targetScrollRatio = 0;
  let currentScrollRatio = 0;

  window.addEventListener('scroll', () => {
    const totalHeight = Math.max(1, document.documentElement.scrollHeight - window.innerHeight);
    targetScrollRatio = Math.min(1.0, Math.max(0.0, window.scrollY / totalHeight));
    const about = document.getElementById('about');
    if (about) canvas.parentElement.classList.toggle('is-away', about.getBoundingClientRect().top < window.innerHeight * 0.55);
  });

  // 8. Animation Render Loop
  let clock = new THREE.Clock();

  // CONSTANT UNIFORM SCALE EVERYWHERE ON THE PAGE
  const UNIFORM_SCALE = 0.38;

  function animate() {
    if (!camOn) { looping = false; return; }
    requestAnimationFrame(animate);

    const rightMarginX = 4.00; // Far right margin (Sections 2 & 3)

    currentYaw += (targetYaw - currentYaw) * 0.07;
    currentPitch += (targetPitch - currentPitch) * 0.07;

    currentScrollRatio += (targetScrollRatio - currentScrollRatio) * 0.04;

    // ═══ CHOREOGRAPHY PARAMETERS ═══
    const r = currentScrollRatio;
    // Hero resting spot: the right column of the split hero on wide screens,
    // centred under the copy on narrow ones (the grid stacks below 900px).
    const wide = window.innerWidth >= 900;
    const heroX = wide ? 2.05 : 0.0;
    const heroY = wide ? 0.05 : -1.55;
    let posX = heroX;
    let posY = heroY;
    let scaleVal = UNIFORM_SCALE;
    let baseYaw = 0.0;

    if (r <= 0.18) {
      // Hero (Stage 1) -> Features/How (Stage 2 & 3 Right)
      const p = r / 0.18;
      posX = THREE.MathUtils.lerp(heroX, rightMarginX, p);
      posY = THREE.MathUtils.lerp(heroY, 0.0, p);
      scaleVal = UNIFORM_SCALE;
      baseYaw = THREE.MathUtils.lerp(wide ? -0.35 : 0.0, -0.55, p);
    } else {
      // Features and How it works: hold in the right margin. The camera fades out
      // as the dark About band comes in (see the scroll handler), so it never
      // floats over About or the footer.
      posX = rightMarginX;
      posY = 0.0;
      scaleVal = UNIFORM_SCALE;
      baseYaw = -0.55;
    }

    // Pointer in world units on the z=0 plane the camera model sits on.
    const halfH = Math.tan(THREE.MathUtils.degToRad(camera.fov / 2)) * camera.position.z;
    const halfW = halfH * camera.aspect;
    const mx = mouseNX * halfW, my = mouseNY * halfH;
    const dx = posX - mx, dy = posY - my;
    const dist = Math.hypot(dx, dy) || 0.0001;
    const R = 2.0 * (curScale / UNIFORM_SCALE);          // bigger camera, bigger personal space
    let tx = 0, ty = 0;
    if (dist < R) { const push = (R - dist) * 0.85; tx = dx / dist * push; ty = dy / dist * push; }
    avoidX += (tx - avoidX) * 0.08;
    avoidY += (ty - avoidY) * 0.08;
    curScale += (SCALE_LEVELS[scaleIdx] - curScale) * 0.1;
    scaleVal = curScale;

    mainGroup.position.x = posX + avoidX;
    mainGroup.position.y = posY + avoidY;
    mainGroup.scale.set(scaleVal, scaleVal, scaleVal);

    // Apply 3D Rotations (Base facing angle + cursor tracking)
    cameraHead.rotation.y = baseYaw + currentYaw;
    cameraHead.rotation.x = currentPitch;
    cameraHead.rotation.z = -currentYaw * 0.15;

    // Subtle floating animation
    const t = clock.getElapsedTime();
    mainGroup.position.y += Math.sin(t * 1.5) * 0.05;

    // Blinking Green Status LED
    const isBlinkingOn = (t % 1.2) < 0.8;
    ledLight.intensity = isBlinkingOn ? 3.2 : 0.2;
    ledMat.color.setHex(isBlinkingOn ? 0x22c55e : 0x052e16);

    renderer.render(scene, camera);
  }

  applyCam();
})();

/* ── Smooth glide to a section (nav links, "How it works" button) ──
   Scripted instead of CSS scroll-behavior so it always animates and stops just
   below the fixed navbar. Works for "#how" and "index.php#how" alike. */
(function () {
  var NAV_H = 76;
  function glideTo(target) {
    var start = window.scrollY;
    var end = Math.max(0, target.getBoundingClientRect().top + start - NAV_H);
    var dist = end - start, dur = Math.min(1100, 450 + Math.abs(dist) * 0.35), t0 = null;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { window.scrollTo(0, end); return; }
    function ease(t) { return t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; }
    // 16 ms timer steps rather than requestAnimationFrame: same smoothness on
    // screen, and it still finishes if frames are throttled.
    t0 = performance.now();
    (function step() {
      var p = Math.min(1, (performance.now() - t0) / dur);
      window.scrollTo(0, start + dist * ease(p));
      if (p < 1) setTimeout(step, 16);
    })();
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[href*="#"]');
    if (!a) return;
    var url = new URL(a.getAttribute('href'), window.location.href);
    if (url.pathname !== window.location.pathname || !url.hash) return;
    var target = document.querySelector(url.hash);
    if (!target) return;
    e.preventDefault();
    var nav = document.getElementById('pubNav');
    if (nav) nav.classList.remove('open');
    glideTo(target);
    history.replaceState(null, '', url.hash);
  });
  // Arriving from another page with a hash (e.g. login.php -> index.php#about)
  if (window.location.hash) {
    var t = document.querySelector(window.location.hash);
    if (t) setTimeout(function () { window.scrollTo(0, 0); glideTo(t); }, 150);
  }
})();

/* ── SCROLL REVEAL ANIMAION ── */
(function() {
  var els = document.querySelectorAll('.reveal');
  if (!els.length) return;
  var obs = new IntersectionObserver(function(entries) {
    entries.forEach(function(e) {
      if (e.isIntersecting) { e.target.classList.add('visible'); obs.unobserve(e.target); }
    });
  }, { threshold: 0.1, rootMargin: '0px 0px -30px 0px' });
  for (var i = 0; i < els.length; i++) obs.observe(els[i]);
})();

/* ── Nav: transparent over the hero, solid after scrolling ── */
(function () {
  var nav = document.getElementById('lpNav');
  if (!nav) return;
  function sync() { nav.classList.toggle('is-scrolled', window.scrollY > 24); }
  window.addEventListener('scroll', sync, { passive: true });
  sync();
})();
