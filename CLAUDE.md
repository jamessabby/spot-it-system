# S.P.O.T.-IT — Project Context for AI Coding Agents

Read this file fully before making any changes. It exists so you (Claude, or any
agent in Antigravity) don't need the thesis PDF or old chat history re-explained
every session. If something here conflicts with what you observe in the actual
code, **trust the code** and flag the mismatch — this file is a snapshot, not a
live source of truth.

### How to keep this file honest

This document is a **living plan, not a contract**. Sab's thesis advisers and
panelists can and will change requirements — tolerance values, tier logic, DB
fields, even scope — mid-thesis, and that's normal, not a deviation to resist.
When that happens:
- Treat adviser/panelist instructions as **higher priority than anything
  written here**, including things marked "do not re-litigate."
- After implementing a change like that, **update this file in the same
  session** (add a dated note under §9 "Change Log," and edit the relevant
  section directly) so the next session doesn't propose the old approach again.
- If asked to do something that contradicts this file, say so plainly, then do
  what Sab/the panel actually wants — don't silently follow the stale doc.

---

## 0. What this project is

**S.P.O.T.-IT** (Smart Property Object Tracking and Inventory Technology) is an
undergraduate BSCpE thesis at De La Salle University–Dasmariñas (CEAT/DLSU-D),
titled *"An IoT Integrated Surveillance System for Laboratory Item Tracking and
Lost-and-Found Management inside DLSU-D CEAT Laboratory Rooms."* Three
co-authors (Diosana, Pedrozo, Sabio); James/Sab is doing the technical
implementation with AI assistance. Target: May 2026 defense.

It is an IoT-integrated CCTV monitoring system for DLSU-D CEAT laboratory rooms
that detects **item count / presence deviations** using classical computer
vision (background subtraction, frame differencing, ROI-based comparison), logs
events to a centralized database, and surfaces them on a role-based web
dashboard for staff to verify, dismiss, or resolve — plus a lost-and-found
claiming workflow for personal items in lecture rooms.

**It is not** object recognition / identity tracking. The system detects
whether *something is present in a registered zone*, not *which specific item*
it is. This is a deliberate scope decision (see §3a, §8) — don't build features
that imply individual item identification, unless a panelist explicitly asks
for that scope expansion (see adaptability note above).

**Thesis defense / deadline pressure is real.** Sab is in the final stretch.
Prioritize working, defensible, testable code over architectural purity or
speculative features. When in doubt, ask "does this help pass Table 3.5 testing
and the panel defense" before "is this the most elegant design."

---

## 1. Repo layout (restructured 2026-11-20 — see §9)

```
spotit/                         ← XAMPP htdocs root: C:\xampp\htdocs\spotit\
├── index.php                   ← web entry, redirects to pages/index.php
├── .htaccess                   ← security rules; denies every non-web folder below
├── CLAUDE.md                   ← this file (agent context — keep the name)
├── README.md                   ← human-facing overview + folder map
│
├── assets/                     ← PUBLIC static files
│   ├── css/                    ← variables.css (design tokens) + dashboard.css (base, @imports the rest)
│   │   ├── layout/             ← shell.css (sidebar, flyouts, topbar, account menu), public-nav, auth-shell
│   │   ├── components/         ← shared by several pages: components.css (pills, seg-tabs, confirm dialog),
│   │   │                         community.css, notifications.css, skeleton.css, onboarding.css
│   │   └── pages/<page>.css    ← one stylesheet per page (no inline <style> in pages)
│   ├── js/                     ← shared: spotit.js, stream-viewer.js, onboarding.js, skeleton.js, password-rules.js
│   │   └── pages/<page>.js     ← page-only scripts (social-feed, lost-thread, my-posts, landing, signup, claiming-station)
│   └── images/                 ← images and icons
├── pages/                      ← UI pages (PHP that renders HTML). NO SQL here (§2 rule 2)
│   └── partials/               ← guard.php (login/role gate), sidebar.php (nav). Not URL-reachable
├── auth/                       ← backend handlers / API — the ONLY place SQL is written.
│                                 Also the detector's HTTP API (ingest_detection.php etc.)
├── config/                     ← env.php (tracked, no secrets), env.local.php (secrets, gitignored),
│                                 security.php, mailer.php
├── services/                   ← ONE folder per microservice, ONE database each — DO NOT MIX
│   └── auth|monitoring|lostfound|user|community/db.php   (data-access functions only)
├── database/
│   ├── schema/<service>.sql    ← canonical CREATE TABLEs per service DB
│   ├── migrations/NN_name.sql  ← numbered; 01–04 ordered, rest independent (see §7a)
│   └── setup/                  ← fresh-install import: 01 all DBs, 02 rooms + lab items, 03 first admin
│
├── detector/                   ← everything Python (runs on the laptop / lab mini-PC, not Apache)
│   ├── main.py                 ← the detection loop
│   ├── main_classical_only.py  ← archival pre-ML baseline, A/B arm for Chapter 4
│   ├── yolo_detector.py        ← YOLOX-S helper (experimental, §9 2026-11-11)
│   ├── tools/suggest_from_image.py
│   ├── models/                 ← mobilenetv2-7.onnx, yolox_s.onnx, ImageNet labels
│   └── requirements.txt
├── data/                       ← detector config SHARED by PHP (writes) and main.py (reads)
│   ├── detection_mode.json     ← runtime control file main.py mtime-polls
│   ├── room_categories.json    ← Room Monitor display categories
│   ├── rois/<ROOM>.json        ← registered ROI list per room
│   ├── baselines/<ROOM>.jpg    ← reference frame per room
│   ├── metrics/                ← detection_metrics.csv (Nov 2026 evidence, frozen),
│   │                             detection_metrics_v2.csv, ab_events_*.csv
│   └── live_roi_state.json     ← per-ROI state main.py publishes for the dashboard
│
├── uploads/snapshots/          ← detection snapshots + claim selfies (served via auth/snapshot.php)
├── runtime/                    ← control-plane scratch (commands, heartbeats, suggestions)
├── logs/                       ← mail log (MAIL_DRIVER=log) and service logs
│
├── scripts/                    ← Windows .bat helpers: install packages, start detector, open site
├── deploy/
│   ├── windows/                ← NSSM service install/uninstall .ps1 (detector + escalation)
│   └── docker/                 ← Dockerfile, docker-compose.yml, .env.example (build context = root)
├── tests/                      ← php tests/test_*.php, python tests/test_yolo_helpers.py
└── docs/                       ← DEPLOYMENT_GUIDE, TESTING_GUIDE, BUGS, updates, ... (temporary;
                                  nothing at runtime reads it — safe to delete after the defense)
```

**Path rule for `main.py`:** it `chdir`s to the project root at startup (`PROJECT_ROOT`), so every
data path in it (`data/...`, `uploads/...`, `runtime/`) is root-relative no matter how it is
launched; models are resolved from `DETECTOR_DIR`. Launch it as `py -3 detector\main.py <ROOM>`
from the root, or via `scripts\start_detector.bat`.

**Two physical machines' worth of code live in one repo conceptually:**
- `main.py` + the register/capture scripts run on the laptop directly (not through
  a web server), reading an RTSP stream and POSTing to `ingest_detection.php`.
- Everything else runs under XAMPP Apache at `http://localhost/spotit/`.

### 1a. Deployment architecture — two machines, one direction (2026-08-01)

In production this is **not** one machine. It cannot be, and the reason drives a lot of
the code:

```
   CEAT lab (mini-PC, always on)              Hostinger (public URL)
   ┌──────────────────────────┐               ┌────────────────────────┐
   │ main.py                  │ ── HTTPS ──▶  │ PHP + MySQL            │
   │   ← RTSP ← Tapo TC65     │               │ dashboards, claiming   │
   └──────────────────────────┘               └────────────────────────┘
              (server can never call in — NAT)
```

The camera is at a **private address** (`192.168.x.x`) behind the campus NAT. A hosted
server cannot route to it, and the router blocks unsolicited inbound connections anyway.
So detection must run on-premise, and **every exchange has to be started by the
detector.** The server leaves notes; the detector picks them up.

`SPOTIT_DEPLOY` (`config/env.php`, and the matching env var for `main.py`) selects:

- **`local`** — one machine, shared filesystem. Original behaviour: config read off disk,
  MJPEG proxy live, `capture_frame.php` shells out to ffmpeg. This is XAMPP dev **and the
  offline fallback for the defense demo** — keep it working.
- **`remote`** — split. `main.py` polls `auth/get_detector_config.php` and pushes to
  `ingest_live_frame.php` / `ingest_baseline.php` / `detector_heartbeat.php`.
  `tapo_stream.php` returns 501 (it cannot reach the camera, and it pinned one Apache
  worker per viewer, which shared hosting cannot absorb).

**Design note worth preserving:** in remote mode `sync_remote_config()` writes the fetched
config into *the same local files* local mode already reads. The existing mtime-driven
reload path is therefore reused rather than duplicated — the two modes cannot drift — and
those files double as an offline cache, so a network blip degrades the dashboard without
stopping detection.

Full runbook: [DEPLOYMENT_GUIDE.md](file:///c:/xampp/htdocs/spotit/docs/DEPLOYMENT_GUIDE.md).

---

## 2. Hard architecture rules (from README.md — do not violate without adviser sign-off)

1. **Strict microservices.** Every service has its own database. A page/handler
   for one service must not open a connection to another service's DB directly.
   Cross-service reads go through `service_bootstrap.php` helpers.
2. **No SQL in `pages/*.php`.** Pages render UI and call `auth/*.php` handlers
   (via server-side include+function call, or client-side fetch). All queries
   live in `auth/` handlers or `services/*/db.php`.
3. **Auth:** Microsoft OAuth (`@dlsud.edu.ph` domain only) is primary login;
   manual email/password is fallback (same domain restriction, CAPTCHA
   required). Rate limiting: 3 fails → 30s cooldown, 5 fails → 5 min lockout,
   tracked in `login_attempts`. DB role values are `student`, `staff`,
   `admin`, but **`staff` is normalized to `admin` at login** (both
   `login_handler.php` and `microsoft_callback.php`) — there is no separate
   staff dashboard or nav anymore. The thesis only has two real user types:
   admin (lab-in-charge/IT staff/faculty who view the dashboard) and student
   (owners who claim items). Housekeepers who physically verify items don't
   need a web login — they go to the room when alerted. `dashboard-staff.php`
   is kept only as a redirect stub for old links; `_sidebar.php` gates the
   monitoring/admin nav on `$role === 'admin'` only. The `staff` value is
   left in the `users` table itself (no DB/schema change) in case advisers
   ask about it — only the session/routing layer merges it into admin.
   Admin is provisioned only by an existing admin, never self-signup (see §4
   for the bootstrap problem this creates and how to solve it).
   **This rule is now actually enforced (2026-08-22).** It previously was not:
   the signup form offered a "staff" role and `signup_handler.php` accepted it,
   which — via the staff→admin normalisation above — made public signup a route
   into the admin dashboard. `signup_handler.php` now hardcodes `student` and
   **ignores** any submitted role, so putting a role picker back on the form
   cannot silently re-open it. If a panelist ever asks for staff self-signup,
   the normalisation is what has to change, not the whitelist.
   CAPTCHA and CSRF are also real as of the same date — both were UI-only
   before (see BUGS.md §1). They live in `config/security.php`, which
   `config/env.php` loads for every page and handler.
4. **Detection ingestion is API-key authenticated, not session-authenticated**
   (Python has no browser session). Key comes from `SPOTIT_DETECTION_KEY` env
   var / `env.php`, checked with `hash_equals()`.

---

## 3. Detection pipeline — current logic in `main.py`

**Rewritten 2026-07-30.** Template matching was removed from the registered-ROI path; it
survives unmodified in `main_classical_only.py` as the A/B baseline. Rationale and measured
results in [BUGS.md §3](file:///c:/xampp/htdocs/spotit/docs/BUGS.md).

Pipeline per frame, per registered ROI:

1. **Scene stability gate** — frame-to-frame blurred grayscale absdiff. If motion exceeds
   `SCENE_MOTION_LIMIT`, this frame is skipped and all confirmation timers **hold**
   (they are *not* reset — resetting created a false-negative path, since removing an item
   is itself motion; see BUGS.md 2026-07-30 (c)).
2. **Classical change check** (`check_roi`) — absdiff of the ROI against the baseline. Below
   `MIN_CHANGE_PERCENT` the item is unchanged and the frame ends there. This is the classical
   first pass that keeps the ML strictly secondary: on a quiet frame the network never runs.
3. **Dual-template presence test** (`evaluate_roi_presence`) — only on changed ROIs. Scores
   the item's footprint against **two** templates built at calibration time: the reference
   crop ("item is here") and an inpainted reconstruction of the surface beneath it
   ("item is gone"). Yields `PRESENT`, `ABSENT`, or `OCCLUDED`.
4. **Wall-clock confirmation** — `ABSENT` accumulates time; at `MISSING_CONFIRM_SEC` the event
   fires (snapshot + POST to `ingest_detection.php`). `PRESENT` accumulates separately and
   auto-resolves at `RECOVER_CONFIRM_SEC`. `OCCLUDED` freezes both — while the view is blocked
   no evidence accrues either way, which is what makes a motionless hand on the mouse safe.

**Why two templates.** The old test was one-sided — it only asked *"does this look like the
item?"* — so bare desk scored ~0.65 against a crop that was itself mostly desk and won by
default. Giving the removal its own hypothesis to match resolves this without threshold games.

5. **Stuck-occlusion escape** — an ROI that stays `OCCLUDED` **and motionless** for
   `OCCLUDED_MAX_SEC` resolves to `ABSENT`. Added 2026-08-16 because the "item gone" template
   is uninformative for large items (measured `sim_empty` 0.39 present vs 0.41 removed), which
   parked genuine removals in OCCLUDED forever. The motionless condition is load-bearing —
   without it this degenerates into a plain timeout that eventually alarms on a resting hand.

**Current tuning values** (re-verified against `main.py`, 2026-08-16):
```
THRESHOLD = 25              # pixel delta counted as "changed"
MIN_CHANGE_PERCENT = 0.08   # ROI change fraction that triggers the presence test
SCENE_MOTION_LIMIT = 0.20   # frame-to-frame motion above which we hold
SIM_PRESENT = 0.80          # >= this vs "item here" template  -> PRESENT   (was 0.85)
SIM_EMPTY = 0.55            # >= this vs "item gone" template  -> ABSENT    (was 0.65)
MISSING_CONFIRM_SEC = 1.0   # continuous ABSENT time before RED
RECOVER_CONFIRM_SEC = 0.5   # continuous PRESENT time before auto-resolve
FOOTPRINT_MIN_FRAC = 0.03   # item smaller than this fraction of its box -> warn
OCCLUDED_MAX_SEC = 5.0      # continuous STILL occlusion before it counts as absence
OCCLUDED_STILL_MOTION = 0.02  # ROI motion below which it counts as "not moving"
MASS_DEVIATION_MIN_ITEMS = 3  # fewer missing items than this are never a mass deviation
CONTRAST_KEEP = 0.5          # brightness check: share of the item's darkness that must remain (2026-11-30)
CONTRAST_MIN_DIFF = 0.35     # brightness check skipped when the item is within ~1.4x of its surroundings
CLASSICAL_MATCH_THRESHOLD = 0.55  # used only when pipeline == "classical"
```
**Both similarity thresholds were lowered from the 2026-07-30 calibration figures** —
`SIM_PRESENT` for position tolerance (items nudged inside their ROI scored just under 0.85),
`SIM_EMPTY` because weak inpaints on large items never reached 0.65. The measured tables in
BUGS.md §3.1 still record the original calibration and remain the evidence for *why* the
dual-template method works; they are not the shipped numbers. **`main.py` is the source of
truth — re-read it before quoting any threshold in the manuscript.**

`CONSISTENCY_FRAMES` (25) still exists but is **derived** from the wall-clock timers purely to
keep the `live_roi_state.json` contract stable for the PHP dashboard — it no longer drives any
decision. `MATCH_SCORE_THRESHOLD` (0.48 in `main.py`) is dead there and retained only as a
historical marker; the live classical arm uses `CLASSICAL_MATCH_THRESHOLD = 0.55`, which is
`main_classical_only.py`'s own value, so the in-process A/B arm behaves exactly like the
archival baseline. `TOLERANCE_MARGIN` never existed in the code despite earlier versions of
this document.

Tuned for the Tapo TC65. `photos/detection_metrics.csv` records the inputs to every decision
if re-tuning is needed.

**Runtime pipeline switch (2026-08-16).** `detection_mode.json` carries a `pipeline` field
(`gatekeeper` | `classical`) that `main.py` picks up on its existing mtime poll — no restart.
`gatekeeper` is the dual-template + MobileNetV2 path above; `classical` runs
`evaluate_roi_presence_classical()`, the pre-ML template-match baseline, in the same process.
Exposed on Room Cameras' **Detection** dropdown (`pages/room-monitor.php`; the DESK sandbox page that
used to host it was removed 2026-11-25). Classical-only is a demonstration baseline, never a production
setting — switch back to gatekeeper after an A/B run. Switching resets the confirmation timers so a verdict from one pipeline can
never confirm an event under the other, and the active pipeline is burned into the video frame
so screenshots are self-evidencing. Run the two arms **one at a time**: the Tapo allows only a
couple of concurrent RTSP clients, and a refused second client silently drops to `/stream2` at
640×360, which would compare the pipelines at different resolutions without saying so.

### 3a. Open design decision — DO NOT re-litigate from scratch, just implement

This was already worked through with Sab and agreed on. If a future session
proposes reinventing this, point back here first — but if an adviser/panelist
pushes back on it directly, that overrides this note (see "How to keep this
file honest" at the top).

- **Tier-aware pipeline**, matching the thesis's own Table 3.2/3.3 tier system:
  - **Tier 1 fixed lab equipment** (monitor, keyboard, mouse, PC, UPS): skip
    template-match "moved" state entirely. Pipeline should be: scene stable →
    ROI changed? → **MobileNetV2/MobileNet-SSD presence check** (is *any*
    object still visually present in the ROI box, regardless of exact
    position) → if yes, **GREEN**, full stop, no orange/"moved" state. If no,
    start consistency counter → MISSING. Rationale: housekeepers/students
    nudging a monitor after class must never require pixel-perfect
    repositioning to stay green — that's not realistic and would flood staff
    with false "item moved" states after every session.
  - **Tier 2/3/4 personal/lost items** (lecture room logic): keep template
    matching + expanding-search-zone logic, since here "where did it move to"
    is genuinely useful info for recovery, not noise.
  - **Tier 2/3/4 personal/lost items** (backup tracking logic): keep template
    matching logic, since here "where did it move to" is useful info for recovery.
  - **Direct search zone matching**: The expanding search zone (`1.5x -> 2x -> full frame`) template matching was removed to keep the pipeline clean, robust, and mathematically defensible. Template matching uses the direct boundaries of the target ROI box.
  - **MobileNetV2 is a secondary validation gate only**, per the thesis's own
    literature-justified constraint: *"ML is allowed ONLY as a secondary
    validation filter (gatekeeper pattern) on top of the classical pipeline,
    using lightweight MobileNetV2 pre-trained on ImageNet."* It must never become
    the primary detector — classical absdiff/threshold/contour still does the
    first-pass "did anything change" job; MobileNetV2 only answers "is an
    object still there" on the flagged crop. This framing is what makes the ML
    use defensible to the panel (disambiguates repositioning from genuine
    removal; classical pipeline alone cannot).
- **System scope honesty (for the defense):** the system does zone-based
  presence detection, not item identity recognition. If Monitor A is swapped
  for Monitor B in the same registered zone, the system correctly reports
  "present" — that's accurate to Objective 2 ("detect item count deviations"),
  not overclaiming. State this plainly if a panelist asks "how does it know
  which computer is which" — don't try to make the system do something it
  isn't designed to do.

**Status update (2026-07-30):** `main.py` runs the dual-template presence test with real
clock-time confirmation, Snapshot A/B evidence capture, and unregistered state cleanup.

The MobileNetV2 gatekeeper is still in place but is used **differently** than originally
planned, and the change is worth understanding before touching it. It is no longer a
classifier — asking ImageNet to name an 80×60 CCTV crop does not work and never will. It now
supplies a **perceptual similarity metric**: the penultimate 1280-d feature vector
(`onnx_node!mobilenetv20_features_pool0_fwd`), compared by cosine between two crops from the
same camera. Because both crops carry identical blur, that degradation cancels.

This *strengthens* the §3a framing rather than weakening it:
- It never emits a class name, so the §8 no-identity-recognition guardrail holds strictly.
- The classical absdiff gate still decides whether anything changed; the network is consulted
  only on already-flagged crops and never runs on a quiet frame.
- `classical_similarity()` (chroma-only Lab histogram) performs the same three-way decision if
  the model is absent, so detection degrades rather than stopping.

If a panelist asks why ML is needed at all: the classical stage cannot distinguish *"the item
was removed"* from *"someone's hand is covering it"*. Both look like "not the item". The
embedding separates them — measured 0.98 for the item under lighting change vs 0.44 for a
hand. That disambiguation is exactly the gatekeeper role §3a describes.

### 3c. Finalized scope & behavior decisions (2026-07-04 discussion with team)

These were discussed and agreed on by Sab and his groupmate. They are project
requirements now, not open questions. Future sessions should implement against
these — don't re-propose alternatives unless an adviser/panelist explicitly
asks for a change.

#### No cross-room item tracking

- Detection and template matching operate **within a single camera frame only**.
  The expanding search zone (1.5x → 2x → full frame) scans a wider rectangle
  of the *same camera's current image*. There is no matching of items across
  different rooms or cameras.
- If Room 1 has an iPhone 13 and Room 2 also has an iPhone 13, the system
  treats them as completely independent zones. No attempt to correlate or
  identify "which specific iPhone" — that would require object identity
  recognition, which is explicitly out of scope (§8).
- This is a deliberate, non-negotiable scope decision, not a limitation to
  apologize for. If a panelist asks about it, state it plainly: the system
  tracks *presence in registered zones*, not *individual item identity*.

#### Item labeling convention

- **Registered items** (expected to be in the room, entered during ROI
  registration): named descriptively — `computer1`, `keyboard3`, `monitor5`,
  etc. These labels are stored in `rois.json` and the `registered_lab_items`
  table.
- **Unregistered / left items** (detected by the system but not part of the
  room's registered inventory): auto-labeled `object1`, `object2`, etc.
  This is a **dynamic display label**, not a permanent DB column — computed
  on-the-fly by querying unlabeled items in `recovered_items`, ordered by
  `recovered_at`, numbered sequentially.
- **Admin relabeling workflow**: Admin/staff should relabel unregistered items
  with a descriptive name (e.g. "red Jansport bag with keychain") by end of
  day. If unlabeled items exist, the dashboard shows a notification nag.
  When an item is relabeled, it drops out of the `objectN` pool and the
  remaining auto-labels shift down naturally (no renumbering code needed —
  just a `COUNT` query against still-unlabeled items).

#### Claiming flow — owner-initiated, selfie required

1. System detects item missing → flagged RED → staff/admin notified
2. Item is eventually recovered (housekeeper finds it, or it reappears) →
   brought to the dispensing room
3. Staff marks item as available for claiming in the dashboard
4. **Owner** goes to the claiming station (kiosk/device at the dispensing
   window) and opens the claiming page in the web app
5. Owner clicks "Claim" → enters university ID → describes the item →
   **takes a selfie holding the retrieved item** via the web app's webcam
   capture → clicks submit
6. Status changes to **Claimed**

The owner is the one who presses the "Claimed" button — no staff proxy for
this step. This is a deliberate design: the selfie + button press by the
owner creates an undeniable record that the item was physically handed off.
The `claims.webcam_snapshot` column already exists for this.

#### Dual-snapshot evidence trail ("who took the item")

Every detection event produces **two snapshots**:

| Snapshot | Trigger | Purpose |
|----------|---------|--------|
| **Snapshot A** | Item first confirmed missing (consistency counter met) | Evidence of the empty ROI — proves the item was gone |
| **Snapshot B** | ROI changes *again* while item is in RED/MISSING state (someone physically interacts with or removes the flagged item) | Evidence of *who* touched it — supports recovery or theft investigation |

This creates a chain of evidence:
- Housekeeper took it → turned it over to dispensing room → good (normal flow)
- Someone took it → item never reaches dispensing room → **Snapshot B shows
  who interacted with the item + timestamp** → evidence for possible theft

**Snapshot B requires new detection logic in `main.py`:** after an item
enters RED/MISSING state, the system must continue monitoring that ROI.
When it detects another significant change (a person reaching into the
frame, the object disappearing from where it was last sitting), it captures
a second snapshot and logs the timestamp. This is **not yet implemented**
and is tracked as a Phase 2 task.

#### Left-item event log fields

When an unregistered/left item is detected, the system logs:
- Timestamp (detected_at)
- Room location (room_id)
- Detected object label (auto-generated `objectN` or admin-assigned name)
- Notification status (pending → potential → confirmed_missing → etc.)
- Event duration (computed from detected_at to resolution)
- Snapshot image of the item (Snapshot A)
- Snapshot of whoever took it (Snapshot B, when triggered)

These map to existing columns in `spotit_monitor_db.detections` plus the
snapshot files on disk.

#### Storage & hosting plan

- **Hosting:** Hostinger Cloud Startup plan (₱409/mo) — 100 GB NVMe storage,
  PHP + MySQL, deployed at a public URL (not localhost) for the defense demo.
- **Snapshot compression:** All snapshots resized to 640×480 JPEG before
  saving (~50–100 KB each). At 2 snapshots per event × ~100 events/day
  across all rooms = ~20 MB/day = ~600 MB/month. Well within 100 GB.
- **No automatic image deletion.** Snapshots are kept as long as the item
  record exists — owners searching for their items need to see the photos.
  Deduplication: only 1 snapshot per event trigger (not per frame).
- **Data lifecycle (changed 2026-11-28, Sab):** Detected -> Missing -> Recovered (detected
  again) or handed to the Dispensing Room -> **Claimed** by the owner. There is **no donation
  step** any more: the donation page and its purge were removed, and nothing deletes records or
  snapshots automatically. The thesis keeps analytics, logging and the database. Year-end records
  can be exported as CSV (`auth/export_records.php`: confirmed claims, unclaimed items).



#### Camera Hardware — TP-Link Tapo TC65

- **Deployed Camera:** **TP-Link Tapo TC65 (2K / 3MP Ultra-HD)**
  - **Resolution:** 2304 × 1296 pixels (3MP), ~44% more detail than 1080p. Excellent for distant small object / ROI tracking.
  - **Lens & FOV:** 1/2.7" sensor, F1.6 super-aperture lens, ~85°–90° horizontal field of view (ideal for 8m × 10m CEAT lab rooms).
  - **RTSP Native Stream:** Native RTSP streaming (`rtsp://username:password@<ip>:554/stream1` at 2304x1296 15-20fps, or `/stream2` at 640x360).
  - **Night Vision & Lighting:** 98 ft / 30 m IR night vision, F1.6 aperture handles dimmed lab light during projector presentations.
- **Quantity:** Deployed in laboratory rooms.
- **RTSP Feed:** Serves direct RTSP over campus Wi-Fi / local network to `main.py`.

#### MobileNetV2 A/B Accuracy Comparison

- **Purpose:** To defend the use of AI/ML to the panel and provide concrete evidence
  for Chapter 4 (Results). We need to prove that MobileNetV2 is necessary to eliminate
  false positives from shadows, slight nudges, or camera compression noise.
- **Two Parallel Scripts:**
  - `main.py`: The live system with the full pipeline (Classical CV + MobileNetV2 gatekeeper).
  - `main_classical_only.py`: The baseline system with only background subtraction +
    tolerance-zone template matching (MobileNetV2 presence validation code is stripped).
- **Execution:** Both scripts run against the same live stream and `rois.json` configuration.
  For the defense demo, a keyboard nudged a few inches will stay green in `main.py`
  but turn red (false alarm) in `main_classical_only.py`.
- **Metrics:** Compare accuracy using TP/FP/FN/TN rates side-by-side in Chapter 4.

#### Calibration & Database Flood Prevention

- **Problem:** If a lab room is rearranged (e.g., desks moved for summer or cleaning), the
  system would trigger simultaneous "MISSING" alerts for all items. This would generate dozens of concurrent
  unnecessary database entries, snapshot files, and dashboard alerts.
- **Auto-Flood Gate:** In the Python detection logic, if more than **50% of registered ROIs**
  in a single room simultaneously enter the "MISSING" state within 60 seconds, monitoring for
  that room **automatically pauses** — but only when **at least 3 items** went missing
  (`MASS_DEVIATION_MIN_ITEMS`, 2026-11-23); 1–2 missing items are always normal MISSING events. A single system alert is logged: *"Mass deviation detected.
  Room monitoring paused. Recalibration required."* This protects the DB and file system.
- **Web-Based Recalibration Tool (Option B):** Instead of running the command-line Python
  registration tool (`register_roi.py`), the admin dashboard will host a polished, visually-pleasing
  web interface:
  - Admin selects a paused/rearranged room and clicks "Recalibrate".
  - The system requests a fresh camera snapshot from the live RTSP feed.
  - The web page loads this snapshot onto an HTML5 Canvas-based annotation tool.
  - Admin draws/adjusts bounding boxes directly on the web browser.
  - Clicking "Save" updates the backend `rois.json` (or database equivalent) and automatically
    dismisses all stale pending alerts for that room before resuming live monitoring.



### 3b. Bug Diagnosis & Resolution History

The detailed history of past resolved bugs (RTSP orientation issues, constant-red triggers, compression noise, etc.) and their diagnostic root causes has been moved to [BUGS.md](file:///c:/xampp/htdocs/spotit/docs/BUGS.md) to keep this rulebook clean. Refer to that file before debugging repeated issues.


---


## 4. Active / Immediate Fix Targets

The list of active bugs and immediate development fix targets (like setting up real test rooms and the first admin account) is tracked in [BUGS.md](file:///c:/xampp/htdocs/spotit/docs/BUGS.md). Refer to that file to see outstanding bug tasks.


## 5. Active Roadmap & Progress Checklists

The project roadmap, phase-by-phase implementation checklists, and current task progress have been moved to [updates.md](file:///c:/xampp/htdocs/spotit/docs/updates.md) to keep this rulebook lightweight. Refer to that file to check off completed items and see what to work on next.


---

## 6. Tooling — what to use for what

Sab works inside **Google Antigravity** (VS Code-based IDE), switching between
models in the same Agent panel rather than juggling separate apps.

- **Claude (Sonnet/Opus, logged in via Claude Pro subscription)**: primary
  agent for this repo. Default choice for anything touching `main.py`, PHP
  backend logic, database schema, or existing code that needs precise
  reasoning about interdependencies (rotation fix, microservice boundaries,
  tier logic, etc) — this is where Sab's actual thesis code work happens.
- **Gemini (built into Antigravity, no separate login/billing)**: useful for
  isolated, well-scoped, greenfield tasks, or for reading/summarizing large
  swaths of the codebase quickly, where the agent doesn't need deep context
  about the rest of the PHP/Python hybrid codebase. Good default for "cheap
  first pass" tasks to save Claude usage for the harder cross-cutting work.
  Not recommended for cross-cutting changes (anything touching the detection
  pipeline, DB schema, or auth) — those need the fuller context this file
  provides and are worth spending Claude on.
- **Stitch (AI UI design tool)**: useful if new dashboard pages or a redesign
  are needed — generates high-fidelity HTML/CSS starting points fast. Export
  and adapt into the existing PHP page structure and `assets/css/variables.css`
  design tokens rather than treating Stitch output as final.
- **General rule**: don't split one piece of work across both models
  mid-task. Pick Gemini or Claude for a given piece of work based on how
  cross-cutting it is, and finish it there — bouncing a half-finished change
  between models is how context gets lost and bugs like the
  stale-`main.py`-file issue (§3b) happen again.

---

## 7. Conventions / working style for this project

- **Make decisive calls on creative/architectural judgment calls** rather than
  presenting a menu of options — this is a solo-implementer thesis on a
  deadline, not a team design review. State the reasoning briefly, then ship
  the code. (Exception: if an adviser/panelist requirement is genuinely
  ambiguous, it's fine to ask — just don't manufacture open questions that
  aren't actually there.)
- **Always explain *why* a fix works**, not just what changed — Sab needs to
  defend every design decision to a thesis panel, so "trust me" fixes without
  rationale are actively unhelpful even if they're correct.
- **Test steps must be explicit and concrete** (exact file paths, exact SQL,
  exact terminal commands) — Sab is testing on a live XAMPP + physical
  camera/phone setup, not a CI pipeline (see §7a Validation Loop below).
- **Don't silently reintroduce Node.js/Express.** An earlier session scaffolded
  a Node.js/Express backend layer; the project has since pivoted fully to
  PHP/XAMPP/phpMyAdmin. Node.js is not part of the current stack anywhere.
- **RTSP source is a TP-Link Tapo TC65 2K/3MP IP camera** serving native RTSP
  over the local network to `main.py`.
- **Deployment target is Hostinger Cloud Startup** (₱409/mo, 100 GB NVMe),
  not localhost/XAMPP. The defense demo will run against the hosted URL.
  `main.py` will POST to the hosted `ingest_detection.php` instead of
  `localhost`. XAMPP remains the local dev environment only.
- **`capture_ref.py` rotates 90° CCW and rescales 50%** to correct the iPhone's
  portrait orientation; `main.py` must apply the same rotation to live frames
  or the reference/live comparison breaks (see §3b for the full root-cause
  history — this has already happened once, watch for regressions if either
  script is touched independently).

### 7a. Validation loop (no CI/automated test suite exists — this is manual)

Run these after any change, in this order, before considering a fix done:

1. **PHP syntax check** any touched PHP file(s) before testing in-browser:
   ```
   php -l auth/<file>.php
   php -l pages/<file>.php
   ```
2. **DB migrations**, if schema changed. All live in `database/migrations/`. The first four
   are ordered — never skip or reorder them:
   ```
   01_workflow_audit.sql → 02_confidence.sql →
   03_notifications.sql → 04_snapshot_b.sql
   ```
   The rest are independent, but **check which database each targets** — they are not all
   `spotit_monitor_db`:
   ```
   05_room_camera_columns.sql → 06_room_enabled.sql   (monitor; in this order)
   07_accuracy_trials.sql                              (monitor)
   08_email_verification.sql                           (AUTH db)
   09_claims_archive.sql                               (LOST & FOUND db)
   10_post_moderation.sql                              (COMMUNITY db)
   11_announcement_reads.sql                           (COMMUNITY db)
   12_listing_handoffs.sql                             (COMMUNITY db)
   13_room_second_camera.sql                           (monitor; after 05)
   14_camera_no.sql                                    (monitor; after 13)
   15_drop_raw_scores.sql                              (monitor; after 02)
   16_drop_confidence.sql                              (monitor; after 15)
   17_drop_unused_tables.sql                           (AUTH + COMMUNITY dbs; after 01 and 11)
   18_trial_attribution.sql                            (monitor; after 07)
   19_posts_listings_reports.sql                       (COMMUNITY db; after 10)
   20_lost_item_posts.sql                              (COMMUNITY db; after 19)
   21_account_status.sql                               (AUTH db; after 08)
   22_last_seen.sql                                    (AUTH db; after 21)
   ```
   A **fresh install** does not need them: `database/setup/01_create_all_databases.sql` is a
   full export with every migration already applied.
   All are safe to re-run (`IF NOT EXISTS`, or an idempotent `MODIFY COLUMN`).
   Full commands: DEPLOYMENT_GUIDE.md §2.

   **The recurring failure here is schema drift, not ordering.** `accuracy_trials` and
   the `rooms.camera_*` columns were each created by hand in phpMyAdmin and never written
   back, so they existed on the dev laptop and nowhere else; both would have fataled a
   fresh deploy. Both are fixed (2026-08-21). If you add a column through phpMyAdmin, add
   it to the schema file **in the same sitting** — see BUGS.md §1.
3. **Manual browser pass** against the live XAMPP instance
   (`http://localhost/spotit/`) — exact page(s) and click path to hit, plus
   the expected resulting DB row/state, should be spelled out per-fix (see
   §7 "Test steps must be explicit and concrete").
4. **Detection pipeline changes** (`main.py`) — run against the live Tapo
   RTSP stream (or `main_classical_only.py` side-by-side for an A/B
   comparison, per §3c) and confirm the specific ROI(s) affected behave as
   expected across a few real trigger/reset cycles, not just one.
5. **Check `BUGS.md`** before debugging anything that looks like a repeat —
   RTSP orientation, false-positive/false-negative tuning, and snapshot
   cleanup issues have each been root-caused before; don't re-diagnose from
   scratch.
6. **Detection-pipeline changes: follow
   [TESTING_GUIDE.md](file:///c:/xampp/htdocs/spotit/docs/TESTING_GUIDE.md)** — the
   full physical test script (removal, return, nudge, hand occlusion, lighting,
   walk-past, Snapshot A/B, production dual-path), expected console/DB/disk output
   for each, the A/B protocol against `main_classical_only.py`, and threshold
   troubleshooting from `photos/detection_metrics.csv`.

---

## 8. Non-negotiable thesis-scope guardrails (unless overridden by adviser/panel)

- Do not add real object-identity recognition / classification beyond the
  MobileNetV2 presence-only gatekeeper — it would contradict the thesis's own
  stated forbidden-tech boundary and undermine the "ML is secondary validation
  only" defense framing.
- Do not swap the DB/backend stack (currently PHP/MySQL/XAMPP) — this has
  already changed once (Node.js → PHP) and thesis documentation, diagrams, and
  defense materials are now written around PHP/XAMPP.
- Do not merge the 5 microservice databases into one, even if it seems simpler
  — it's an explicit thesis design requirement (Fig. 3.10 database design) and
  part of Objective 3.
- **These guardrails exist to protect thesis defensibility, not because the
  alternatives are technically wrong.** If Sab's adviser or a panelist
  explicitly directs a change here, follow that direction, implement it, and
  update this section to reflect the new reality — don't cite this document
  back at Sab as a reason to resist a legitimate requirement change.

---


## 9. Change Log & Project History

> **Paths in entries dated before 2026-11-20 use the old layout.** Mapping:
> `main.py` etc. → `detector/` · `models/` → `detector/models/` · `rois.json` → `data/rois/DESK.json` ·
> `rois_<ROOM>.json` → `data/rois/<ROOM>.json` · `photos/ref_image[_<ROOM>].jpg` →
> `data/baselines/<ROOM or DESK>.jpg` · `photos/*.csv` → `data/metrics/` ·
> `photos/live_roi_state.json`, `detection_mode.json`, `room_categories.json` → `data/` ·
> `services/*/schema.sql` → `database/schema/<service>.sql` · `services/migration_X.sql` →
> `database/migrations/NN_X.sql` · `pages/_guard.php`, `_sidebar.php` → `pages/partials/guard.php`,
> `sidebar.php` · `md_files/` → `docs/` · `deploy/*.ps1` → `deploy/windows/` · Dockerfile/compose →
> `deploy/docker/` · `assets/img/` → `assets/images/`.

- **2026-12-02 (rule: nothing deletes history — Sab):** stopping a detector, saving / clearing zones,
  archiving a room or resuming after a mass deviation must never delete alerts, logs, notifications,
  claims or snapshots. Swept every DELETE in `auth/` + `services/`: the last offender was
  `auth/reset_recalibration.php` (Room Cameras "Dismiss and resume"), which DELETED the room's open
  pending/potential alerts and its `mass_deviation` log lines. It now closes them as `dismissed` with a
  note, keeps the logs, and writes `monitoring_resumed` (who + how many). Remaining deletes are not history:
  the zone list (`registered_lab_items`, replaced on save/clear), password-reset codes, login-attempt
  counters, a vote toggle, sandbox-only trial rows. Verified on throwaway copies (dropped): alerts 42 -> 42,
  logs 106 -> 107, field-test alerts untouched. Known display-only side effect: an old alert for a zone
  that was later cleared reads as "unregistered item" (event kind is derived from the current zones).

- **2026-12-02 (field-test calibration from the screen recordings; DATABASE_GUIDE):**
  - **Field-test verdict (recordings + frames + DB, every alert checked by eye):** keyboard removals 8/8
    (6 single + 2 together), mice 13 real + 1 pushed out of its box, all caught; 33 long OCCLUDED episodes
    on tested zones were all nudges / hands / people / lights (no missed removal); false alarms only from
    lights off (#19, #20) and the OpenCV-only run (#23-#31).
  - **Lighting hold (per zone), `main.py`:** lights off darkened the desk AROUND the keyboards too; a removal
    never changes the surroundings. |log| brightness shift of a band 5-13 px outside each box
    (`_band_brightness`, `band_ref` at calibration) >= `LIGHT_SHIFT_MAX` 0.30 -> ABSENT held as OCCLUDED,
    stuck-occlusion escape blocked (like the person guard). Measured: lights off 0.56-0.95 on the 3 affected
    zones, 22 real removals median 0.02 / max 0.22. `SPOTIT_LIGHT_HOLD=0` disables. Not in the classical arm.
  - **Lights off, camera-wide (Sab's idea):** median band shift over a camera's zones >= `LIGHTS_OFF_ENTER`
    0.25 (lights off 0.30-0.44; lights on <= 0.03; window-side daylight drift <= 0.14) holds every zone at
    once; after `LIGHTS_STATE_SEC` 2 s the camera is LIGHTS OFF: video banner, heartbeat `lighting=off` ->
    `detector_health()['lighting']` -> yellow banner on that camera's Room Cameras tile (stream-viewer.js,
    hides itself), and `ingest_detection.php action=lighting` logs `lighting_changed` / `lighting_restored`
    (in `MS_LOG_TYPES`). Ends below `LIGHTS_OFF_EXIT` 0.12 for 2 s. Per camera, so the window side keeps
    detecting. Server side verified on throwaway DB copies (dropped), banner checked in Chrome.
  - **Slowdown found and fixed:** on the test laptop one YOLOX-S person check = ~0.83 s alone, ~1.8 s with two
    detectors (resize 2 ms, OpenCV change 5 ms, MobileNetV2 ~40-60 ms per changed zone). The person guard asked
    for it every 0.5 s whenever a zone looked empty/covered — always, with people around — so the loop
    waited: the 0.4 fps of the field test. Live it now runs in a background thread (`YOLO_ASYNC`,
    `_yolo_worker`); safety: MISSING only once a person check of a frame taken after the zone's absent streak
    began (`_absent_onset`) is back. Replays stay synchronous (repeatable); `SPOTIT_YOLO_ASYNC=0` restores
    the old behaviour, `=force` uses it in replay (speed tests only).
  - Regression replay (MLH301/305 synthetic clips, gatekeeper): same 20 zones as before 20/20 caught, 0 false
    alarms; plus 2 zones rescued from LOW VISIBILITY (only when SPOTIT_LOW_VIS=1): caught, 1 hand false alarm
    on the rescued mouse — a known limit of the rescue.
  - **`docs/DATABASE_GUIDE.md`:** every database, table and column, what writes it, real values from the
    field test (alert #13 traced through detections / monitoring_logs / notifications).

- **2026-12-01 (first MLH304 field test, two cameras; detector + status fixes):**
  - Room MLH304 (Computer Laboratory, LEFT 10.134.203.66 / RIGHT 10.134.203.79). Zones: LEFT 12 keyboards
    + 12 mice, RIGHT 9 + 9. **Keep every MLH304 row and snapshot from this day** (Sab presents them):
    detections #13-#45, logs after #50. Backup: `C:\SPOTIT_Test_Backups\MLH304_2026-12-01\` (2K stills,
    baselines + zones, a detector frame every 2 s, events.csv, detector logs, metrics rows, contact sheets).
  - Results (gatekeeper): keyboard removals 6/6 front/middle/back both cameras; nudge, hands, person, walk-past
    no alarm; two-at-once = 2 alerts; **lights partly off = 2 false alarms** (L_keyboard_5, L_keyboard_1 in the
    darkened half) — calibrate from the saved frames 15:00:40-15:02:40. OpenCV-only (15:05:59-15:07:33): many
    simultaneous false alarms, as expected. Mice: every removal caught (up to ~70 s at 0.4 fps), hand/person
    no alarm, a mouse pushed outside its tight box counts as missing (L_mouse_6 #41, R_mouse_5 #43).
  - **Laptop CPU 100%** (two 2K detectors + screen recorder + two live views): 16 -> 3 fps with 21 zones,
    0.4 fps with 42 zones; heartbeats gapped up to 20 s. The lab PC must not double as recorder/viewer.
  - **Start detectors only after the laptop is on the cameras' Wi-Fi**: a stream1 timeout at start falls
    back to stream2 (640x360) for the whole run; switching the detector off/on fixes it.
  - **Bug fixed, `auth/get_room_status.php`:** the Room Cameras status poll closed every open alert whose zone
    was not `is_missing` in the live state file at that instant, including OCCLUDED, so alerts #19-#22 closed
    seconds after opening with no log and no Snapshot B. Now read-only; only the detector (`item_recovered`)
    or staff close alerts. Mouse run after the fix: 14 alerts, 14 recovered logs, 14 Snapshot A + B.
  - **LOW VISIBILITY off for website-started detectors** (`SPOTIT_DETECTOR_LOW_VIS`, config/env.php, default '0';
    passed as `SPOTIT_LOW_VIS` by `detector_launcher.php`) — Sab wants to see how far rows behave. When on,
    main.py now keeps a low-visibility ROI monitored if its brightness contrast is strong
    (`LOW_VIS_CONTRAST_RESCUE` 0.60 in |log|, `SPOTIT_LOW_VIS_RESCUE`); measured middle-row keyboards 0.41-0.51.
    `main_classical_only.py` untouched.

- **PENDING ON HOSTINGER (as of 2026-11-30):** migrations **20, 21, 22** have NOT been run on the hosted
  databases yet (Sab's decision: later). Run them in order before deploying this code there; 21 and 22
  target the AUTH db, 20 the COMMUNITY db. Local XAMPP already has all three.

- **2026-11-30 (cleanup + full data-flow re-check):** Every table in the five DBs is still used
  (22 tables, none dropped); no test DBs left. Removed (no reference anywhere): `auth/get_recovered_items.php`,
  `pages/recovered-items.php` (redirect stub, no stored link used it), `assets/css/pages/admin-audit.css`,
  `assets/css/pages/signup.css`, `assets/images/icons/camera-offline.svg`; all `[data-theme="dark"]` CSS,
  the theme-picker and legal theme-button styles; local leftovers (not in git): detector `__pycache__`,
  old Auto-detect request/result in `runtime/`, the detector's `*_registered_N.jpg` scratch copies, Nov 23
  home-test Snapshot A files no row points at, one avatar of a deleted account. **Kept on purpose:**
  brand SVG sources (`assets/images/brand/`), `auth/relabel_detection.php` (§3c relabel workflow; no page
  calls it yet), `auth/log_sandbox_trial.php` + `accuracy_trials` (trial recording; no page calls it yet),
  `pages/dashboard-staff.php` (login's `staff` route). End-to-end check on throwaway copies of the five DBs:
  65/65 (found-item post → approve → receive → claim → approve → hand-over; detector event → recovered;
  lost-item post; Analytics / System Logs / Audit Log; Online now + privacy; 28 pages for both roles load
  without PHP warnings). `database/setup/` imports cleanly (22 tables, `last_seen_at`). Copies dropped,
  test uploads deleted, detection_mode.json restored.

- **2026-11-30 (account menu, light theme only, Settings, "Online now"; migration 22):**
  - Account menu (profile photo) = Profile, Settings, Sign out. Notifications stay on the bell;
    **My Posts moved into the Social Feed sidebar group** (admin and student).
  - **Dark mode removed (Sab):** no theme switch anywhere; pages no longer read `spotit_theme`,
    and `spotit.js` forces light and clears an old saved choice. The `[data-theme="dark"]` CSS rules
    are still in the stylesheets, unused.
  - **Settings:** Display tab removed; its tour button is the new **Help** tab. Privacy has one real
    switch, "Show me in Online now" (`privacy_show_status`). **University IDs are never shown to other
    students:** the "Show my University ID" switch and two other privacy switches that nothing read are
    gone, and `save_settings.php` no longer accepts those keys or `ui_*` / `ui_theme`. Account details
    use the body font. The System tab and its script are admin-only (the endpoint also refuses others).
  - **Online now (Social Feed side column):** every signed-in page checks in every 30 s while visible
    (`spotit.js` → POST `auth/presence.php`, CSRF) and sets `users.last_seen_at` (**migration 22**, auth
    DB). `GET presence.php?list=1` = active accounts seen in the last 90 s (`AU_ONLINE_WINDOW`), name +
    role + photo only, minus people who switched the setting off (`up_hidden_online()`); the feed polls it
    every 5 s. Verified: CSRF required, anonymous 401, a student appears for the admin, disappears after
    hiding, still sees themself.
  - Guided tours: admin and student steps describe the current sidebar and end on the account menu.
  - Camera Setup's room list has no lead text or New room button (Room Cameras keeps them).
  - Not changed, worth knowing: the Notifications and Security switches in Settings are saved but no
    code reads them yet, and students see admin-only items there (Detection Alerts etc.).

- **2026-11-30 (latest: top bars carry the title only; Sab's round):** page buttons moved out of the
  top bar into a `.pg-bar` row at the top of the page (description left, button right; `dashboard.css`):
  Room Setup, Room Cameras / Camera Setup list, Surrender Log (in its search row), Claiming Station,
  Announcements, Inventory Monitor (both views), Settings. Records pages: the "Live · updated" status
  sits in that row, the Audit Log's System Logs button is gone (linked in its description).
  **New buttons go in the page, not the top bar.** Room Setup: camera lines are a fixed grid so
  addresses, detector states, baselines and zones line up. Lost & Found and Social Feed lost the heading
  that repeated the top-bar title. Social Feed: posting rules + how the feed works are shown once per
  sign-in (`$_SESSION['sf_rules_seen']`; refresh hides it, sign-out clears it); the two permanent
  side boxes repeating them are removed; "I don't remember" is a drawn checkbox.

- **2026-11-30 (later: Audit Log redesigned):** summary strip (actions today / 7 days / 30 days,
  people who acted, busiest area), one card per person (profile photo from the user service via
  `up_profile_photos()`, role, action count, a bar of the kind of work by area, last action), area key,
  and a day-grouped timeline (Today / Yesterday / dates, sorted by time on the page) with a coloured
  marker per area: alert reviews orange, Lost & Found green, rooms & cameras blue, accounts purple.
  Area chips, search, click a person to filter. Data: `ms_records_audit_stats()` + `view=audit`
  (now also `summary`, `people[].groups/photo/role`, `q`). Checked on a seeded throwaway copy (dropped):
  desktop, dark, phone, person filter, area filter.

- **2026-11-30 (detector: brightness check + stillness-timer fix; three-method replay of the lab frames):**
  - **Method:** Sab's four Tapo app screenshots (MLH301 + MLH305, two views each) cropped to the video,
    scaled to 1152x648, turned into 10 fps clips at native 2304x1296 (the detector halves frames; a
    1152x648 clip correctly trips RECALIBRATION REQUIRED). Per zone: nudge 3 s, moving hand + arm 3 s,
    removal 8 s (item replaced by a plane fit of the surrounding desk), put back; plus 4 s of the whole
    room at 80% brightness. Replayed through the real `detector/main.py` (SPOTIT_SOURCE, SPOTIT_PIPELINE
    pinned), scored from its state changes: MISSING = ABSENT held 1.0 s. Scripts were in the session
    scratchpad, not committed. **Simulated removals — pre-deployment validation, not field evidence.**
  - **Before any fix (24 zones, 4 mice greyed out as LOW VISIBILITY):**
    OpenCV only: removals 24/24 (1.1 s) but false alarms on 21/24 nudges and 24/24 hands.
    OpenCV + MobileNetV2: 17/20, 0 false alarms, mean 3.8 s, MobileNetV2 on ~11-16% of zone checks.
    YOLOX-S: 16/20, false alarms on 3 nudges, 9 hands, 4 lighting changes (it loses the object under
    a hand or in dimmer light; no COCO class for PC units / instruments, which fall back to MobileNetV2).
  - **The 3 misses were dark items on light desks** (a monitor, a black power supply, a keyboard):
    MobileNetV2 sees a flat black panel and flat grey desk both as "featureless" and kept PRESENT, and
    the power supply's verdict flickered ABSENT/OCCLUDED so the stuck-occlusion timer never finished.
  - **Fix 1, brightness check (`SPOTIT_CONTRAST_GATE`, on):** calibration records contrast = item
    brightness / median brightness of an 8 px ring around the box. PRESENT also needs
    |log(live/ref)| <= 0.5 * |log(ref)| (half the darkness kept); skipped when |log(ref)| < 0.35. A ratio
    against the item's own surroundings, so room lighting cancels. It only withholds PRESENT (like the
    texture check); OCCLUDED / stuck-occlusion rules decide the rest, so a hand cannot alarm by it.
  - **Fix 2, stuck-occlusion timer:** only a PRESENT frame resets it; ABSENT frames hold it (do not add).
    Movement in the box, the texture safeguard and the person guard still reset it as before.
  - **After:** OpenCV + MobileNetV2 20/20, still 0 false alarms (nudge, hand, lighting), mean 4.2 s.
    Keyboard removed with a monitor stand left inside its box: caught ~6 s before and after (the
    texture check identifies keys; the stand has none).
  - Mice: 4/4 LOW VISIBILITY at this distance (here/gone similarity ~0.80) — a documented limit.
  - `main_classical_only.py` untouched. **Not verified on the live cameras** — next lab day.

- **2026-11-30 (Records section live; landing page; top bar; logging gaps; comment clean-up; no migration):**
  - **Records = one live data source.** `auth/records_data.php` (admin, read-only, JSON) serves
    `view=analytics` (monitoring + Lost & Found + posts figures), `view=logs` (monitoring_logs, filters
    group/room/q, `since=<id>` for new rows only) and `view=audit` (only actions by people, plus
    per-person counts for 30 days). Queries in `ms_records_*` (services/monitoring), `lf_records_stats`,
    `cm_records_stats`; one table of every event type with a plain label, group and person-or-system:
    **`MS_LOG_TYPES`** (services/monitoring/db.php) — add new event types there. Pages poll it while
    open (Analytics 10 s, System Logs / Audit Log 5 s, paused in hidden tabs), so new detections,
    claims and reviews appear without reloading (checked in Chrome: a detection sent through the
    detector API showed in System Logs and raised Analytics' open-alert figure within seconds).
  - **Analytics** (was SQL in the page, frozen at load) and **System Logs** (was a placeholder that never
    loaded) rebuilt; System Logs holds the year-end **Export records** buttons (claims, unclaimed items,
    detection log). **Audit Log** (`admin-audit.php`) was fake data (hard-coded figures, "Umbrella 6",
    heatmap, System Health) — now who-did-what only; heatmap and System Health removed. Sidebar
    "Analytics & Audit" -> "Analytics". Average time-to-resolve is NOT shown: there is no resolved-at
    column and `updated_at` moves on later reviews, so the figure would be wrong.
  - **Logging gaps closed:** sign-in, account created, email verified and password reset now record who
    (`triggered_by`); a found-item post logs `listing_submitted`; a staff status change writes ONE line
    (it wrote two: the change and its Lost & Found outcome) — `update_event_status.php`.
  - **Deep check** on throwaway copies (dropped, test uploads deleted, detection_mode.json restored):
    student found-item post -> admin approve -> received at Dispensing Room -> student claim -> approve
    -> hand-over with photo; detector-API detection -> staff "recovered"; lost-item feed post; every
    step's DB state, notifications, Analytics figures, System Logs entry and Audit Log name — 31/31.
  - **Top bar:** the account button is the profile photo only (initials if none); name, email and role
    are in its menu. Sign-in loads the photo into the session (`ms_set_session`), removing it clears it.
  - **Landing page (`index.php`, `index.css`, `landing.js`):** plain copy in the footer's tone; outdated
    claims removed ("background subtraction · contour count"); colour bands per section; features as a
    divided list, how-it-works as a 4-step timeline, About as a dark band; no em-dash rule before
    labels; no stock icons — each slot shows `assets/images/icons/landing/<name>.svg` if uploaded
    (monitoring, alerts, dashboard, claiming, capture, detect, alert, return), else nothing. The 3D
    camera now stays in the right margin and fades out at About (its % keyframes glided across the
    shorter sections).
  - **Comments:** dated history notes ("(2026-11-23)", "Until 2026-08-22 …", "used to …") removed from
    website code (pages, auth, services, config, assets) and rewritten as plain present-tense reasons;
    only comment lines changed (lint, 57 page scripts, unit tests 51+26+21 pass). History stays here
    and in git. `detector/` comments not touched.

- **2026-11-28 (Donation removed; Room Setup + Camera Setup finalized; setup actions logged; no migration):**
  - **Donation & Retention is gone (Sab: the thesis keeps analytics, logging and the database only,
    no donation).** Deleted `pages/donation.php`, `auth/process_donation.php`, the sidebar link;
    `get_recovered_items.php`'s `donatable` filter became `unclaimed`. `export_records.php` stays
    (no page links it yet; the Records round gives it a home): `dataset=unclaimed` now means items
    nobody has claimed (`recovered`, plus old `unclaimed_archived` rows). §3c's lifecycle
    "Claimed or Unclaimed -> Donated" and the donation page paragraph no longer describe the
    system; the manuscript must drop them too.
  - **Nothing in the setup pages destroys records any more.** Room Setup's Delete now ARCHIVES the
    room (`delete_room.php`: is_active = 0, is_enabled = 0; detections, zones, logs kept; adding the
    same code restores it, `add_room.php` also re-enables it). It used to hard-delete the room with
    all its detections and logs. Camera Setup's "Reset System" (deleted the room's detections and
    logs) is now **Clear zones** for the chosen camera only (`reset_room_state.php`, history kept).
    "Clear Snapshots" (deleted every evidence and claim photo of every room) is removed from Camera
    Setup and Room Monitor, and `auth/clear_snapshots.php` is deleted.
  - **Setup actions are logged** to monitoring_logs via `ms_log_action()` (services/monitoring/db.php):
    room_added, room_edited, room_archived, zones_saved, zones_cleared, baseline_captured /
    baseline_requested, detector_started / detector_stopped (room_enabled / room_disabled already
    were). **System Logs (`pages/system-logs.php`) is a placeholder that never loads** (it has no
    endpoint) — first item of the Records round.
  - **Room Setup** rebuilt as one table: each camera on its own line with its own detector state,
    baseline + zone count per camera, last calibrated, a "Zones" link to Camera Setup and a menu
    (Edit / Take out of service / Archive, Confirm-Go back dialogs). The room flag says why it is not
    watching: "Needs zones" (none registered) vs "Paused" (zones exist, monitoring_status inactive =
    paused after a mass deviation). Removed the stale "detector reads camera 1 only" note.
  - **Camera Setup** synced with the detector: the zone list and the overlay on the live view show
    the chosen camera's zones only (`ms_room_zones()`; the page used to list both cameras' zones,
    with its own SQL, and draw them all on one camera's video); the baseline-age warning reads that
    camera's baseline (it read camera 1's for camera 2); shows the detection method from Settings.
    Old tier badges ("T1 (DNN)"), "Production Level" labels and the gradient button styles are gone.
  - Verified on throwaway copies (dropped) with a test room ZZH901 (files removed): add, edit, zones
    for both cameras, clear camera 2's zones (detections kept), out of service, archive (shows under
    Archived, history kept), every action's log line; lint, scripts, unit tests; 1280-1600 px.

- **2026-11-28 (Claiming Station rebuilt, Surrender Log = the one hand-in form, 403 page; no migration):**
  - **Students on admin pages** now get `pages/403.php` ("Authorized personnel only", HTTP 403, same
    card as the 404, button back to their dashboard) from `spotit_require_admin()`; it used to
    redirect to the student dashboard. Overview and Camera Setup switched from `ms_require_role()`
    (which sent students to the login page) to the guard. Anonymous visitors still go to sign-in.
  - **Claiming Station** (`claiming-station.php` + `assets/js/pages/claiming-station.js`, own CSS):
    figure strip (waiting for review / approved, owner not here yet / claimed today), claim requests
    with underline tabs as links (`?tab=`), one **Hand over** pop-up: claim facts + item photo, two
    required checks (ID matches, description matches), required webcam photo, optional note ->
    `complete_claim.php`. Removed: the 4-step on-page flow and its Step 1 item browser (a dead end:
    an item without a submitted claim could never be completed), the tier badges, the fake
    "recorded locally (offline)" success when the request failed (nothing synced it), the second
    hand-in form, the native `confirm()`. `lf_claims_for_tab()` also returns `snapshot_path`.
  - **Surrender Log** is the one place to record a hand-in (the Claiming Station's "Record a hand-in"
    opens `surrender-log.php?new=1`): search + one table (received, item, handed in by + role +
    student no., where found, condition, received by, status) and the full paper-slip form
    (item, condition, description, room, exact spot, name, student no., student/staff/faculty).
    `get_surrender_logs.php` also returns item name, room, student no. and role.

- **2026-11-28 (Sab's UI round + wording; display only, no migration, detection untouched):**
  - **Words (Sab):** *Recovered* = an item seen missing, then detected back (the log row is
    rewritten to recovered). *Claimed* = handed back to its owner. "Lost & Found" (the title) =
    the Claiming Station + recovered items; there is **no separate "Found items" concept**. The old
    `recovered-items.php` register (duplicated Lost & Found + Claiming Station, never loaded its
    list) is retired: sidebar link removed, the file now redirects to `claiming-station.php`.
    Student dashboard reads "Browse / Search Lost & Found", "New in Lost & Found", "How to Claim an
    Item"; landing "Items left behind go to the Dispensing Room"; Claiming Station step 1 "Find the
    Item"; Profile "Items Claimed" (it counts claims). The unregistered-item "Recovered" prompt/log
    say "found again → Dispensing Room" (`ms_action_prompt`; tests updated). DB names unchanged.
  - **Inventory log statuses:** `pending` / `potential` / `confirmed_missing` all **display** as
    "Missing" (`MS_INV_STATUS`); filter = Everything / Missing (still open) / Recovered / Dismissed;
    export takes `status[]=open`. **The database keeps the three stages on purpose** — the
    detector posts `pending` and the 30/60-min escalation (manuscript stages) moves events on; Sab
    asked to "adjust the database" too, not done for that reason (say so if asked again).
    Equipment filter removed from the page; more space + a divider before "Event log · All".
  - Overview: Recent detection activity = **Today** (relative, "9 min ago") and **Yesterday**
    (clock time) only (`ms_overview_recent_events(..., true)`).
  - Camera tags are neutral grey everywhere (Overview, Alerts, Inventory); only Camera Setup keeps
    yellow/red, because there it matches the zone colours drawn on the video. On the Overview a
    camera whose detector is off has a **red outline** on its tag instead of "Detector off" text.
  - Room cards (`partials/room-list.php`, also Inventory): Cameras shows the number only ("2");
    footer = "Open live feed" left, Detector switch right.
  - Room Cameras / Camera Setup tabs are **Online / Offline / Archived**: out-of-service rooms
    (`is_enabled = 0`) are listed in Offline after the rooms in service, with an "Out of service"
    label and "Put back in service" instead of the Detector switch (`?show=inactive` → Offline).
    The difference is still real (out of service releases the camera address so the camera can
    move to another room, and the detector cannot run); only the tab was merged.
  - Overview room line: "No active cameras · Paused" / "1 of 2 cameras active" (was "0 of 2
    reporting · monitoring paused").
  - Lost & Found "At the Dispensing Room" lists only items still there (`lf_recovered_board`:
    recovered + pending_claim); claimed items are back with their owner. Chips: All / Available /
    Claim in progress (the "Claimed" chip is gone).
  - Pop-ups: a box laid out as `.modal-head` + `.modal-body` now scrolls its body only
    (`dashboard.css`, end), so the scrollbar stays inside the rounded card and the header stays.
  - Alerts overview: lead text top-left; a detector that is simply off shows no "Detector off"
    text (plain card); a running room gets a light green outline; "Last event" sits just above
    the footer on every card.
  - User Management: Archived · Banned figure and the Sign-in column removed.

- **2026-11-27 (User Management = real account admin; migration 21):** `pages/user-management.php`
  lists every account (summary strip, search by name/email/university ID, role + status filters) with a
  per-row Manage menu: **Archive** (cannot sign in, everything kept), **Ban** (reason required),
  **Restore access**, **Delete** (erases name, email, ID, password, Microsoft link, profile + photo;
  the row stays because claims/posts/notifications in other service DBs point at its id, and claims
  are an audit record per §3c), **Make admin / Make student**. Endpoint `auth/manage_user.php` (admin +
  CSRF) re-checks every rule: never your own account, never the last active admin, deleted accounts
  are final; each action is logged to `monitoring_logs` as `account_admin`. **Migration 21** adds
  `users.account_status` (active|archived|banned|deleted) + `status_reason/by/at`; `is_active` is kept
  equal to `account_status = 'active'`, so every existing sign-in check works unchanged. Sign-in now
  says *suspended* (banned) or *archived* instead of the generic "inactive". A user's own "Delete
  account" now records `archived` (restorable). **Sign-out at once:** archive/ban/delete/role change
  add the id to `runtime/revoked_users.json`; `config/env.php` empties such a session on its next
  request; `ms_set_session()` (sign-in) and Restore remove the id. Queries in `services/auth/db.php`
  (`am_*`). The Manage menu is `position: fixed` so the table's scroll box cannot clip it. Verified
  on throwaway copies (dropped): every action + rule, CSRF/student refused, a banned student's open
  session bounced to sign-in, filters, real clicks in Chrome (confirm dialogs, ban without reason
  refused); read-only load on the real DB. **Not verified:** the new sign-in messages through the
  real form (needs Turnstile). **Hostinger:** run migrations 20 and 21.

- **2026-11-27 (later: detection method in Settings, flyout fix, shared design pass):**
  - **Detection method → Settings → System** (admin): OpenCV only · OpenCV + MobileNetV2 (default) ·
    YOLOX-S. It is ONE value for every detector (`detection_mode.json` "pipeline"), so it no longer
    sits in Room Monitor's per-room "More" menu, which now shows it read-only with "Change in Settings"
    (`settings.php#detection`). Light methods switch on click; YOLOX-S asks first (heavier on the lab
    PC; experimental, names classes). Same endpoint (`toggle_detection_mode.php`). Note: the YOLO
    option is **YOLOX-S** (OpenCV dnn), not YOLOv8 — v8 would need PyTorch/Ultralytics.
  - **Test trials:** Sab clarified only the sandbox page was meant to go; trial infrastructure
    (`log_sandbox_trial.php`, accuracy fields, Analytics card) stays for lab testing.
  - **Sidebar flyout stuck open (fixed):** `:focus-within` kept a clicked group's flyout open while
    another was hovered. Now `:has(:focus-visible)` (keyboard only) and hovering a group closes the
    others (`spotit.js`, desktop > 800 px). Checked with real mouse events in Chrome.
  - **Shared design pass** (one marked block at the end of `dashboard.css`): buttons .64→.76 rem
    (small) / .70→.80 rem, body font, no wide tracking; no perpetual red blinking (`.badge-alert`,
    red status-pill dot); `.stat-grid` = one divided strip, serif numbers, no icon tiles (8 older
    pages); cards without drop shadow; quieter table headers. Inventory camera tags match the others.
    Room Setup shows a stopped detector as grey "Detector off" (was red "Detector Offline").
    All 30 admin + 9 student pages clean, no sideways scroll, unit tests pass.
  - `pages/user-management.php` was a placeholder that never loaded users; rebuilt the same day (next entry).

- **2026-11-27 (Admin Overview rebuilt as a command centre; lost-item posts name a room; migration 20):**
  - **Overview (`pages/dashboard-admin.php`, own `assets/css/pages/dashboard-admin.css`, `.adm-*`
    classes so shared `dashboard.css` is untouched):** greeting + Review alerts; four figures from
    `ms_overview_kpis()` — detection events today, rooms in service, open detection alerts, awaiting
    staff review — **scoped like the Alerts page** (rooms with is_active + is_enabled, never DESK). The
    old cards counted open/review events in every room incl. out-of-service ones, so they could disagree
    with Alerts; `ms_dashboard_kpis()` is unchanged for any other caller. **Room monitoring overview**:
    every room in service, each camera on its own heartbeat (`detector_camera_status` +
    `detector_camera_condition`, "n of N reporting") — the old list judged two-camera rooms by camera 1
    only (`ms_room_connectivity_status`). **Needs attention**: newest open events, then real camera
    faults (camera offline / reconnecting; a detector switched off is idle, not listed), max 4.
    **Recent detection activity**: newest 5 (`ms_overview_recent_events`, with camera side and item
    name); full history = Inventory Monitor. Removed from the Overview: the 20-row event log with tabs,
    Today's Timeline (System Logs has it; nothing deleted), the page's old notification panel (the
    global bell replaced it) and fake countdown timers. **Year-end export moved to Donation &
    Retention** ("Export records first", same `auth/export_records.php`). Event pop-up kept (openEventModal,
    `?event=` deep links, review + status actions); its "Detection Timeline" now shows the event's
    real times (was hard-coded 14:03:44…), "Detection Method" (a fixed, inaccurate string) became the
    event's camera (`get_detections.php` now also returns `camera_count`), actions use Confirm / Go back.
  - **Layout polish (same day, Sab: "looks cropped"):** room rows had fixed column widths wider than
    the panel at ~1127 px, and `overflow:hidden` clipped the Open room buttons. The Overview now
    sizes by **container queries** (`.adm` = content area, `.adm-rooms` / `.adm-recent` = their
    panels), not the window, because the sidebar and the Needs-attention column change the space
    available. Checked by measuring every element against its panel at 12 widths (390–1920 px):
    nothing outside a panel, no sideways scroll, no wrapped figure labels above phone size.
  - **Figures = one strip (Sab's pick):** the four KPIs are one bordered panel split by dividers, label
    above number, no icons; colour only when it means something (open alerts > 0 red, awaiting review
    > 0 orange, with a top edge), zeros stay neutral. Camera count dropped from the room line (the
    camera column already shows it); camera statuses align in one column (fixed tag column).
  - **Lost-item posts (Social Feed):** a third post type "Lost item" with "Last room you left it in"
    (only codes containing MLB / MLH, spaces ignored, suggestions from the rooms list) or "I don't
    remember". `forum_posts.category` gains `lost_item` (**migration 20**, community DB, applied
    locally, re-runnable; schema + setup files updated); the room goes in `item_location`
    ('UNKNOWN' = not remembered). The card reads "Lost item · Last seen in MLB101". The room's
    Alerts page lists such posts from the last 30 days under "Student reports" (`cm_room_lost_reports()`),
    not counted as alerts; building-only ("MLB") or unknown rooms are not tied to a room.
  - Not done on purpose (Sab: only if needed for the thesis): logging baseline captures / detector
    start-stop into Inventory Monitor — System Logs already records them.
  - Verified: KPI numbers vs DB on seeded test copies (dropped), per-camera status incl. a simulated
    camera fault, deep link + Recovered via the pop-up, export from Donation, lost-item rules (valid,
    "mlb 101" → MLB101, bad code, blank, don't remember) and the Alerts listing; 30 admin + 9 student
    pages clean; unit tests 51+26+21; desktop, phone, dark.

- **2026-11-26 (Recovered events: Snapshot B = the frame of the item back — Sab's decision):**
  `main.py` `post_item_recovered(label, frame)` now saves `{label}_recovered.jpg` when an item is
  confirmed back (the same moment it already auto-resolves; **detection logic unchanged**) and
  uploads it with the `item_recovered` report. `ingest_detection.php` stores it as that event's
  `snapshot_path_b` (file `{date}_{id}_b_*`, so `uploads/.htaccess` keeps it private), **replacing**
  the earlier "who touched it" frame for recovered events; a report without a picture behaves as
  before. So Snapshot B now means: open/dismissed = later interaction (thesis §3c), recovered = item
  back. The Alerts Details window and Inventory previews label it accordingly. Staff "Recovered" via
  the button takes no picture (B stays whatever it was). Verified on a throwaway DB (B replaced,
  403 direct, 200 via snapshot.php, old report unchanged). **Not verified with a live camera:** run
  a removal + return in the next testing phase and check Snapshot B in Alerts → Recovered.
  **Manuscript:** update the dual-snapshot description (§3c) if it is quoted.

- **2026-11-26 (Philippine time everywhere, browser included; small Alerts/Inventory trims):**
  - PHP (`date_default_timezone_set('Asia/Manila')` in env.php) and every DB connection
    (`SET time_zone = '+08:00'`) were already PH. The gap was the browser: server times
    ("YYYY-MM-DD HH:MM:SS", no zone) were parsed as the viewer's local time and clocks used the PC's
    zone. `assets/js/spotit.js` now has `SPOTIT_TZ`, `spotitParseTs()` (reads server times as +08:00),
    `spotitDayKey()`, and a shim that gives every `toLocale*String()` without a timeZone
    `Asia/Manila`. Parse sites switched: countups, `spotitTimeAgo`, notifications Today/Yesterday,
    settings, surrender log, Lost & Found datetime inputs; login clock explicit. Verified with the
    browser forced to America/New_York: an event shows 12:16 AM (old code: 1:16 PM).
    **Use `spotitParseTs()` for any new server timestamp in JS.** Not changed: `main.py` uses the lab
    PC's clock for file names/CSV only (DB times come from MySQL NOW()); php.ini says Europe/Berlin
    but env.php overrides it for every page and handler.
  - Alerts room page: the pause / detector-stopped notices and the Active / Awaiting review /
    Recovered row are removed (Sab); `ms_room_pause_cause()` deleted with them.
  - Inventory log: "Open for" column removed; Evidence shows snapshot previews (A = item gone,
    B = later interaction, tagged only when both exist) that open full size.

- **2026-11-26 (Room Monitor + Inventory Monitor redesigned — Sab's briefs; display only):**
  - **Room Monitor (`room-monitor.php?room=`):** topbar = "Room Cameras · Live view" (like Alerts);
    room name/code/floor/cameras + detector and paused chips in a header panel with View / Detector /
    Calibrate / More. Detection method, "Show on video" + categories and the timer-speed toggle moved
    into More (same ids/handlers). Four KPI cards → one "Room status" list (same `stat*` ids;
    Overall = Paused > Attention required > Normal from monitoring_status + status). Room Info card,
    room dropdown, footer line, static TIMER and LIVE video badges removed. Stage tracker is a
    `<details>` that opens itself on an active deviation or a pause. Event log → "Recent detection
    activity" (newest 5, under the video) linking to `alerts.php?room=&tab=history`. Test trials stay
    removed (Sab's later instruction overrides the brief's item 9).
  - **Inventory Monitor (corrected by Sab the same night):** main page = room cards + "Event log · All"
    (every room's records together). A card's "View log records" opens `?room=X`: back link, room
    heading, Equipment status, then "Log records" for that room only. The "Right now" strip is gone.
    "Equipment status" lists every registered zone per camera, live (Present / Checking /
    Occluded / Missing) only while that camera's heartbeat is live, else the last DB state ("No open
    event" / open status). The logbook is below, defaulting to **Everything · All time**: the old
    default (Still open · This week) showed nothing once events were resolved, which read as "not
    syncing". Auto-refresh every 20 s, skipped while a filter or dialog is in use. `ms_room_equipment()`.
  - `.rl-facts` columns are now max-content so labels never collide when the grid has room for 4.

- **2026-11-26 (Test trials recorder removed from Room Monitor — Sab: not part of the thesis):** the
  card, its scripts and `.rm-trial*` styles are gone from `pages/room-monitor.php` /
  `room-monitor.css`. Left in place on purpose (Sab scoped this to Room Monitor): `auth/log_sandbox_trial.php`
  (now has no caller), the `accuracy_trials` table (0 rows), `get_room_status.php`'s accuracy fields and
  the Analytics "Test Accuracy" card (shows "no lab trials yet").

- **2026-11-26 (Alerts room page refined — Sab's brief; display only):** heading = room name, then
  code/floor/cameras, a status chip and an active-alert chip. Per-camera panels list Camera / Detector /
  Monitoring / Baseline / Zones from real state; a stopped detector makes the camera "Unknown (detector
  stopped)", never a failure. Pause notices state the actual cause, read-only: out of service
  (is_enabled = 0), calibration required (no baseline file or no zones), mass-deviation safeguard
  (newest of `mass_deviation` / `room_disabled` in monitoring_logs, `ms_room_pause_cause()`), camera not
  sending frames, detector stopped; each with its action link. Summary = Active / Awaiting review /
  Recovered (L&F and Dismissed counts removed from it). Underline tabs, "Filter events" + Reset, event
  rows lead with the event type. No change to actions, counts' definitions or endpoints.

- **2026-11-26 (Room Cameras / Camera Setup room cards tidied — Sab):** the LEFT/RIGHT chips beside
  the detector switch are gone (the Cameras fact already says "2 · L + R"); a two-camera room with
  one detector up now reads "1 of 2 online". `data-cams` on the card replaces the chips for the start
  confirmation and the 8 s repaint. Floor shows a short form from the room code,
  `ms_parse_room_code()['floor_short']` ("Base 1" for B, "High 3" for H; full text in the tooltip,
  rooms.floor unchanged). Facts spread evenly with dividers; offline badge reads "Inactive".

- **2026-11-26 (Alerts rebuilt as a room-based incident centre — Sab's spec; no schema change):**
  `pages/alerts.php` opens on room cards (rooms in service first, out-of-service rooms below):
  floor, name, each camera's own state, unresolved count, newest event. `?room=X` = that room:
  per-camera state (CAM01 · LEFT yellow / CAM02 · RIGHT red; a one-camera room shows only CAM01),
  summary (active, awaiting review, Lost & Found reports naming the room, dismissed in 7 days),
  tabs Active / Event history / Recovered / Dismissed / Archive, filters (camera on two-camera rooms
  only, equipment, state on History, review status, dates), evidence A/B and one review window.
  Rules worth keeping:
  - **Counts are `detections` rows**: one row = one incident lifecycle (ingest dedups per zone +
    camera), unresolved = pending/potential/confirmed_missing (`MS_OPEN_STATUSES`). PRESENT and
    OCCLUDED are never rows; live OCCLUDED zones are shown on the room page, not counted.
  - **Archive = dismissed more than `MS_DISMISSED_ARCHIVE_DAYS` (7) days ago**, judged by
    `validated_at` (falls back to updated_at); derived in the query, nothing is moved or deleted.
  - **Camera state is per camera** (`detector_camera_condition()` in `auth/detector_launcher.php`,
    from each camera's own heartbeat); the room label is its worst problem, else "Monitoring paused"
    when `monitoring_status <> 'active'`, else "Running".
  - **Card colours (Sab):** red = the room has active alerts; green = running smoothly (a detector
    reporting, cameras live, monitoring active, no alerts); gray = detector off / no camera address
    (idle, not a fault, so not counted in "Rooms needing attention"); orange = camera reconnecting,
    detector starting, or monitoring paused. The count badge shows the number only.
  - Actions unchanged: `update_event_status.php` (Dismiss / Mark recovered / Confirm missing, with
    the `ms_action_prompt()` wording) and `validate_detection.php` (review of closed events).
  - **"Recovered" check fixed (Sab hit it):** `update_event_status.php` refused every "recovered" while
    `data/live_roi_state*.json` said the zone was missing, but those files stay behind when a detector
    stops (camera 1's is not even per room), so a stale reading blocked staff for good. The check now
    runs only while that camera's detector heartbeat is live. The page reads the refusal's JSON
    (`alPost()`; `spotitFetch()` returns null on any 4xx, which hid the reason as "not saved").
    Buttons: Dismiss / Recovered / Confirm missing; every confirmation is Confirm / Go back.
  - Lost & Found **claims** are gone from Alerts (Claiming Station only). Published L&F listings whose
    `item_location` is the room are listed on the room page and not counted (`cm_room_open_listings`).
  - Notifications about a detection now link to `alerts.php?room=<R>&event=<id>` (opens that event);
    `dashboard-admin.php?event=` stays the fallback when the notification has no room.
  - SQL moved out of the page into `services/monitoring/db.php` (`ms_alert_*`, `ms_room_alert_*`).
  Verified on throwaway copies (dropped afterwards): dismiss -> Dismissed, old dismissal in Archive,
  recover refused while the live state says missing, confirm missing, unregistered item recovered ->
  one claimable L&F row, review of a closed event, camera/zone/date/review filters, notification link,
  student redirected; all 30 admin + 9 student pages load clean; unit tests 51+26+21; desktop, phone,
  dark. **Not verified:** with a detector running live (all detectors were off).

- **2026-11-25 (themed 404 page):** `pages/404.php` + `assets/css/pages/not-found.css`. Root
  `.htaccess` rewrites any path that is not a real file/folder to it (it sends the 404 status), except
  under `auth/`, `assets/`, `uploads/`, which keep Apache's plain 404 for fetch()/img callers. A
  rewrite, not `ErrorDocument`, because ErrorDocument needs the full path (`/spotit/...`), which
  differs on a domain-root deploy; a `<base href>` built from `SCRIPT_NAME` keeps links working for
  nested bad URLs. Button: signed out -> `index.php`; student -> `dashboard-student.php`;
  admin/staff -> `dashboard-admin.php`. Deny rules run first, so private folders still answer 403.

- **2026-11-25 (Live Sandbox Test page removed — Sab's decision):** Deleted `pages/desk-sandbox.php`,
  its CSS, and the endpoints only it used: `get_desk_status.php`, `truncate_sandbox.php`,
  `reset_system_state.php` (DESK-only reset), `save_tracking_mode.php`; the sidebar link; Room
  Monitor's `resetSystemState()` (no button called it, and it reset DESK, not the open room);
  `detector/register_roi.py` (DESK-only CLI, superseded by Camera Setup); `data/rois/DESK.json`;
  the DESK room + its 3 items from `database/setup/02_seed_rooms_and_lab_items.sql`. The local DB
  had no DESK rows or sandbox trials, so nothing was deleted there. `data/baselines/DESK.jpg` moved
  to `tests/fixtures/desk_baseline.jpg` (fixture for `tests/test_yolo_helpers.py`, 11/11 pass).
  **Kept on purpose:** `auth/log_sandbox_trial.php` (Room Monitor's Test trials recorder uses it),
  the pipeline switch (Room Monitor's Detection dropdown), the `room_id != 'DESK'` filters, and
  `main.py`'s DESK defaults (detection code untouched; a detector launched with no room argument
  still falls back to DESK — always pass a room). Verified: lint, 63 inline scripts valid, page 404.

- **2026-11-24 (asset folders organised; history trimmed from PHP comments — no behaviour change):**
  CSS: only `variables.css` + `dashboard.css` stay at `assets/css/`; shared styles moved to `components/`
  (community, notifications, skeleton, onboarding), every page stylesheet to `pages/` (12 moved; their
  `@import url('variables.css')` became `../variables.css`). The inline `<style>` blocks of desk-sandbox
  (→ `pages/desk-sandbox.css`) and camera-setup (appended to `pages/camera-setup.css`; no selector overlap
  with room-list.css, which loads between them) are gone. JS: page-only scripts moved to `assets/js/pages/`;
  My Posts' inline script → `pages/my-posts.js`. **New files go in these folders.**
  Comments (Sab chose "trim history, keep the why"): a tokenizer-based tool rewrote only comment tokens in
  80 PHP files — dated history paragraphs ("used to…", "Phase 2A…", "WEB-07…", leading dates) and date
  stamps removed; purpose, rules and MICROSERVICES notes kept; HTML comments in pages became PHP comments so
  browsers no longer download them (13 KB). PHP comments are never sent to browsers, so the 9 KB cut is
  readability only. Full history stays in this file and git. **Verified:** comments-stripped code of all
  136 PHP files byte-identical before/after; lint clean; unit tests 51+26+21, 66 page scripts; every page's
  rendered HTML identical once CSRF tokens/version stamps are normalised (88/93; the 5 others = live clocks,
  elapsed times, one whitespace gap); 31/34 page screenshots pixel-identical (3 = entrance animations /
  saved camera preference, checked by hand); all 56 linked assets 200 on Apache; L&F/feed 91/91 + 28/28,
  dual-camera 23/24 as before.

- **2026-11-24 (Lost & Found found-item posts + Social Feed rebuilt; migration 19 — Sab's spec):**
  - **Lost & Found posts are FOUND-item reports** (`forum_posts` category `found_item`). Student: room
    code (floor derived by `ms_parse_room_code`, e.g. MLH305 → "3rd Floor · MLH"), time seen, free-text
    details, 1–2 photos, and **when they will bring it to the Dispensing Room** (≤ 7 days) → `pending`
    until an admin approves. Admin (housekeeper finds): same form, published at once, "already at the
    Dispensing Room" by default. `auth/listing_submit.php` (also used to fix and resend a pending/rejected
    post: `lost-thread.php?edit=<id>`). Admin actions in `auth/moderate_post.php`: approve, reject (reason
    picker), archive, **receive** (creates a claimable `spotit_lf_db.recovered_items` + `surrender_logs`
    row with the listing photo, archives the post), remove, dismiss_reports. The old "I lost something"
    listing is gone from the form (lost items → Social Feed); legacy lost listings keep the migration-12
    student-to-student request.
  - **Photos:** shrunk to ≤1600 px JPEG in the browser (also drops EXIF/GPS); server re-checks type with
    getimagesize + finfo, random names, strips JPEG APP1/APP13/COM segments by walking markers (no GD in
    this XAMPP) — `auth/listing_media.php`. Stored in `uploads/listings/` (deny-all; a bare `Require` was
    overridden by the parent's image `<FilesMatch>` — tested 200 — so both levels use `<FilesMatch>`),
    served only by `auth/listing_image.php` (pending → author + admins). `uploads/.htaccess` also denies
    `^lst_` / `^listing_`.
  - **Social Feed (`pages/forum.php`, `assets/js/social-feed.js`)** is a news feed: plain-text posts
    published at once (title = first line), up/down votes, inline comments, report (6 reasons, once per
    user), admin "Reported" tab → take down (reason) or dismiss. **Live without reload:** the page polls
    `auth/feed_live.php` every 4 s while visible (votes, comment counts, new/removed comments of open
    threads, "N new posts" banner); `auth/feed_posts.php` pages posts. Polling, not WebSockets, because
    XAMPP/shared hosting cannot run a socket server. `?post=<id>` = one post with comments open.
  - **Notifications** (`ms_notify`, types registered in `NOTIF_META`, "Posts" pill on Notifications):
    listing_review (admins), post_approved, post_rejected (+reason), post_archived (incl. "item received"),
    post_removed ("deleted due to: …"), post_comment, post_upvotes (5/10/25/50/100, once each via
    `forum_posts.upvote_milestone`), post_reported (admins, first report only).
  - **My Posts rebuilt:** every post with status + staff reason, Fix & resend, delete; no SQL in the page
    any more; admin take-downs shown with the reason, self-deletes hidden (`forum_delete_post.php` now sets
    `moderated_by = user_id`). Removed `auth/forum_update_post.php` (unused; it bypassed the new checks).
  - Bugs fixed on the way: `forum_vote.php` accepted votes on removed/unapproved posts, and its catch called
    `rollBack()` after commit (hid the real error); `forum_remove_comment.php` never decremented
    `comment_count`; the sidebar include overwrites page variables named `$single`, `$uname`, `$isAdmin`
    (forum.php's `$single` hid the composer — renamed `$onePost`; **avoid those names in pages**).
  - **Verified** on throwaway `spotit_t_*` DBs (dropped afterwards): 91/91 HTTP+DB checks (validation,
    EXIF stripped, photo privacy, reject→fix→approve, receive → claimable item, votes + milestone once,
    comments, live endpoint, reports, take-down, notifications, page loads) and 28/28 real-click checks in
    two Chrome sessions (post → other user's "new posts" banner, upvote + comments appear live, report
    dialog, found-item form with photo, admin approve). Migration 19 applied to the real DB; changed pages
    load against it with no PHP errors. **Not verified:** Hostinger, phone camera upload on a real phone.

- **2026-11-24 (stale stylesheets):** the new confirm dialog showed unstyled in Sab's Chrome.
  `dashboard.css` `@import`s `variables.css`, `layout/shell.css`, `components/components.css` by
  plain URL, and its own `?v=` only changed when dashboard.css changed; XAMPP has `mod_expires` off,
  so Apache sent no cache header and Chrome guessed a freshness time and kept the old
  components.css. Fixed twice over: `spotit_asset()` now versions a stylesheet by the newest mtime
  of it **and its imports** (`spotit_asset_mtime()`, `config/env.php`), and `.htaccess` sends
  `Cache-Control: no-cache` for `.css` via `mod_headers` (on locally and on Hostinger) — unchanged
  files still return 304. Verified on Apache: header present, 304 on revalidation, 403s intact.

- **2026-11-24 (styled confirm dialog; second home test findings, no detection change):**
  `spotitConfirm(message, {title, ok, cancel, danger})` in `assets/js/spotit.js` (styles in
  `components/components.css`) replaces the browser's `confirm()` on Camera Setup, Room Cameras and
  the room list (10 calls: reset, stop detector, dismiss alerts, delete snapshots, pipeline switch,
  save with no zones). Returns a promise; Esc / outside click cancel; destructive actions focus Cancel
  so Enter alone never deletes. Verified in Chrome: dialog shown, Esc restores the detector switch,
  detectors untouched; light + dark. Other pages still use `confirm()` (announcements, donation,
  forum, my-claims, my-posts, profile, room-setup, desk-sandbox, claiming-station.js, lost-thread.js).
  Home test findings (MLB101, 3 zones per camera): slow MISSING is the **person guard** — YOLO's
  box around a seated tester covered 41% of the adjacent keyboard zone (snapshot 00:05:41), and an
  arm reaching in covered 87-100% of the mouse zone, so absence is held as OCCLUDED by design; plus
  the detectors ran at 0.2-1.9 fps with two 2K streams and YOLO person checks on this laptop, which
  stretches every timer. 3 of 3 zones gone = mass deviation is the intended rule. Auto-Detect found
  no mouse: YOLOX-S scored the floor mouse 0.44 at best and nothing on a later full-res frame — same
  small-object limit as 2026-11-13; draw mice by hand.

- **2026-11-23 (scores gone from the video and the API; mass deviation needs >= 3 items):**
  Sab's decisions on the findings below. (a) `MASS_DEVIATION_MIN_ITEMS = 3` in `main.py`: the
  auto-flood gate (pause + recalibrate) now also needs at least 3 items missing within 60 s, so 1-2
  missing items are always normal MISSING events (2 = e.g. a keyboard and its mouse taken together).
  Replay proof: 1-zone room — old code paused "1/1 items missing", new code raises MISSING and keeps
  watching; the 6-zone MLH305 replay is identical (723 verdict lines, events). (b) The on-video
  numbers are removed outright (no `SPOTIT_SHOW_SCORES` switch). (c) `post_to_api()` no longer sends
  `match_score` / `roi_change_pct`; nothing score-related reaches the database. The metrics CSV
  (`data/metrics/`, a file, not the DB) still records the per-decision values as Chapter 4 evidence.
  `main_classical_only.py` (frozen A/B baseline) untouched.

- **2026-11-23 (video overlay: numbers hidden; first home two-camera findings):** Sab asked to
  drop the diff/sim/empty numbers under each box. Now off by default, `SPOTIT_SHOW_SCORES=1` shows
  them (and "Scene motion"); display only — the replayed MLH305 clip gives identical verdicts
  (723 lines), events and snapshots before/after; the CSV still records every value. Findings from
  the home test (MLB101, 1 zone per camera), **not changed, awaiting Sab's decision:** (1) the
  auto-flood gate counts 1 missing of 1 zone as a mass deviation (testing: `n_missing >= n_rois`,
  production: `> 50%`), so a one-zone camera can never raise a plain MISSING — it pauses instead;
  (2) a removed keyboard on a wood-grain floor stays OCCLUDED: bare floor scored sim 0.87 and edge
  ratio ~0.70, between TEXTURE_GONE_MAX 0.50 and TEXTURE_PRESENT_MIN 0.75, so neither PRESENT nor
  the stuck-occlusion escape is allowed (the safeguard working as designed on a textured surface);
  (3) the toolbox escape fired ~35 s after removal, not 5 s, because movement nearby kept resetting
  the stillness clock.

- **2026-11-23 (Camera Setup was dead in the browser; room list first):** First real two-camera
  run at home (MLB101, Tapo SPOTITCAM1/2) found Camera Setup's live calibration feed black and
  Capture Baseline / Setup ROI Zones / Full Screen / the room dropdown doing nothing. Cause: one
  string from the "Switch the detector on" offer (commit 1ff763e) was `'...this room's detector...'`
  — the apostrophe ended the string, so the browser rejected the whole inline script. Fixed (double
  quotes). `tests/check_inline_scripts.php` now also runs `node --check` on every inline script
  (PHP echo tags -> 0, other PHP removed) — 65 scripts clean, and it fails on the old line; PHP lint
  and the old tag check could not see this. Camera Setup now opens on the same room list as Room
  Cameras (`partials/room-list.php` with `$rlMode = 'setup'`; cards say "Set up cameras"); the
  dropdown is replaced by "<- Rooms" + the room code/name. As before, only opening a room writes
  `data/detection_mode.json`. Detection unchanged. Verified on the real cameras: list, camera 2's
  live calibration feed, no console errors.

- **2026-11-23 (dual-camera validation pass; migration 18; detection method untouched):**
  Audit of the two-camera build against Sab's dual-camera brief (MLH301 electronics, MLH305
  computers). Already in place and re-verified (30/30 suite): `SPOTIT_CAMERA=2`, per-camera files,
  `camera_no` on zones and events, camera-scoped dedup/recovery, L_/R_ labels. Fixed:
  - **Event log had no camera and would have crashed:** room page used `escapeHtml()`, defined
    nowhere on that page (no events yet, so unseen). Log now shows `#id · CAM01 · LEFT / CAM02 ·
    RIGHT · zone · status · time`, filters (camera, open/resolved), up to 50 rows, "Full log" ->
    Inventory Monitor. `get_room_status.php` adds `camera_label`; `get_detections.php` returns
    `camera_no` and accepts `?camera=1|2`.
  - **`get_room_status.php` accuracy was invented** (live detections = TP, dismissals = FP, +40/100
    assumed TN). Now that room's `accuracy_trials` only, overall and per camera; none = null.
  - **Trials can be attributed (migration 18):** nullable `room_id`, `camera_no`, `roi_label`,
    `scenario`, `response_sec` on `accuracy_trials`; existing rows = sandbox. Room page has an admin
    **Test trials** recorder (zone list per camera from `get_rois.php`). `ms_trial_accuracy($pdo,
    $room, $camera, $labOnly)`; Analytics card = lab rooms only; Desk Sandbox = sandbox trials only.
    The sandbox "clear" (`TRUNCATE`) and `reset_system_state.php` (`DELETE FROM accuracy_trials`)
    would have erased lab evidence — both now touch sandbox trials only.
  - `rooms.camera_count` DB default 2 -> 1 (app default); existing rooms unchanged.
  - Repeated logging: `ingest_detection.php` logged an identical "[updated]" line every time the
    detector re-reported an already-confirmed item, and "item restored" even when nothing was open.
    Now one line per real change.
  - Camera Setup LEFT/RIGHT cards show both cameras at once: preview from the detector's uploaded
    frame (no extra RTSP), detector on/off, baseline yes/no, zone count (`ms_zone_counts()`).
    Room page tiles each show their own detector chip (+fps). `save_rois.php` strips repeated
    prefixes (`L_L_x` -> `L_x`). `start_detector_with_video.bat` asks for the camera.
  - Checked, no change needed: texture-gate keywords already match `L_POWER_SUPPLY_01` etc.;
    heartbeats/frames write no DB rows.
  Verified on throwaway DBs: 23/24 new checks (the 1 was the test's own pattern; page confirmed by
  hand) incl. simultaneous LEFT+RIGHT removals -> 2 events/2 ids/right cameras, repeats add no rows,
  per-camera recovery, trial accuracy 66.7% = 2/3 with LEFT 2/2 RIGHT 0/1, sandbox clear keeps lab
  trials; 30/30 earlier suite; 65 page loads with content, no errors. **Not verified: real Tapo
  cameras** — protocol in TESTING_GUIDE.md Part 8.

- **2026-11-23 (cleanup of unused files and tables; migration 17):** Each item checked before
  removal (no reference anywhere, incl. dynamically built names; Apache access log; DB row counts;
  foreign keys). **Code removed** (recoverable from git): `auth/captcha.php` (first challenge is
  rendered server-side, nothing fetched a new one), `auth/forum_get_posts.php`,
  `auth/forum_get_comments.php`, `auth/get_claims.php`, `auth/save_detection_mode.php`,
  `assets/css/inventory-monitor.css` (replaced by `pages/inventory.css` on 2026-11-22),
  `assets/images/standby_placeholder.svg`. **Tables dropped** (all empty): auth `microsoft_tokens`
  (never written), `sessions` (PHP file sessions; `logout.php`'s DELETE removed), `user_activity`
  (written by `get_announcements.php`, never read — write removed); community `announcement_views`
  (superseded by `announcement_reads`). `schema/auth.sql` and `setup/01_create_all_databases.sql`
  updated; setup re-imported cleanly into throwaway DBs. **Local leftovers deleted** (not in git):
  baselines/ROIs for ROOM_1 and MLH301 (rooms no longer in the DB; MLH301's were the Nov 3 lab
  calibration), stale heartbeat files for MLH201/301/302, ROOM_1, MLB102, an old MLB102 log,
  `detector/__pycache__`. **Kept on purpose:** `data/metrics/*.csv` (Chapter 4 evidence), `docs/`,
  models, helper `.bat` files, DESK sandbox data. Verified: 56 page loads (admin + student) + the 4
  settings-writing pages error-free, announcements API, logout, unit tests, lint of every PHP file;
  the two running MLB101 detectors kept reporting throughout. Manuscript: drop these four tables
  from the database design figure if it lists them.

- **2026-11-23 (confidence score removed entirely; migration 16 — Sab's decision):** The
  per-detection 0-100 `confidence_score`, `confidence_grade` and `confidence_factors` are gone
  (`detections` 22 → 19 columns). It was a weighted heuristic (50/30/20 of template match, ROI
  change, count deviation), not a measured probability; the detector's own states already say
  what happened. **Accuracy is now measured by testing only:** each test is an `accuracy_trials`
  row (TP/TN/FP/FN), accuracy = (TP+TN)/all, e.g. 67/100 = 67% — Desk Sandbox metrics and a new
  Analytics card "Test Accuracy (n/N trials)" via `ms_trial_accuracy()`
  (`services/monitoring/db.php`); the old "Avg. Confidence Score" card is replaced.
  **Bug fixed on the way:** `get_desk_status.php` (the sandbox's auto-refresh) counted live
  detections as correct results and, with no trials, assumed 100 (or 10 per detection) correct
  results — inflating every figure right after the page's own honest first render. Now trials
  only; no trials = 0% / "—". **Kept:** `validation_status`/`validated_by`/`validated_at` — a
  person's Verified / False Alarm / Needs Review on an event (dashboard pop-up "Staff review",
  which replaced the confidence panel); new detections always start `pending_review` (nothing
  auto-accepts any more). `validate_detection.php` lost its score override; `ingest_detection.php`
  ignores `match_score`/`roi_change_pct` (the detector still sends them; `main.py` untouched — its
  internal similarity thresholds are the detection method, not stored). `ms_detection_signals()`
  removed. Verified on rebuilt test DBs: insert + update of a detection, notification text,
  staff review saved, API has no confidence fields, 100 seeded trials → 67% in sandbox page,
  sandbox refresh and Analytics; old-layout DB upgrades through 02 → 15 → 16 (re-runnable);
  `database/setup` table imports; 7 pages error-free. Applied to the local real DB (0 detection
  rows). **Manuscript:** anywhere that describes a confidence score/grade or the 50/30/20
  weighting (and the WEB-06 tooltip note below) no longer matches the system.

- **2026-11-23 (detections: duplicate raw-score columns dropped; migration 15):** Sab asked to
  trim `spotit_monitor_db.detections`. `match_score` and `roi_change_pct` (the detector's raw
  signals) were stored twice: as columns AND inside `confidence_factors`, the JSON breakdown of
  how `confidence_score` is calculated. **Migration 15** copies them into `confidence_factors`
  for any row lacking it, then drops the two columns (24 → 22). The detector still POSTs both and
  `ingest_detection.php` still computes the confidence from them exactly as before; it just no
  longer stores the duplicates. `ms_detection_signals($row)` (`auth/service_bootstrap.php`) reads
  them back from the JSON for `get_detections.php`, `get_desk_status.php` and the Desk Sandbox, so
  their output is unchanged. **Kept:** `confidence_score`, `confidence_grade` (review workflow),
  `confidence_factors` (how the score was reached: defense evidence), `deviation` (generated by
  MySQL from the counts; filtered and indexed). Also: `database/schema/monitoring.sql` now
  defines the confidence/validation columns itself (it relied on migration 02 adding them), and
  migration 02 no longer depends on `match_score` (placed `AFTER deviation`; its legacy backfill
  only runs when the old columns exist). Verified: fresh schema + all migrations builds cleanly;
  an old-layout DB upgrades through 02 + 15 with values kept in the JSON; both re-runnable; a
  detection posted twice (insert + update) stores confidence 57/LOW with the signals in the JSON
  and the API still returns them; 6 pages error-free. Applied to the local real DB (it had 0
  detection rows). **Manuscript:** update the data dictionary / Fig. 3.10 if it lists these two
  columns.

- **2026-11-23 (pre-site audit: room-tagged signals, baseline capture fixes):**
  - **Signals now name their room.** `reset_paused`/`reset_rois`/`clear_alerts` in
    `data/detection_mode.json` carried no room, so with several detectors running the first to poll
    consumed a signal meant for another room, and camera 2 missed what camera 1 had cleared. Every
    writer (10 places) now calls `detector_tag_signal($dm, 'reset'|'clear', $room)`
    (`auth/detector_state.php`), adding `<kind>_signal_id` / `<kind>_signal_room` ('' = all rooms).
    In `main.py`, `_room_signal()`: a detector **pinned to a room** acts once per new id for its own
    room and never clears the shared flag; a stale signal present at start-up is not replayed. A
    detector started **without** a room argument behaves exactly as before. Verified 10/10 with three
    real detectors (two cameras of one room + another room), and the replayed MLH305 clip gives
    identical per-frame verdicts, events and snapshots before/after (detection unchanged).
  - **`capture_frame.php`:** (1) copied the detector's last saved frame as the new baseline even when
    the detector had stopped hours ago; now only while its heartbeat is live and the frame is ≤ 15 s
    old. (2) The ffmpeg fallback scaled to a fixed 960 px width, but the detector compares at half
    native size (`STREAM_SCALE` 0.50: 2304×1296 → 1152×648), so such a baseline tripped
    RECALIBRATION REQUIRED and put drawn ROIs off-scale; now `scale=iw/2:ih/2` (verified 1152×648).
    (3) Finds ffmpeg installed by winget under `WinGet\Packages\` (user-PATH only, invisible to an
    Apache started earlier); optional `SPOTIT_FFMPEG` constant.
  - Camera Setup Auto-scan: when refused because the detector is off, offers "Switch the detector on"
    in place; messages no longer say "start main.py".

- **2026-11-23 (Detector switch + Room Cameras layout; no migration, `main.py` untouched):**
  Room Cameras list tabs are now **Online / Offline / Out of service / Archived**. Online = enabled
  room whose detector heartbeat is fresh (`detector_health()`), not "a process was started". Each
  card (and the room page toolbar) has a **Detector** switch: `auth/detector_process.php` (admin +
  CSRF; GET = status) → `auth/detector_launcher.php` → `scripts/launch_detector.ps1`, which runs
  exactly what the `.bat` runs (`py -3 detector\main.py <ROOM>`, `SPOTIT_CAMERA=2` for camera 2),
  hidden, output in `logs/detector_<KEY>.log`; a two-camera room starts/stops both. **Local mode
  only** (remote: the server cannot reach the lab PC, §1a). Rules worth keeping:
  - Launched through ShellExecute (`Start-Process` without `-Redirect*`, log via `cmd /c ... >`).
    With handle inheritance the detector held the web server's listening socket (port stayed bound
    after the server died) and the request waited for the detector to exit — found in testing.
  - API key passed in the environment, never on the command line; never echoed in errors.
  - Stops only a process it started (`runtime/detector_proc_<KEY>.json`), after checking the PID's
    command line still runs `detector\main.py <ROOM>` (PID reuse). A detector started from a
    terminal / NSSM service is reported "outside the website" and left alone; starting refuses a
    second copy of a camera whose heartbeat is live.
  - Waits 3 s after start; if `main.py` already exited, returns the last log line (e.g. missing
    `requests` → "run scripts\install_python_packages.bat").
  Room page: camera count in the title bar; two-camera rooms get a **View** picker (Both / LEFT
  only / RIGHT only, display only, remembered per room in localStorage) and a full-screen button on
  each tile; tiles are 16:9; the offline overlay compacts itself in small tiles (`stream-viewer.js`).
  Camera Setup's room picker has a dropdown caret. Verified: 27/27 switch checks on the test DBs
  (access, CSRF, failure message, real start of both cameras' `main.py` with the network stubbed,
  no inherited socket, no double start, Online/Offline tab placement, stop kills both trees,
  outside-started detector left alone, no leftovers). **Not verified:** a real camera through the
  switch. Known, pre-existing: any local `main.py` (even one pinned to a room) consumes the
  `reset_paused`/`reset_rois` flags in `data/detection_mode.json`.

- **2026-11-23 (Second camera per room — LEFT / RIGHT; migrations 13 + 14):** a room may have
  1 or 2 Tapo cameras (Room Setup). Camera 1 = LEFT (yellow zone), camera 2 = RIGHT (red zone).
  **The detection method was not changed.** Each camera runs its own copy of `main.py`;
  `SPOTIT_CAMERA=2` only changes NAMES: files keyed `<ROOM>_CAM02` (`data/rois/`, `data/baselines/`,
  `live_`/`clean_` frames, `runtime/detector_*`, `data/live_roi_state_<ROOM>_CAM02.json`), camera 2's
  account via `get_room_camera.php?camera=2`, and `camera_no=2` on event POSTs. With the variable unset
  `room_key()` == the room id, so camera 1 / one-camera rooms are byte-identical — **proven**: the same
  synthetic MLH305 clip replayed through the pre-change and post-change `main.py` gives identical output
  on all 720 per-frame verdicts and every event (`SPOTIT_LOG_INTERVAL=0`), also while camera 2 runs
  concurrently. Server: `detector_key()/detector_parse_key()` in `auth/detector_state.php`; file-keyed
  endpoints (heartbeat, live frame, config, commands, suggestions) needed no change because the key is a
  valid id. `registered_lab_items.camera_no` + `detections.camera_no` (**migration 14**, default 1).
  Two-camera rooms: zone labels are auto-prefixed `L_` / `R_` by `save_rois.php` (one designated camera per
  zone => no duplicate events), saves replace only that camera's zones; one-camera rooms keep the old
  whole-room save. Events from both cameras share the room's one history; Inventory Monitor filters by
  camera and registered equipment. Camera Setup has a LEFT/RIGHT switch; Room Cameras shows both feeds.
  Launch: `scripts\start_detector.bat` (asks for the camera) or
  `deploy\windows\install-service.ps1 ... -RoomId MLH305 -Camera 2` (service `SpotItDetector-CAM02`).
  Also fixed: `get_room_camera.php` read the API key with `getenv()` and ignored `env.local.php`.
  Verified: 30/30 endpoint checks on the throwaway DBs (room `ZZH901`, files removed afterwards).
  **Not verified:** two real Tapo cameras, and CPU headroom on the lab PC for two 2K streams.

- **2026-11-22 (second pass — student/admin workflow rebuild; commits 7cd1c55 → this):**
  Follow-up to the redesign below, from Sab's walkthrough. No detector, ROI or threshold file touched.
  - **Student-to-student handoffs (migration 12, `listing_handoffs`):** on another student's
    approved listing, "This is mine" / "I found this" -> poster accepts/declines -> they meet at the
    Dispensing Room -> BOTH confirm in `pages/my-claims.php` -> `completed`, listing archived.
    Endpoint `auth/listing_handoff.php` (conditional UPDATEs, CSRF, notifications to the other party).
    Sidebar "My Claims" now opens `my-claims.php` (Dispensing Room claims + handoffs).
  - **Room Setup (2026-11-23):** the floor is derived from the room code (`ms_parse_room_code`:
    `<building><H|B><floor><2-digit room>`, MLH301 = 3rd floor room 01, MLB205 = basement 2 room 05);
    name and type are one field (`room_type` now NULL); camera count is 1 or 2 and camera 2 is stored
    in `camera2_ip/user/pass` (**migration 13**). The detector still reads camera 1 only.
    `ms_camera_ip_conflict` checks both slots. Camera passwords are no longer emitted into the page.
  - **Sign in / sign up / landing (third pass):** layouts in `assets/css/pages/auth.css` (sign in =
    card + green-tinted photo; sign up = two-half card on a photo background); shared
    `partials/public-footer.php`; landing camera has an on/off toggle (`spotit_lp_cam` in
    localStorage) and a scripted section glide. **Link CSS/JS with `spotit_asset('css/...')`**
    (`config/env.php`, appends `?v=<mtime>`): a stale cached `signup.css`/`signup.js` is what made
    the new sign-up form render as a bare list and vanish on a real browser.
  - **Fonts:** `--font-heading` = Fraunces (headings, big numbers only); `--font-display` now
    points at the body face (Atkinson Hyperlegible Next) because ~200 older rules use it for
    small labels where a serif hurt legibility. Use `--font-heading` for new headings.
  - **Public pages** share `pages/partials/public-nav.php` (always opaque). Sign-in pages use a
    photo-only side panel: `assets/images/backgrounds/auth-lab.jpg`.
  - **Student number = 9 digits** (`spotit_normalize_student_id` / `spotit_student_id_problem`
    in `config/security.php`; dashes stripped, so legacy `2021-00001` == `202100001`).
  - **Lost & Found** (`lost-thread.php`): official recovered items + student *listings*
    (`forum_posts` with category `found_item|lost_and_found`). **Migration 10** adds
    `moderation_status` etc.; student listings start `pending`, need admin approval
    (`auth/moderate_post.php`), never appear in the Social Feed; editing one re-queues it.
    Feed posts publish immediately. Nothing is deleted by moderation.
  - **Announcements:** read receipts (**migration 11**, `announcement_reads`); students get a
    plain reader, admins edit/pin/unpublish (`auth/announcement_action.php`). The old detail
    pop-up showed hard-coded sample text and the admin buttons were toast-only.
  - **Room Cameras** opens on a room list (`partials/room-list.php`); only choosing a room writes
    `data/detection_mode.json`. **Inventory Monitor** is now a logbook with CSV export
    (`auth/export_inventory_log.php`; shared queries in `services/monitoring/db.php`).
    OCCLUDED is a live detector state and is not logged.
  - **Claiming Station** records walk-in surrenders (`record_surrender.php`, new optional fields)
    → item is claimable in Lost & Found at once. Moved to the Lost & Found sidebar group.
  - **Profile:** real `auth/update_profile.php` / `auth/change_password.php`; fake deactivate removed.
  - **Bugs fixed on the way:** My Posts create/edit never sent the CSRF token (always refused);
    tour "Skip for now" left the welcome modal open; students could post `detection_thread`s;
    `detections.is_removed` missing from `database/schema/monitoring.sql`.
  - **Verified** on throwaway `spotit_t_*` DBs: 25/25 listing/moderation checks, read receipts,
    profile/password, surrender, CSV export, all pages error-free for both roles; screenshots.
    **Not verified:** real Azure OAuth, real hover on flyouts, live camera.

- **2026-11-22 (UI/UX redesign + signup/claims workflow fixes; commits 9fb25d0 → this):**
  Visual redesign requested by Sab, plus the workflow changes that came with it. No detector,
  ROI, threshold or calibration file was touched. Page URLs and file names are unchanged.
  - **Design tokens:** fonts are Bricolage Grotesque (display) / DM Sans / DM Mono in
    `variables.css`. Syne was tried first and dropped: its bold weights are extended-width,
    which is what made headings look "stretched". Wide `letter-spacing` (≥ .06em) cut to .03em
    everywhere for the same reason.
  - **Shell:** `partials/sidebar.php` is 6 groups (admin) with hover/focus/tap flyouts instead of
    ~27 rows; same destinations, `active_page` keys, badge ids and role gates. Admin "Social
    Feed" group = Social Feed (forum.php), Announcements, Claiming Station. Audit Log
    (`admin-audit.php`) is now linked under Records. Topbars lost the clock, theme toggle and
    "Station Active"; `spotit.js` mounts the notification bell + account menu (Profile,
    Settings, Switch theme, Sign out) from `<template id="sbAccountMenu">`. Contextual pills
    that reflect real backend state (room-monitor detector/paused, inventory live, sandbox) stay.
  - **Dashboard:** today's summary first, then *Active rooms* only
    (`is_active = 1 AND is_enabled = 1`, DESK excluded); each row opens
    `room-monitor.php?room=` or the open event. Not verified with real rooms (local DB has none).
  - **Landing:** split hero, CTAs above the fold at 1366×768, camera parked in the right column
    (`assets/js/landing.js`, moved out of the page); nav transparent → solid on scroll.
  - **Microsoft sign-in no longer auto-creates accounts.** `microsoft_callback.php` stores a
    15-min `$_SESSION['ms_prefill']` and redirects to `signup.php?via=microsoft`; the user adds
    university ID + password. `signup_handler.php` sets `auth_provider='microsoft'`,
    `microsoft_id`, `email_verified=1` **only** when the submitted email equals the session
    prefill (never trusts POST for this), then signs them in. Existing users log in as before.
  - **Password rules, one definition:** `spotit_password_problem()` in `config/security.php`
    (8+ chars, upper, lower, number, symbol), used by signup **and** reset; mirrored by
    `assets/js/password-rules.js`. Signup previously checked length only, reset checked four
    rules — an account could be created with a password it could never be reset to.
  - **Claiming Station tabs** — Pending review / Approved / Rejected / Archive, all views over the
    real `claims.status` (`lf_claim_tab_where()` in `services/lostfound/db.php`). New
    `auth/approve_claim.php` (admin + CSRF, conditional UPDATE) sets `pending → verified`; the
    value always existed in the enum but nothing set it. **Approved is never claimed**: the item
    stays `pending_claim` until `complete_claim.php` (photo handoff). Archive is automatic and
    deletes nothing: `claimed`, `archived`, and rejections older than `LF_REJECTED_ARCHIVE_DAYS`
    (7, approximated from `submitted_at` — there is no rejected-at column). No migration.
  - **Bug fixed:** `complete_claim.php` refused only `claimed`, so a **rejected or archived** claim
    could be completed into a handoff. It now accepts `pending`/`verified` only.
    `reject_claim.php` also accepts `verified` (ID mismatch at the window).
  - **Social Feed** = `forum.php` renamed in the UI, plus an "All / My posts" scope and a strip of
    the latest announcements read from `announcements` (linked, never copied into
    `forum_posts`). Forum posts still have **no moderation status** — they publish immediately.
    A "post approval" queue would need a new column; deliberately not added without sign-off.
  - SQL moved out of `claiming-station.php` and `forum.php` into `services/lostfound|community/db.php`.
  - **Verified:** `php -l` all pages; throwaway `spotit_t_*` DBs built from `database/schema` +
    migrations behind a separate `php -S`: signup (weak password refused, manual unverified,
    forged email vs. prefill → manual/unverified, matching prefill → linked + verified + signed
    in) and 15/15 claim checks (student 403/302, bad CSRF refused, approve ≠ claimed, double
    approve refused, rejected cannot be handed over, nothing deleted). Headless-Chrome screenshots
    of each page. **Not verified:** real Azure OAuth round-trip, sidebar flyouts on real hover
    (headless Chrome cannot hover), dashboard rows with real enabled rooms.

- **2026-11-20 (Folder restructure for the new-laptop setup — no behaviour change):** The root
  held ~20 loose files (four Python scripts, five ROI JSONs, the runtime control JSON, Docker
  files) beside the web folders, so finding anything meant knowing it already. Reorganised into
  the §1 layout: all Python under `detector/`, all detector-shared data under `data/`, all SQL
  under `database/` (plus a fresh-install `setup/` set), deployment under `deploy/windows|docker`,
  helper `.bat` files under `scripts/`. Root now holds only `index.php`, `.htaccess`, `README.md`,
  `CLAUDE.md`.
  - **What was deliberately NOT moved:** `pages/`, `auth/`, `assets/`, `uploads/`, `config/`.
    Their URLs are load-bearing — every page links to siblings by bare filename, the detector and
    `env.php` build `auth/` URLs, the Azure redirect URI is `/auth/microsoft_callback.php`,
    notification `action_url`s stored in the DB are relative to `/pages/`, and `SNAPSHOT_URL` is
    `/uploads/snapshots/`. Splitting `pages/` into sub-folders would have broken all of these.
  - **How paths were rewired:** PHP — every `__DIR__ . '/../<file>'` now points into `data/`;
    `detector_roi_file()` / `detector_ref_image_file()` (`auth/detector_state.php`) lost their
    DESK special case because the files are now uniformly `data/rois/<ROOM>.json` /
    `data/baselines/<ROOM>.jpg`. Python — `main.py`, `main_classical_only.py`, `register_roi.py`
    `chdir` to the project root at startup (`SPOTIT_SOURCE` is still resolved against the
    launch folder), so all existing relative paths keep one meaning; models resolve from
    `DETECTOR_DIR`; `SNAPSHOT_DIR` defaults to `<root>/uploads/snapshots` instead of the
    hardcoded `C:/xampp/...`, so the project works from any folder. `.ps1` scripts resolve the
    root two levels up; Docker build context is the root and now copies all of `detector/`
    (it previously copied only `main.py`, so `yolo_detector` could never import in the container).
  - **Security:** root `.htaccess` denies `data|database|detector|deploy|docs|scripts|pages/partials`,
    and each has its own deny-all `.htaccess`; `.bat/.ps1/.onnx/.csv` added to the blocked
    extensions.
  - **Verified:** `php -l` on all 123 PHP files; `tests/*.php` 51+26+21 pass, inline-script check
    clean; fresh DBs imported from `database/setup/` on MariaDB; site served by **Apache with
    .htaccess active** — 18 private paths return 403, assets 200; admin login and all 30 pages
    200 with no PHP errors; `get_rois`, `room_categories`, desk/room status,
    `get_detector_config` (API key), `save_rois` (wrote `data/rois/ROOM_1.json` + DB rows) and
    `toggle_detection_mode` (wrote `data/detection_mode.json`) all correct, no files created at
    the root; `detector/main.py DESK` replayed a clip launched from an unrelated folder (ROIs,
    baseline, MobileNetV2 all loaded from the new paths, metrics written to `data/metrics/`);
    `tests/test_yolo_helpers.py` 11/11. **Not verified:** a live RTSP camera, Windows-specific
    `.bat`/`.ps1` execution (written for cmd/PowerShell, tested only by reading), Turnstile
    against Cloudflare (test sandbox had no route to it; stubbed for the login test only).
  - Pre-existing, found while testing, **not fixed**: `main.py` ends with an unconditional
    `cv2.destroyAllWindows()`, which raises on an OpenCV build without GUI support
    (`opencv-python-headless`, which `requirements.txt` recommends for the mini-PC). Detection
    has already stopped by then, so only the exit is noisy. Room Monitor's DESK reset preview
    (`../data/baselines/DESK.jpg`, formerly `../photos/ref_image.jpg`) points at a deny-all folder
    and was a 403 before the move too.

- **2026-11-13 (Category-scoped Camera Setup editing, non-destructive; commit 6a14501):**
  Room Monitor already had a "Showing: &lt;category&gt;" display-only filter for the
  live video; Camera Setup's ROI *editor* had no category concept at all — it always
  loaded and showed every saved zone together. Direction asked for the same kind of
  filter inside the editor, but `auth/save_rois.php` **replaces the whole room** on
  every save, which makes a naive per-category view dangerous: show only "Mouse",
  save, and every other category's zones are gone. Fixed by keeping the filter purely
  cosmetic client-side — `editorRois` always holds every category in memory;
  `renderRoiList()`/`redrawEditorCanvas()` filter what they *draw*; `saveRoisToSystem()`
  is unchanged and always sends the complete array. `categoryOfRoi()` resolves a zone's
  category server-side-first (explicit assignments from Room Monitor's own category
  editor), falling back to the same keyword match `auth/room_categories.php` uses for
  labels it hasn't seen yet. `discardSuggestions()` was also scoped to the active
  category — it previously wiped every unreviewed suggestion regardless of which
  category was in view, which would have silently discarded an earlier, different
  category's still-pending scan.
  - Verified on an isolated test DB (room ZZT4): save 2 monitors -> simulate reopen ->
    switch to Mouse -> accept a new mouse -> save -> both monitors AND the mouse
    persist; `room_categories.php`'s own resolution re-buckets them correctly. Six
    client-side logic checks (categoryOfRoi, the dedup-vs-merge distinction, discard
    scoping) run directly in Node against the shipped code, including proof that two
    genuinely distinct adjacent items (a mouse beside a keyboard) are not treated as
    duplicates by the existing 0.5 IoU dedup threshold.
  - Also re-verified (not a code change) that Room Monitor's *live* category filter
    still doesn't touch detection: set it to "Mouse" for a test room, then POSTed a
    real monitor-zone detection through the same API-key endpoint `main.py` uses —
    inserted and surfaced via `get_detections.php` exactly as normal.
  - Checked and found **not a bug**: a claim that suggestions are "capped at the
    number of saved ROIs." `ROOM_1` has zero saved ROIs and still returns 40
    suggestions from one scan; `MLH305` has 6 saved ROIs and returns 19.
    `suggest_rois()` runs `detect_tiled()` over the full native frame with no
    reference to any saved-ROI count anywhere in the code. The real problem in a
    crowded room (ROOM_1, ~20+ real workstations, 40 overlapping on-screen labels) is
    review workload, not a cap — which the category filter above now addresses.

- **2026-11-13 (Auto-ROI made the primary Camera Setup workflow; commit 4665ba2):**
  Camera Setup's suggestion panel offered the same 4 hardcoded checkboxes for every
  room and was styled as a secondary "experimental" feature. It is now category-driven
  (`loadSuggestClasses()` in `pages/camera-setup.php` reads the room's real
  `auth/room_categories.php` categories and maps each to a COCO class client-side,
  mirroring — and must be kept in sync with — `yolo_detector.LABEL_TO_CLASSES` and
  `auth/suggest_rois.php`'s `SUGGEST_CLASSES` allowlist) and restyled as the first
  thing an admin does, with manual drawing framed as "for whatever the scan misses."
  A category with no COCO class (oscilloscope, power supply, PC unit, ...) now shows
  "not auto-detectable — draw manually" instead of silently offering nothing. This
  makes a brand-new room's setup work with zero code changes: verified by creating a
  test room (ZZT3) against an isolated test DB, confirming it inherits sensible
  defaults, running the real `suggest_rois()` pipeline on a real labeled frame,
  accepting a subset, saving, reloading, and confirming MLH301/MLH305/ZZT1's
  `registered_lab_items` rows, `rois_*.json` files and `room_categories.json` entries
  were byte-identical before and after (full method in the session's own report, not
  duplicated here).
  - **`yolo_detector.suggest_rois()`:** added a 0.45 w/h aspect-ratio floor for
    monitor/tv candidates. Measured on `photos/ref_image_ROOM_1.jpg`: the room's dark
    doorway scored 0.77 as "tv" (w/h 0.27) while every real monitor on the same frame
    measured w/h >= 0.60. Scoped to monitor candidates only (tv, or laptop standing in
    for a monitor) — plain laptop detections are untouched, no evidence here says they
    misbehave the same way.
  - **`main.py`:** the suggestion result now names which RTSP profile (`stream1` vs
    the 640x360 `stream2` fallback) actually supplied the frame, with a UI warning
    when it's the sub-stream — `source_w`/`source_h` alone named the symptom, not the
    cause. The suggestion step already used the raw full-resolution frame (captured
    before `rescaleFrame`), never a browser preview or the monitoring frame; that part
    needed no fix, only this visibility.
  - **Evaluated and NOT shipped:** a finer (3,3) suggestion tiling grid (vs the
    default (2,2)) — modestly improved 2 of 6 registered keyboards/mice on
    `rois_MLH305.json` ground truth but cost ~2x YOLO latency and ~40% more proposals
    to review, a net loss against reducing admin workload.
  - **Known, unresolved limitation (native-resolution frames do not exist anywhere in
    this repo or `C:\SPOTIT_Test_Backups\`):** every stored MLH301/MLH305/ROOM_1 image
    — baselines, `ref_image_*`, the lab test backups — is already the halved 1152x648
    detection-frame size, never the native 2304x1296 the camera actually delivers (see
    `capture_ref.py`'s 50% rescale, §7). Both registered mice in `rois_MLH305.json`
    (24x17px and 43x35px at this resolution) go undetected by YOLOX-S regardless of
    tiling grid or confidence threshold — confirmed with 4x-upscaled crops at their
    exact registered coordinates, no mouse-class detection at any score. This looks
    like a genuine resolution floor, not a suggestion-logic bug, but is UNVERIFIED
    against real native-resolution input — that test needs an actual camera capture,
    which this session did not have access to (home DESK only — see
    `testing-evidence-constraints` in the assistant's memory). Tumbler-over-keyboard
    detection was explicitly left untouched, per direction, and is a separate item.

- **2026-11-13 (Website backlog closeout — WEB-01–16, CSRF hardening; commits
  1c1be2b, 2de6499):** Closed the remaining open items in `md_files/MASTER_ISSUES.md`
  §3 and did the pre-hosting security pass §7a/§3 of this file ask for. No detector
  logic, thresholds, ROIs, or calibration files were touched.
  - **WEB-02:** Landing page "Engineers" label -> "Student Researchers".
    **WEB-01:** re-read every claim on `index.php` against §3/§3a — nothing else
    overstated, no change needed.
  - **WEB-06:** Analytics' "Avg. Confidence Score" card now has a tooltip with the
    real formula (50% template-match delta + 30% ROI change% + 20% count deviation,
    capped 0-100) and says plainly it is not a calibrated probability. Full formula
    for the manuscript/viva: see `auth/ingest_detection.php` lines ~231-258 — it's
    unchanged, just now explained in the UI.
  - **WEB-05:** left the Deviation column as-is per instruction; two option writeups
    were given directly to Sab, not committed here (no decision to re-litigate).
  - **WEB-10:** "Dispensing Room" is now the one consistent pickup-location term
    everywhere a claim instruction appears (was a mix of "dispensing window",
    "CEAT building lobby", "CEAT dispensing window"). `lost-thread.php`'s item
    cards, claim modal and detail modal now show "Found in `<room>`" and
    "Pickup: Dispensing Room" as two separate lines instead of one blended one;
    same split added to `dashboard-student.php`'s My Claims row. No per-room pickup
    setting or invented room number — pickup is still the single physical location
    §3c already assumed. Verified with two manually-surrendered items AND two
    CCTV-recovered unregistered items across two different test rooms (ZZT1, ZZT2)
    showing the same pickup line.
  - **WEB-03/04/07/08/09/12/13/14/15/16:** re-verified against current code/DB
    rather than the Nov 8 report — all still correct as the Nov 11-13 entries below
    already fixed them (Turnstile is real `siteverify`, MS OAuth never auto-grants
    admin, mailer has a real `resend`/`mail`/`log` driver chain, KPI cards link out,
    event-log tabs/counts are real, My Posts layout and the dashboard inline-script
    bug both still hold fixed). No regressions found.
  - **Security pass (CSRF):** CSRF tokens previously existed only on the pre-login
    forms. Every other session-authenticated `auth/*.php` endpoint that changes data
    (~30 of them — claims, detection review, room/ROI config, settings, forum,
    donation processing...) took no token at all. Added `spotit_require_csrf()`
    (`config/security.php`), called from all of them; detector-key endpoints and the
    login/signup/reset token are untouched since neither rides a browser session.
    Token is emitted once per page as `window.SPOTIT_CSRF` by `_sidebar.php` and
    attached automatically by `spotitFetch()`; the handful of raw `fetch()` call
    sites got the header added by hand.
  - **Security pass (found while sweeping, not CSRF):** `auth/clear_snapshots.php`
    had no authentication at all — any anonymous POST from any origin could wipe
    every non-baseline file in `uploads/snapshots/`. Now admin/staff + CSRF-gated.
    `pages/admin-audit.php` had its admin guard commented out and `$user_role`
    hardcoded to `'admin'` for every visitor — fully rendered for an anonymous
    request. Restored the standard `_guard.php` gate. `auth/get_room_status.php`
    and `auth/get_desk_status.php` had no auth check at all; added the same
    admin/staff check their sibling status endpoints already use.
  - **How this was verified:** isolated `spotit_test_*` DB clones (already existing
    from the Nov 11/12 harness, see memory `isolated-e2e-harness`) behind a
    `php -S` router with a `/__login` session shortcut, run through XAMPP's own
    `php.exe` (the PATH one has no `pdo_mysql`). Added a second test room `ZZT2` for
    the two-source-rooms check above. Confirmed end to end: manual surrender ->
    student claim -> staff handoff closes the chain; a registered-equipment
    recovery stays out of Lost & Found while an unregistered-item recovery becomes
    claimable; notifications reflect the real event state; Settings and My Posts
    create/edit/delete all persist across reload. Every page was re-fetched as
    anonymous/student/admin to confirm no guard regressed (this is how the
    `admin-audit.php` gap above was actually found). `detection_mode.json` was
    touched by this traffic exactly as the Nov 11/12 harness notes warned it would
    be, and was restored via `git checkout` immediately after — confirmed clean.
    No real `uploads/snapshots/` files were touched.
  - **Real Chromium click-through (not just DB-level), requested after the first pass:**
    installed `websocket-client` and drove headless Edge via its own
    `--remote-debugging-port` with a ~40-line hand-rolled CDP client (no Selenium/
    Playwright needed) against the same isolated test app. Clicked the actual buttons —
    not the underlying JS functions — for the four flows the new CSRF checks touch:
    Record Surrender, Submit Claim, the Pending-Claims-Queue row → Complete Handoff, and
    Verify Event → Mark Recovered, chaining the claim one flow submits into the next
    flow's completion. 13/15 scripted assertions passed; the 2 that didn't were the test
    script's own result-capture shim returning null, not real failures — both outcomes
    were confirmed correct by reading the DB directly afterward (the completed claim
    carried the exact name typed into the real form field; the detection's status was
    `recovered`). Full method and gotchas (the `pip install`/`tasklist` combo getting
    blocked as "Undermining Oversight", filtering `Stop-Process` to the one PID this
    session launched rather than all of `msedge.exe`) are in memory `isolated-e2e-harness`.
    Known leftovers in the test DBs/`uploads/snapshots/` from this and prior sessions are
    listed there too; nothing was deleted without separate approval, per
    `deletion-needs-explicit-approval`.

- **2026-11-13 (Sidebar simplification):** `pages/_sidebar.php`'s admin side had grown to
  22 links across 6 sections (Monitoring/Lost & Found/Management/My Activity/Community/
  Account) with no distinction between pages opened every shift and pages opened a few
  times a semester. Regrouped, same destinations/permissions, no page merges:
  - **Daily-use pages promoted to an unlabeled top group** (the most visually prominent
    position): Overview, Room Cameras, Alerts, Claiming Station.
  - **Lost & Found** keeps Event Log, Surrender Log, Recovered Items, Donation &
    Retention — day-to-day lost-and-found work, one level down.
  - **Setup & Management** (new, demoted group): Inventory Monitor, Camera Setup, Room
    Setup, Live Sandbox Test, Analytics & Audit, Users, System Logs — infrequent
    setup/admin tools that were previously mixed in at the same visual weight as Alerts.
  - Student sidebar already led with Lost & Found (Browse Items/My Claims/My Posts) —
    left that structure, just reordered (Browse Items, My Posts, My Claims) to put the
    two most-used pages first.
  - Admin's "My Posts" moved from its own one-item "My Activity" section into the shared
    Community section (next to Announcements/Forum, which it's actually part of).
  No `active_page` keys, hrefs, or role gates changed — verified by re-sweeping every
  sidebar link on both roles (correct URL + correct active-highlight) in the same
  browser-harness run as the fixes above.

- **2026-11-13 (Website polish pass — workflow/label fixes, pre-sidebar):** Walked both
  roles' navigation looking for dead buttons, broken links, misleading labels, and pages
  disagreeing about the same record. Confirmed and fixed, each a real bug not just a
  cosmetic nit:
  - **Notification deep links 404'd.** `auth/complete_claim.php`, `reject_claim.php`, and
    `create_announcement.php` stored `action_url` with a `pages/` prefix, but every
    consumer (`handleNotifClick` in `assets/js/spotit.js`) already runs from inside
    `/pages/`, so the link resolved to `/pages/pages/...` → 404. `complete_claim.php`'s
    `claim_approved` notification also pointed students at `claiming-station.php`, which
    is `spotit_require_admin()`-gated — even a working link would have bounced them
    straight back out. All three now point students at `lost-thread.php` /
    `announcements.php` with no prefix, matching the one call site that already did this
    correctly (`submit_claim.php`'s `new_claim` notification).
  - **Dead Claim button.** `pages/dashboard-student.php`'s "Recently Recovered" preview
    showed a Claim button for `pending_claim` items too, which `auth/submit_claim.php`
    always rejects (`status != 'recovered'`) — a generic "already claimed" error with no
    indication the button shouldn't have been there. Now shows a "Claim Pending" badge
    instead for that status, same pattern `pages/lost-thread.php` already used correctly.
  - **Room Setup status wording regressed.** `pages/room-setup.php` computed its own
    Active/Offline binary instead of using `ms_room_connectivity_status()` (the helper
    every other page already migrated to — see the 2026-08-21-era fix this helper itself
    documents), so a room paused by the mass-deviation auto-gate or mid-calibration showed
    the same red "Offline" as an actually disconnected camera. Now uses the shared helper.
  - **Alerts' "Mark Recovered" hid the registered-vs-unregistered outcome.** Clicking
    Recovered on CCTV Deviation/Confirmed Missing rows always said "Item marked as
    recovered," regardless of whether the item was registered lab equipment (never
    claimable) or an unregistered item (becomes claimable) — `dashboard-admin.php`'s event
    pop-up already showed this distinction via `ms_action_prompt()`; Alerts' own Verify
    modal had no equivalent. Added the same hint before the click and made the toast use
    `update_event_status.php`'s own `message` field after it.
  - **lost-thread.php disagreed with itself.** Filter-tab counts ("All Items (14)" etc.)
    were hardcoded literals next to a Thread Summary card computing the real counts from
    the same table — now both read from one set of real queries. The "Pending Claim"
    status-filter dropdown also always returned zero results (`"pending".includes(
    "pendingclaim")` is never true); fixed the comparison direction.
  - **inventory-monitor.php's filter pills showed wrong counts for up to 10s** on every
    load — `startAutoRefresh()` only started the 10s interval, never calling `refreshData()`
    immediately first. Now does both.
  - **forum.php's linked-detection status never changed.** Posts auto-created for a
    detection event hardcoded `'status' => 'Detected'` forever, even after staff recovered
    or dismissed it — the same staleness `auth/get_notifications.php` already re-derives
    for its own notifications. Now joins live state via `ms_detection_status_map()`, and
    the status color only reads alert-red while the event is still open. Also: `sharePost()`
    claimed "Link copied to clipboard" without copying anything (now really copies via
    `navigator.clipboard`), and `savePost()` claimed "saved to your bookmarks" when no
    bookmark feature exists anywhere in the app (now says so honestly).
  - **Settings' System tab and Profile's edit/password/deactivate actions were UI
    theater.** The System tab's 4 toggles and the 4 threshold inputs were already
    (correctly) excluded from `save_settings.php`'s whitelist, but nothing on the page
    *said* that — toggling one still showed the unsaved-changes bar and a "Preferences
    saved" success toast. Now shown disabled with a "Not Yet Supported" badge instead.
    `pages/profile.php` was worse: its own docblock claimed data came from
    `auth/get_profile.php`, which didn't exist — every account saw identical hardcoded
    fake values (ID "2021-00001", "Claims Submitted 2", "Account Age 14 days", ...), and
    Save/Change Password/Deactivate Account all faked success with zero backend calls
    (Deactivate's toast said "deactivation submitted" and just logged the user out,
    leaving the account fully active — actively misleading for a security action). Built
    the real `auth/get_profile.php` (read-only: real `users`/`user_profiles` data and real
    claims/posts/account-age counts, no new editable field or write path) and reused it on
    `settings.php`'s Account tab (which had the identical hardcoded-date problem — "Account
    Status: Active", "Registration Date: June 1, 2026" for every user). The three write
    actions are now honestly labeled "Not Yet Supported" rather than faked — building real
    `update_profile.php`/`change_password.php`/`deactivate_account.php` endpoints was
    treated as a new feature, out of scope for this polish pass, consistent with "don't
    build new settings features" extended to Profile's analogous case.

  Verified via the same isolated `spotit_test_*` DB + headless-browser harness as the Nov
  13 claiming-station fix (see below) — 116/116 real click-through checks pass, including
  this round's fixes alongside a full sidebar re-sweep (next entry). No production data,
  `detection_mode.json`, or the real snapshot folder were touched (verified and restored
  where the test run did touch `detection_mode.json` — `auth/update_event_status.php`
  writes it unconditionally regardless of which DB is active, same caveat as the Nov 11
  harness notes).

- **2026-11-13 (Integrated regression pass — Claiming Station could not complete a real
  student claim):** Full integrated regression across manual surrender, simulated CCTV
  events, and notifications/snapshots, run against isolated `spotit_test_*` DBs (`php -S`
  router + env-var DB overrides, same harness as the Nov 11/12 runs — see memory
  `isolated-e2e-harness`) plus a real headless-browser click-through (Edge, CDP, two
  isolated browser contexts for the admin and student sessions — no selenium/playwright
  install available this session, so a minimal CDP driver was written instead).
  34/34 server+DB checks and 19/19 real click-through checks passed after one fix:
  `pages/claiming-station.php`'s Pending Claims Queue fetched `claims.id` (the only id
  `auth/complete_claim.php` accepts) in its SQL but **dropped it before rendering**, and
  the queue rows had no click handler at all — staff had no way to open a specific pending
  claim. The page's only working "Complete Handoff" path (Step 1 → 4) sent `claim_id =
  recovery_id` instead, a different autoincrement sequence that only matches `claims.id`
  by coincidence (confirmed on live test data: recovery_id 21 vs its own claim's id 8).
  So a student-submitted claim could essentially never be completed through the actual
  UI — `complete_claim.php` would return "Claim not found." Fixed by keeping `claims.id`
  through to the row (`$pending[]` now carries `claim_id`, plus `room`/`contact`/`desc`
  columns added to the query) and adding `selectPendingClaim()`, wired to each queue row's
  onclick, which sets `selectedItemId` to the real claim id and prefills Step 2 from the
  student's own submission. The old Step-1 "browse available items" path is left in place
  for visibility, but `completeClaim()` now refuses to submit for an item selected that way
  (`selectedViaClaim` flag) with a clear toast instead of a dead-end "Claim not found" at
  Step 4 — confirmed blocked in the browser suite. No backend file changed; `complete_claim.php`,
  `submit_claim.php`, `record_surrender.php`, and the registered-vs-unregistered event-kind
  logic (`auth/event_kinds.php`) all verified correct as-is (CCTV-simulated registered
  equipment stays out of Lost & Found; an unregistered item becomes claimable exactly once;
  two detections on the same zone no longer collide on disk, confirming the Nov 12 snapshot
  fix still holds). `detection_mode.json` was touched by the test run (`update_event_status.php`
  writes to it unconditionally, not just in local mode) and restored via `git checkout` —
  worth knowing if a future isolated test run needs to snapshot/restore it deliberately.

- **2026-11-13 (Phase 2C — My Posts made real; no CCTV involved):** `pages/my-posts.php`'s
  listing and empty state were already real (queried `forum_posts` by session `user_id`), but
  every action button on the page was fake: `submitPost()` never called any endpoint and just
  showed a success toast, `editPost()` said "coming soon," and `deletePost()` faded the DOM row
  and showed a toast without touching the database. Two endpoints didn't exist anywhere in the
  app (not even on `pages/forum.php`, whose own `removePost()`/`removeComment()` are the same
  kind of fake and are **not** touched here — out of this phase's scope): `auth/forum_delete_post.php`
  (soft-deletes via the existing `forum_posts.is_removed` column) and `auth/forum_update_post.php`
  (updates title/content/category/flair). Both check `user_id` ownership (403 on mismatch) and
  refuse an admin-locked thread (`is_locked`) even for its own author, mirroring the lock check
  `forum_submit_comment.php` already does. `my-posts.php`'s Edit button now reuses the existing
  "New Post" modal pre-filled from a `postsData` map embedded in the page (no new UI, per scope);
  Save/Submit routes to update-vs-create based on whether an edit is in progress, then reloads to
  re-render from the DB. Verified over HTTP only (no browser) against the `spotit_test_*` DB clones
  via a scratch `php -S` router with a `/__login` session shortcut (session-only; no CSRF/Turnstile,
  which are UI concerns unrelated to this fix) — see [[isolated-e2e-harness]] in memory. Confirmed:
  honest empty state for two fresh accounts; a created post appears only on its author's page;
  edit persists across a reload; delete is a soft-delete (`is_removed=1`, row kept) and the page
  returns to the empty state; a locked thread blocks edit/delete for its own author; and a second
  account's direct POST to update/delete someone else's post is rejected 403 and leaves the row
  unchanged. The actual on-screen click-through (opening the modal, clicking Edit/Delete in a
  real browser) was **not** run — Selenium/Playwright weren't available in this session and
  installing one was declined by the permission layer — so that layer is UNVERIFIED, though the
  rendered HTML was confirmed to carry the right `onclick="editPost(<id>)"` /
  `deletePost(<id>)` wiring.

- **2026-11-12 (Snapshot A filenames made unique per event — the "unique per-event
  names" follow-up noted below):** `auth/ingest_detection.php` used to "preserve" the
  filename main.py sent (`{label}_registered_N.jpg` / `{label}_snapshot_A.jpg`) verbatim
  whenever it matched a safe-characters regex — which it always did, since main.py always
  sends exactly that shape. Because main.py reuses the same name for every event on a given
  ROI, a later event silently overwrote an earlier event's evidence file on disk while the
  DB still pointed a detection row at it (this is the "Evidence caveat" below). Fixed in
  `auth/snapshot_naming.php` (`spotit_unique_snapshot_filename()`): every upload now gets
  `{date}_{room}_{zone}_a_<uniqid>.jpg`, the client-supplied name discarded except for its
  extension. **main.py's own local capture naming is deliberately untouched** — it still
  reuses the same local filename for its progression-sequence lookup
  (`registered_seq_count`), and that is fine: this fix only changes what the file is
  persisted under server-side, which is the copy that actually matters for the evidence
  trail. `uploads/.htaccess`'s evidence-deny `<FilesMatch>` gained `_a_[a-f0-9]+\.` (the new
  shape) and `_snapshot_[AB]\.` (a real gap found while fixing this: legacy tier-2/
  unregistered-item Snapshot A/B files — `{label}_snapshot_A.jpg` — never matched the old
  `_registered_`-only pattern and were served publicly). Snapshot B's own naming
  (`{date}_{detection_id}_b_<uniqid>.jpg`, in `ingest_detection.php`'s `snapshot_b` action)
  was already unique per event and is unchanged. Verified against `spotit_test_*` DBs (the
  isolated e2e harness, `ZZT1` room): two detections for the same room+zone, with the first
  resolved before the second fires, now produce two distinct files, and the first file's
  original pixels are provably still intact (read back and diffed) after the second upload —
  reproducing and then disproving the collision the old code had. 21/21 new checks in
  `tests/test_snapshot_names.php`; existing `test_event_kinds.php` (51), `test_feed_state.php`
  (13) and `check_inline_scripts.php` unaffected. Historical rows from before this fix still
  collide on disk exactly as the Evidence caveat describes — this fix prevents new collisions,
  it does not reconstruct lost history.

- **2026-11-12 (CCTV snapshot evidence viewer; evidence files no longer public):**
  - `auth/snapshot.php?f=<file>` is the only way to fetch detection snapshots and claim
    selfies: session required; admin/staff any file; students only the snapshot of an item
    currently claimable; bare file names only, realpath confined to `uploads/snapshots/`.
    `uploads/.htaccess` denies direct requests for `*_registered_*`, Snapshot B `*_<id>_b_*`
    and `claim_*` (placed AFTER the media allowlist — Apache applies the last matching
    `<FilesMatch>`, which is why a first attempt placed earlier had no effect). Live, clean
    and `*_baseline.jpg` frames stay public (live viewer / ROI editor).
    `ms_snapshot_url()` / `ms_snapshot_info()` in `service_bootstrap.php`; every page and
    endpoint that showed a snapshot now goes through them (dashboard, Alerts, Inventory,
    Lost & Found items, Desk Sandbox, donation).
  - Admin dashboard pop-up: the decorative SVG "camera view" is replaced by the real
    Snapshot A / B with room, label, status and timestamps; thumbnails open a shared
    full-resolution lightbox (`spotitOpenImage()` in `spotit.js`); a missing B reads
    "No follow-up snapshot available". Event-log rows show a real Snapshot A thumbnail.
    Alerts' snapshot modal reuses the lightbox and wording.
  - **Evidence caveat, surfaced in the UI:** the detector names files
    `{label}_registered_{n}.jpg` and reuses the name, so only 6 of the 47 Nov 3 rows still
    point at their own event's pixels; 41 point at a file rewritten by a later event (last
    writes 14:47 MLH305, 15:35 MLH301). The viewer shows the file's write time and a note
    when it post-dates the event. Capture naming was NOT changed (frozen for the lab test);
    unique per-event names are the follow-up.
  - Found while testing: `inventory-monitor.php` called `_logEventColor()`, a private helper
    of `get_inventory_status.php` it never loads, so its whole data load threw and the page
    showed "No detection log records found" (the catch was silent; it now logs). Single
    definition `ms_log_event_color()` in `auth/event_kinds.php`.

- **2026-11-11 (Final demo stabilisation — end-to-end acceptance on an isolated environment):**
  Verified the complete workflow with REAL writes on `spotit_test_*` databases (structure
  cloned from the live DBs, seeded with the two rooms + a `ZZT1` test room), served by a
  separate `php -S` process whose environment overrides the `*_DB_NAME` values — Apache and
  the real DBs were never touched. 48 API/DB/page checks + 23 headless-Chrome checks on the
  real pages pass. Fixed on the way (all small, all verified by re-running the suites):
  - `complete_claim.php` printed `Undefined variable $receipt` before its JSON (computed
    after the notification that quoted it) → the Claiming Station could not parse a
    successful hand-off. Receipt now computed first.
  - `submit_claim.php` stored `claim_id = NULL` on the staff "new claim" notification.
  - `get_notifications.php`: `type=a,b,c` is now an `IN` list (the notifications page's
    category pills sent a comma list that matched nothing); every notification about a
    detection now carries the event's CURRENT state (`event_status`, `event_status_label`,
    `event_closed`, `event_missing`) and a `link` to `dashboard-admin.php?event=<id>`, which
    opens that event's pop-up (`openLinkedEvent()`); ties on `created_at` ordered by id.
  - Admin dashboard: bell panel never opened (inline-styled panel toggled a class that only
    `.notif-panel` has; `#notifPanelTs` missing → TypeError; "Mark all read" called an
    undefined `markAllRead()`); validation buttons (`submitValidation`) showed a toast
    without saving — now POST `validate_detection.php`; KPI cards are links (WEB-04) and
    "Pending Validation" counts only OPEN events awaiting review (WEB-14; it used to include
    41 already-recovered events). `ms_dashboard_kpis()` in `services/monitoring/db.php`.
  - `inventory-monitor.php`: `#alerts` handler ran before `let currentFilter` (TDZ error).
  - `my-posts.php` (WEB-08): missing `.stat-grid` wrapper closed `.page-body` early so only
    the stat cards scrolled; "Post History" was hardcoded, now the user's own months.
  - `spotit.js`: `markAllNotifsRead()` refreshes the sidebar badge immediately.
  - Room Monitor: second dropdown = room-specific equipment categories (DISPLAY ONLY — the
    detector keeps monitoring every ROI; verified by replay: only the selected label's box
    is drawn and it still fires MISSING). `auth/room_categories.php` stores categories and
    per-ROI assignments in `room_categories.json` (never in the ROI files); the editor is a
    modal listing the room's saved ROIs (`registered_lab_items` ∪ `rois_<ROOM>.json`), no
    `prompt()`. `display_filter.labels` is an exact list; `main.py` prefers it over keywords.
  - YOLO ROI suggestions: cross-class duplicates (tv + laptop on one monitor) deduped.
  Not verified tonight (needs hardware): live camera disconnect/reconnect (WEB-07 UI states
  are unit-tested and the no-camera run passed), the real Turnstile login, and the lab
  camera password stored for MLH301/MLH305. Startup/rollback: `md_files/LAB_STARTUP_2026-11-12.md`.

- **2026-11-11 (Nov 12 lab readiness — UNCOMMITTED at time of writing):**
  - **YOLO** (`yolo_detector.py`, `models/yolox_s.onnx` = OpenCV Model Zoo YOLOX-S, COCO-80,
    Apache-2.0, run via cv2.dnn — no PyTorch). Names object classes → beyond §8's
    presence-only gate: **experimental, needs adviser sign-off**. Uses: (1) `pipeline=yolo`
    mode (expected class on ROI → PRESENT, person over ROI → OCCLUDED, else ABSENT; ROIs YOLO
    cannot see on their own baseline, or with no COCO class — oscilloscopes, power supplies —
    fall back to the MobileNetV2 gatekeeper and the console says so); (2) **person guard**
    (`SPOTIT_PERSON_GUARD`, on; gatekeeper + yolo modes): ABSENT held as OCCLUDED while a
    person covers ≥20% of the ROI, and the stuck-occlusion escape cannot fire — evidence:
    obstruction trials 0.6–1.0 person coverage throughout, real removals only brief bursts;
    (3) left-item person filter; (4) ROI suggestions.
  - **Mode selector**: `pipeline` ∈ classical | gatekeeper | yolo — Room Monitor dropdown,
    Desk Sandbox toggle, whitelisted in `toggle_detection_mode.php`.
  - **ROI suggestions**: `auth/suggest_rois.php` → `runtime/suggest_{ROOM}.request.json` →
    `main.py` runs tiled YOLO on the FULL-res frame → `runtime/suggest_{ROOM}.result.json` in
    detection-frame coordinates → Camera Setup ROI editor (dashed orange, review, normal
    Save). Refused on resolution mismatch. Local mode only (shared runtime/ folder).
  - **Texture check limited** (`SPOTIT_TEXTURE_KEYWORDS`, default keyboard/oscilloscope/
    power supply): Fix 3A had broken mouse removals (lifted mouse leaves pad edges) —
    mouse2 removal caught again on the recordings.
  - **Unregistered branch rewritten**: registered ROIs masked out; YOLO person filter;
    IoU tracking so `objectN` ids/timers are stable; "taken" (Snapshot B) only after 1.5 s
    gone; replay-aware clock (was wall-clock, so replays of this branch were meaningless).
  - Also: `main.py` puts its own folder on `sys.path` (under `python -I` the YOLO import
    silently failed); FileStream `__init__` repaired (WEB-07 edit had broken replay mode).

- **2026-11-11 (Admin dashboard event pop-up made real; stage label fixed):**
  - The Admin Dashboard event pop-up was entirely mock: rows passed a room code into a
    hardcoded `modalData` object of three invented June events, and Recovered / Dismiss /
    Confirm only showed a toast. It now loads the real event from `get_detections.php?id=`
    (new, additive filter) and posts to `update_event_status.php` — the same authenticated
    endpoint the Alerts page uses — after a confirmation whose wording comes from
    `ms_action_prompt()` (equipment: "will NOT be added to Lost & Found"; unregistered:
    "taken into custody… becomes claimable"). Closed events disable the buttons.
  - Event-log tabs: counts were hardcoded ("All (11)…") and tabs did not filter. They now
    count and filter the latest 20 real events (`ms_status_bucket()`).
  - `get_detections.php` `stage` ignored the status, so 41 recovered events showed
    "Confirmed Missing". `ms_detection_stage()` now takes the status (and whether staff set
    it); timer escalations read "Escalated — awaiting staff check". `stage` keys unchanged.
  - `ms_detection_stage()` now has ONE definition, in `auth/event_kinds.php`;
    `services/monitoring/db.php` and `service_bootstrap.php` load it instead of each
    keeping a copy (the two copies had already drifted).
  - Still mock in the same pop-up: the validation buttons (`submitValidation`) and the
    snapshot drawing.
  - **Follow-up fix (browser test failed):** the dashboard's main inline `<script>` had no
    closing tag (since at least commit 2ab5707), so the browser parsed the next HTML comment
    as JavaScript, threw a SyntaxError and discarded the entire block — no inline dashboard
    function ever existed. Added the missing `</script>`. Side effect: the onboarding tour
    config in that region now loads too, so the first-time tour may appear once.
    `tests/check_inline_scripts.php` now fails any page with an unclosed/nested `<script>`.
    PHP lint cannot catch this class of bug — verify page JS in a browser.

- **2026-11-11 (Registered equipment kept out of lost & found):** `update_event_status.php`
  used to create a student-claimable `recovered_items` row for ANY event staff marked
  *recovered* — including lab keyboards and oscilloscopes. Now (`auth/event_kinds.php`):
  - An event is **registered equipment** when its room has a `registered_lab_items` row with
    `roi_label` = the event's zone — any tier (MLH301's equipment is tier2). Otherwise it is an
    **unregistered item** (`objectN` or a relabelled left item).
  - Staff "recovered" on equipment: status still `recovered` (API unchanged), but no
    lost-and-found row, no student notification; logged as returned to the lab.
  - Staff "recovered" on an unregistered item = custody confirmation → claimable (once only).
  - A `confirmed_missing` with no `verified_by` was set by the 30/60-min timer, not a person:
    the admin event log and `get_detections.php` (`staff_confirmed`, `status_label`) show it
    as "Escalated — awaiting staff check". Other pages still say "Confirmed Missing".
  - **No migration.** Known gap: kind is derived from the *current* ROI list, so an event for
    an ROI later deleted would read as unregistered. Storing the kind at ingest needs a column.
  - **Demo note:** DESK's registered phone/laptop/tumbler are now equipment too — demo the
    claiming flow with an unregistered left item (`objectN`) or a manual surrender.
  - Tests: `C:\xampp\php\php.exe tests/test_event_kinds.php` (31 pure-function checks).

- **2026-11-11 (Fix 3 — texture check + LOW VISIBILITY, experimental):** In `main.py`.
  - **3A texture check (`SPOTIT_TEXTURE_GATE`, on):** PRESENT now also needs the item's
    Canny edge density to be ≥ 0.75 of its baseline value. Reason: MobileNetV2 scored bare
    desk 0.79–0.88 against keyboard2's template (RD-01 flicker). Safeguard: the
    stuck-occlusion escape only fires once texture is < 0.50 of baseline, so a resting hand
    cannot time out into MISSING.
  - **3B LOW VISIBILITY (`SPOTIT_LOW_VIS`, on):** ROIs whose here/gone templates are ≥ 0.75
    similar at calibration (on the lab data: only mouse1, 0.79–0.89) are shown grey, never
    alert, and are left out of `live_roi_state.json`.
  - **Offline evaluation** (main.py's own code on the Nov 3 screen recordings — not raw
    footage): genuine removals caught 8/9 (was 9/9 — mouse2 at 14:39:27 lost; it was
    borderline in both versions), obstruction false alarms 1/2 (was 2/2 — oscilloscope_mid
    fixed, keyboard1 14:06:30 remains), no alert raised that the old code did not.
  - **Not done:** 3C (longer confirmation) — on the lab protocol, real removals produced
    unbroken ABSENT runs of 1.1–3.9 s vs 4.6 s for the obstruction, so a longer threshold
    would lose removals. `MISSING_CONFIRM_SEC` stays 1.0.

- **2026-11-11 (Fix 2 — obstruction handling, controlled experiment):** Two changes in `main.py`:
  - **2a, on:** OCCLUDED now *resets* the absence timer, so MISSING needs an unbroken
    ABSENT streak of `MISSING_CONFIRM_SEC` (still 1.0 s). Previously OCCLUDED only paused it,
    so flicker during an obstruction added up (MLH305 keyboard2 14:06:25 → false MISSING).
  - **2b, ring guard, OFF by default** (`SPOTIT_RING_GUARD=1` enables): an ABSENT verdict is
    held as OCCLUDED while a ring around the ROI differs from a slow (~30 s) running-average
    background; with it on, the stuck-occlusion escape also requires a clear ring instead of
    in-box stillness. `ring_fg` and `ring_guard` are logged in `detection_metrics_v2.csv`
    either way.
  - **Why off:** offline evaluation on the Nov 3 recordings (8 analyst-labelled removals,
    2 obstructions): old rule 8/8 removals, 2/2 obstruction false alarms; 2a alone 7/8, 1/2;
    2a + guard at 0.10 only 3/8 removals — in the lab protocol the tester stays at the desk,
    so the ring stays busy for the whole removal. Synthetic replay confirms the guard's
    mechanism (static occluder never → MISSING; clean removal still → MISSING) but that is
    not lab evidence. The remaining obstruction false alarm (keyboard1 14:06:29) is 7 s of
    *direct* ABSENT — a presence-model problem no timer fixes.
  - Evaluation scripts were run from a scratchpad, not committed; the method (clock
    alignment, ORB registration of screen recordings, overlay masking) is in memory notes.

- **2026-11-11 (Calibration resolution guard — Fix 1 of the RD investigation):** `main.py`
  used to "fix" a live/baseline size mismatch by stretching the baseline photo, while the
  ROI boxes and presence templates stayed at the old resolution — every verdict afterwards
  compared the wrong pixels, silently. Triggered by the Tapo delivering 1920×1080 at home
  against 2304×1296 baselines (halved: 960×540 vs 1152×648); also reachable through the
  silent `/stream2` fallback. Now:
  - `check_calibration()` holds detection (no verdicts, timers frozen, `live_roi_state.json`
    not rewritten) and shows **RECALIBRATION REQUIRED** whenever the live frame, baseline
    and ROI coordinate space disagree. **No automatic ROI scaling, by design** — a different
    resolution can also be a different crop, and nothing here can prove alignment.
    Recapturing the baseline and redrawing ROIs clears it.
  - `save_rois.php` / `register_roi.py` stamp each ROI with `frame_w`/`frame_h` (the size
    of the baseline image the editor drew on). Unstamped files are **legacy**: accepted only
    if baseline == live and every box fits, and logged as `roi_res=legacy`.
  - ROIs outside the frame are skipped individually (never judged on a truncated or
    wrapped crop); in a legacy file they invalidate the whole file.
  - `VideoStream.stream_name` records stream1/stream2; metrics moved to
    `photos/detection_metrics_v2.csv` with `frame_w,frame_h,stream,roi_res` columns. The old
    CSV is untouched as the Nov 2026 evidence.
  - `main_classical_only.py` was **not** changed (frozen A/B baseline) and still has the old
    stretch-on-mismatch behaviour — replay it only on clips that match its baseline.

- **2026-08-21 (Room enable/disable + one-camera-one-room; claims archived not deleted;
  escalation actually scheduled):** Four structural changes worth knowing before touching
  the affected code.

  **`rooms.is_enabled` is a NEW flag and is not `is_active`.** There is one physical Tapo
  and several candidate rooms, so staff need to move the camera between rooms during
  testing. `ms_camera_ip_conflict()` (`auth/service_bootstrap.php`) now refuses to save a
  `camera_ip` that an *enabled* room already holds, naming the conflicting room; disabling
  a room releases that claim while keeping its baseline, registered items and detection
  history. `is_active` was deliberately **not** reused: it is the soft-delete flag that
  every listing query filters on and that `add_room.php` treats as "a deleted room being
  re-created", so disabling through it would have hidden the room from the only page that
  can re-enable it. Rule of thumb: `is_active` = does the row exist; `is_enabled` = is the
  room in service. `room-setup.php` lists disabled rooms (it has the Enable button);
  every other room list filters them out. `get_room_camera.php` returns
  `configured:false` for a disabled room, which is what actually stops `main.py` — note
  that `get_detector_config.php` reads no database at all and gets its room from
  `detection_mode.json`, so the gate could not go there.

  **Claim rows are archived, not deleted, by the donation purge.** `process_donation.php`
  used to `DELETE FROM claims`, which destroyed the handoff record in order to delete the
  selfie attached to it. Those are different things with different retention needs, so it
  now sets `status='archived'`, `archived_at=NOW()`, `webcam_snapshot=NULL` and still
  unlinks the image file. `claims.status` gained `'archived'`
  (`migration_claims_archive.sql`) — any code matching on that enum needs to expect it.
  `auth/export_records.php` is the companion: admin-only CSV of confirmed claimants and
  unclaimed/donated items, optional `?year=`, **confirmed outcomes only** — raw
  `pending`/`potential` detections are excluded on purpose, because exporting the system's
  unverified guesses into a document the lab treats as a record would misrepresent what
  the system established. CSV rather than XLSX because `ZipArchive` is not enabled in this
  PHP build.

  **Auto-escalation now has a caller.** `auth/escalate_detections.php` was correct but
  nothing ran it on a timer, so the 30/60-minute stages existed only in the manuscript —
  masked by `ms_detection_stage()`, which *displays* the stage from elapsed time whether
  or not the DB status ever moved. Local: NSSM service via
  `deploy/install-escalation-service.ps1`. Hosted: control-panel cron, DEPLOYMENT_GUIDE.md
  §10a. **Exactly one, never both.** Its HTTP path also read `getenv('SPOTIT_CRON_KEY')`
  directly, bypassing `env.php`'s resolution chain and therefore ignoring the real key in
  `env.local.php`; it now uses the constant and returns 503 while the key is still the
  placeholder.

  **Schema drift is the recurring bug here, not any one column.** `rooms.camera_*` and
  `accuracy_trials` were both created by hand in phpMyAdmin and never written back, so
  they existed on the dev laptop and nowhere else; each would have fataled a fresh deploy
  with a different symptom. Both now have schema entries and migrations. A third
  (`claims.read_at`) is logged in BUGS.md §1 and left alone because nothing reads it.
  **If you add a column through phpMyAdmin, add it to the schema file in the same
  sitting.**

- **2026-08-16 (Sandbox camera address centralised):** The DESK camera moved
  `192.168.18.11 → .14` after a factory reset, and the address turned out to be pasted into
  **8 places** (3 in `main.py`, 1 in `main_classical_only.py`, `capture_frame.php`,
  `tapo_stream.php`, `save_rois.php`, `desk-sandbox.php`) — so one DHCP change broke the system
  in several places at once, each with a different symptom. Now defined once: `DESK_CAMERA_IP` /
  `_USER` / `_PASS` / `_RTSP` in `config/env.php` for PHP, and `SPOTIT_CAMERA_IP` / `_USER` /
  `_PASS` env vars (same defaults) in both Python scripts. Production rooms are unaffected —
  they still read `camera_ip` from `spotit_monitor_db.rooms`. **Note:** existing `rooms` rows
  keep whatever IP they were seeded with; update ROOM_1's `camera_ip` in the DB separately.

- **2026-08-16 (Live Pipeline Switch — A/B in the sandbox):** Added a `pipeline` field to
  `detection_mode.json` (`gatekeeper` | `classical`) and a segmented toggle on
  **`pages/desk-sandbox.php` only**, so the live feed can be flipped between the MobileNetV2 gatekeeper
  and the pre-ML classical baseline **without restarting anything** — it rides the existing
  mtime-poll path alongside `mode` / `tracking_mode` / `timer_mode`. Implemented as a branch
  *inside* `main.py` (`evaluate_roi_presence_classical()`, ported verbatim from
  `main_classical_only.py` and reusing the already-present but previously unused
  `find_item_template_match()`), **not** by running the second script alongside: the Tapo
  allows only a couple of concurrent RTSP clients, and when the second is refused `main.py`
  silently falls back to `/stream2` at 640×360 — a side-by-side demo would have compared
  pipelines at different resolutions without ever saying so. One process, one stream, one set
  of ROIs; switching resets the confirmation timers so a verdict from one pipeline can never
  confirm an event under the other. The active pipeline is burned into the video frame so
  screenshots are self-evidencing. `main_classical_only.py` remains the standalone archival
  baseline for offline clip scoring. Verified on a replayed clip: classical → `ABSENT` with 0
  forward passes, gatekeeper → 150 forward passes, same frames, same process.
  **Deliberately not exposed on `room-monitor.php`:** classical-only is a demonstration
  baseline, never a production option — production always runs the gatekeeper. Run the two
  arms **one at a time**, not concurrently (RTSP client limit, see above).
  **Fidelity of the in-process classical arm (verified, not asserted):** `check_roi()` and
  `find_item_template_match()` are byte-identical between `main.py` and
  `main_classical_only.py`; the decision rule, the 0.55 match threshold and the fixed-asset
  keyword shortcut match. One divergence was found and fixed — `is_scene_stable()` in
  `main.py` measures motion frame-to-frame, the old system measured it against the baseline
  photo, so classical mode now uses the vs-baseline gate. Proven by replaying one clip
  through both and diffing the event logs: **identical, event for event, to the 0.01 s**.
  The A/B event CSV's `arm` column now records the pipeline that actually produced the row.

- **2026-08-16 (Stuck-occlusion escape):** The dual-template test could only reach ABSENT when
  the inpainted "item gone" template won, and inpainting is unreliable for large items — over
  a big mask `cv2.inpaint` returns a diffused smear. Measured on the sandbox laptop,
  `sim_empty` read 0.39 with the item present and 0.41 with it removed (no information), so
  removals parked in OCCLUDED indefinitely while `sim_present` correctly collapsed 0.86 → 0.46.
  Added `OCCLUDED_MAX_SEC = 5.0` / `OCCLUDED_STILL_MOTION = 0.02`: an ROI that stays OCCLUDED
  **and motionless** for 5 s resolves to ABSENT. The motion condition is load-bearing — a plain
  timeout would eventually alarm on a motionless hand, the exact false positive
  BUGS.md §3.3 exists to prevent. No detection threshold was changed.

- **2026-08-16 (A/B Accuracy Harness — Chapter 4 evidence):** Made the MobileNetV2-vs-classical
  comparison actually runnable and fair. `SPOTIT_SOURCE=<clip.mp4>` now replays a recorded file
  through either script instead of the camera, so both arms score **byte-identical frames** —
  this also dodges the Tapo's concurrent-RTSP-client limit, which silently drops one arm to
  `/stream2` at 640×360 when both run live. Replay advances the wall-clock timers by the clip's
  frame interval, so `MISSING_CONFIRM_SEC` means the same thing in replay as live, and it
  auto-disables all API posting so a scoring run cannot pollute `detections`. Both scripts now
  print an **ML duty cycle** summary on exit (ROI-frames vs forward passes vs mean latency) —
  this is the number that answers "isn't this just an AI system?" with a measurement.
  `main_classical_only.py` was aligned to `main.py` on the four things that were confounding the
  comparison (room-scoped ROI/reference files, `SCENE_MOTION_LIMIT` 0.40→0.20, frame-count→
  wall-clock confirmation, hold-instead-of-reset on unstable frames) while its **presence logic
  — `find_item_template_match`, `MATCH_SCORE_THRESHOLD`, the fixed-asset shortcut — was left
  untouched**; §9's "deliberately unchanged" note means don't improve the baseline's detection,
  not don't align its inputs. Also fixed a `UnicodeEncodeError` that killed either script the
  first time it printed a `→` on a cp1252 Windows console. Protocol, scoring method, and the
  "why not YOLOv8" argument: [AB_ACCURACY_PROTOCOL.md](file:///c:/xampp/htdocs/spotit/docs/AB_ACCURACY_PROTOCOL.md).

- **2026-08-01 (Deployment Readiness — Two-Machine Architecture):** Made everything except
  detection deployable. Added an HTTP control plane (`auth/get_detector_config.php`,
  `ingest_live_frame.php`, `ingest_baseline.php`, `detector_heartbeat.php`,
  `detector_state.php`) so `main.py` can run on a lab mini-PC while the site is hosted —
  previously the two halves communicated through a shared filesystem, so on Hostinger the
  live feed and *every dashboard control* would have failed silently. `config/env.php` is
  now credential-free and tracked (it was gitignored, so a fresh deploy had no config at
  all); real values live in `config/env.local.php`. Security hardening verified by request:
  uploaded `.php` in `uploads/` → 403, `env.php`/`main.py`/`rois_*.json` → 403, HTTPS
  redirect enabled. Built the donation/retention page closing the §3c lifecycle. Added
  NSSM service scripts so nobody types `python main.py`. Fixed the Docker artifacts
  (Windows-absolute paths, missing `ROOM_ID`, baked-in stale baselines) and dropped
  `onnxruntime` — never imported, ~200 MB. See §1a and
  [DEPLOYMENT_GUIDE.md](file:///c:/xampp/htdocs/spotit/docs/DEPLOYMENT_GUIDE.md).

- **2026-07-30 (Detection Pipeline Rewrite — Dual-Template Presence):** Replaced the
  template-match + Canny-edge-ratio + colour-diff presence gate in `main.py` with a
  dual-template test: each ROI is calibrated with both an "item here" crop and an inpainted
  "item gone" reconstruction of the surface beneath it, compared via MobileNetV2 feature-space
  cosine (classical chroma-histogram fallback). Adds an `OCCLUDED` hold state so hand occlusion
  can no longer raise or clear alarms, moves confirmation to wall-clock
  (`MISSING_CONFIRM_SEC = 1.0`), and adds `photos/detection_metrics.csv` instrumentation for
  tuning and Chapter 4 metrics. Verified 27/27 on the real ROOM_1 reference frame across
  present/removed/nudged/±25%-lighting/occluded cases for all three items. Also fixed five
  live defects found while reading the code — including an uncaught `TypeError` that killed
  the process whenever a left item appeared, and a variable clobber that meant Snapshot B had
  never once fired for registered ROIs. Full detail in
  [BUGS.md](file:///c:/xampp/htdocs/spotit/docs/BUGS.md) and
  [BUGS.md §3](file:///c:/xampp/htdocs/spotit/docs/BUGS.md).
  `main_classical_only.py` deliberately left unchanged as the A/B baseline.

- **2026-07-26 (Dynamic Room & Camera DB Integration + Crash-Proof Threading):** Added DB-driven camera credentials (`camera_ip`, `camera_user`, `camera_pass`) in `spotit_monitor_db.rooms`, created [`auth/get_room_camera.php`](file:///c:/xampp/htdocs/spotit/auth/get_room_camera.php), dynamic auto-switching RTSP reader in `main.py` (zero terminal restarts), thread-safe `VideoStream` locking to prevent C++ FFmpeg crashes, auto-heal logic in `save_rois.php` for `DESK` system room (prevents FK 1452), auto-sync of `detection_mode.json` on room navigation, and Docker deployment artifacts (`Dockerfile`, `docker-compose.yml`, `requirements.txt`, `FUTURE_SCALING_GUIDE.md`).

The historical change log documenting past development sessions and pivots has been moved to the end of [updates.md](file:///c:/xampp/htdocs/spotit/docs/updates.md) to keep this rulebook focused. Refer to that file to trace past modifications.