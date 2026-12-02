import os
import time

# ── FFMPEG RTSP SOCKET TIMEOUT ──────────────────────────────────────────────
# Must be set before cv2 is imported so OpenCV's backend respects this variable!
os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = "rtsp_transport;tcp|stimeout;5000000"

import sys

# Windows consoles default to cp1252, which cannot encode the arrows and dashes
# used throughout the status prints — a UnicodeEncodeError there would kill the
# detector mid-session over a print statement. Must run before any output.
try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    sys.stderr.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

import atexit
import threading
import cv2
import json
import re
import numpy as np
import requests
from datetime import datetime

# ── PROJECT PATHS (2026-11-20 folder restructure) ────────────────────────────
# This script lives in detector/, but every data path below (data/, uploads/,
# runtime/) is written relative to the PROJECT ROOT — the folder the PHP side
# also writes into. Moving the working directory there once, at startup, makes
# the script behave the same however it is launched: `python detector/main.py`
# from the root, a double-clicked .bat, the NSSM service, or Docker.
DETECTOR_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(DETECTOR_DIR)
_LAUNCH_CWD = os.getcwd()
os.chdir(PROJECT_ROOT)


def _from_launch_dir(path):
    """A relative path the user typed (e.g. SPOTIT_SOURCE=clip.mp4) still means
    'relative to where I launched it', not relative to the project root."""
    if path and not os.path.isabs(path) and "://" not in path:
        candidate = os.path.join(_LAUNCH_CWD, path)
        if os.path.exists(candidate):
            return candidate
    return path


# ── ROOM / API CONFIG ───────────────────────────────────────────────────────
ROOM_ID = "DESK"  # default
CLI_ROOM_ID = None  # set if room was provided via command line
if len(sys.argv) > 1:
    ROOM_ID = sys.argv[1].upper()
    CLI_ROOM_ID = ROOM_ID  # lock — detection_mode.json polling won't override this

# ── SECOND CAMERA (2026-11-23) ───────────────────────────────────────────────
# A room may have two cameras: camera 1 = LEFT side, camera 2 = RIGHT side.
# Each camera runs its OWN copy of this script, e.g. for camera 2:
#     set SPOTIT_CAMERA=2
#     py -3 detector\main.py MLH305
# The detection method is identical for both — this block only decides which
# files, which camera account and which camera number this copy uses.
# Camera 1 (SPOTIT_CAMERA unset) keeps every original name: room_key() is the
# plain room id, so nothing about single-camera rooms changes. Camera 2 uses
# "<ROOM>_CAM02" for its per-camera files (ROI list, baseline, live frame,
# heartbeat, state) and tags its events with camera_no=2.
CAMERA_NO = (
    2
    if os.environ.get("SPOTIT_CAMERA", "1").strip().upper() in ("2", "CAM02", "R", "RIGHT")
    else 1
)


def room_key():
    """Per-camera file/API key. Camera 1 -> 'MLH305'; camera 2 -> 'MLH305_CAM02'."""
    return ROOM_ID if CAMERA_NO == 1 else f"{ROOM_ID}_CAM02"


def live_state_path():
    """Camera 1 keeps the original single live_roi_state.json."""
    return (
        "data/live_roi_state.json"
        if CAMERA_NO == 1
        else f"data/live_roi_state_{room_key()}.json"
    )


def camera_payload(payload):
    """Add camera_no to an event POST for camera 2 only, so camera 1's payloads
    stay exactly as they were (the server defaults a missing camera_no to 1)."""
    if CAMERA_NO != 1:
        payload["camera_no"] = CAMERA_NO
    return payload


if CAMERA_NO == 2 and CLI_ROOM_ID is None:
    # Camera 2 always belongs to one named room; it must not follow the
    # sandbox's room switcher in detection_mode.json.
    print("[SPOT-IT][ERROR] SPOTIT_CAMERA=2 needs the room on the command line, e.g. main.py MLH305")
    sys.exit(2)
if CAMERA_NO == 2:
    print(f"[SPOT-IT] Camera 2 (RIGHT side) of room {ROOM_ID} — files keyed '{ROOM_ID}_CAM02'")

API_URL = os.environ.get("API_URL", "http://localhost/spotit/auth/ingest_detection.php")
API_KEY = os.environ.get(
    "API_KEY", "CHANGE_ME_DETECTION_KEY"
)  # must match env.php / DETECTION_API_KEY

# ── DEPLOYMENT MODE ──────────────────────────────────────────────────────────
# "local"  — this script and the web app share a filesystem (XAMPP dev). Config
#            is read straight off disk, exactly as it always has been.
# "remote" — the web app is hosted and this script runs on a mini-PC in the lab.
#            There is no shared disk, so config arrives over HTTP instead.
#
# HOW REMOTE MODE WORKS, AND WHY IT IS SHAPED THIS WAY
# The lab sits behind NAT, so the server can never call in — every exchange has
# to start here. On each poll this script fetches the current config and then
# WRITES IT INTO THE SAME LOCAL FILES the local-mode path already reads
# (detection_mode.json, rois_{ROOM}.json, photos/ref_image_{ROOM}.jpg).
#
# That choice matters: the existing mtime-driven reload and recalibration logic
# is reused untouched rather than duplicated, so remote mode cannot drift away
# from local mode's behaviour. It also makes those files a genuine offline cache
# — if the network drops, detection keeps running on the last known good config.
DEPLOY_MODE = os.environ.get("SPOTIT_DEPLOY", "local").strip().lower()
IS_REMOTE = DEPLOY_MODE == "remote"

# Derived sibling endpoints. API_URL points at ingest_detection.php; everything
# else lives beside it, so one env var configures the whole contract.
_API_BASE = API_URL.rsplit("/", 1)[0] if "/" in API_URL else API_URL
CONFIG_URL = f"{_API_BASE}/get_detector_config.php"
LIVE_FRAME_URL = f"{_API_BASE}/ingest_live_frame.php"
BASELINE_URL = f"{_API_BASE}/ingest_baseline.php"
HEARTBEAT_URL = f"{_API_BASE}/detector_heartbeat.php"

CONFIG_POLL_SEC = 3.0  # how often to ask the server for config + commands
HEARTBEAT_SEC = 10.0  # how often to report "still alive" (offline after 30s)
# WEB-07: no NEW camera frame for this long = the camera is not live, whatever
# the image file on disk says (it is rewritten every loop with the cached frame).
CAMERA_STALE_SEC = 3.0
LIVE_FRAME_ACTIVE_SEC = 1.0  # frame push rate while somebody is watching
LIVE_FRAME_IDLE_SEC = 15.0  # ...and while nobody is. Continuous 1 fps would be
# roughly 5 GB per room per day, nearly all wasted.
LIVE_FRAME_MAX_WIDTH = 960  # downscale before upload; the dashboard shows it small
LIVE_FRAME_QUALITY = 70

# Headless by default (unchanged). A Windows service account has no desktop
# session, so cv2.imshow would throw there — SPOTIT_GUI=1 is opt-in for desk
# debugging only and must never be set in the service definition.
SHOW_GUI = os.environ.get("SPOTIT_GUI", "").strip().lower() in ("1", "true", "yes")
BASELINE_COUNT = None  # set below from number of ROIs

# ── CONFIG ───────────────────────────────────────────────────────────────
STREAM_SCALE = 0.50
ROI_FILE = f"data/rois/{room_key()}.json"
REF_IMAGE = (
    f"data/baselines/{room_key()}.jpg"
)

# Dynamic path resolution for snapshots directory
SNAPSHOT_DIR = os.environ.get(
    "SNAPSHOT_DIR", os.path.join(PROJECT_ROOT, "uploads", "snapshots")
)

THRESHOLD = 25  # delta needed to count as changed (was 10)
MIN_CHANGE_PERCENT = 0.08
SCENE_MOTION_LIMIT = (
    0.20  # % of frame-to-frame motion allowed before pausing monitoring
)
CONSISTENCY_FRAMES = 25  # 25 consecutive frames (~0.8s @ 30 FPS) for balanced stability


# ── DESK / SANDBOX CAMERA ────────────────────────────────────────────────
# Single source of truth for the sandbox camera. It used to be pasted into
# three places in this file plus four PHP files, so a DHCP lease change or a
# factory reset broke the system in several places at once, each failing with a
# different symptom. Reads the same DESK_CAMERA_* keys as config/env.php, from the
# same gitignored config/env.local.php, so the two sides cannot drift and no
# credential lives in this tracked file.
#
# Production rooms ignore this entirely: they read camera_ip/user/pass from
# spotit_monitor_db.rooms via auth/get_room_camera.php.
def _local_setting(key):
    """Read one 'KEY' => 'value' entry from config/env.local.php (gitignored).

    Lets the camera password live in the same private file the PHP side reads
    (config/env.php -> spotit_env) instead of as a default in this tracked
    script. Only plain single-quoted literals are understood, which is all that
    file contains.
    """
    path = os.path.join(
        PROJECT_ROOT, "config", "env.local.php"
    )
    try:
        with open(path, encoding="utf-8") as f:
            m = re.search(r"'%s'\s*=>\s*'((?:[^'\\]|\\.)*)'" % re.escape(key), f.read())
    except OSError:
        return None
    return re.sub(r"\\(.)", r"\1", m.group(1)) if m else None


def _camera_setting(local_key, env_key, default):
    # Same resolution order as config/env.php: env.local.php -> env var -> default.
    val = _local_setting(local_key)
    return val if val else (os.environ.get(env_key) or default)


CAMERA_IP = _camera_setting("DESK_CAMERA_IP", "SPOTIT_CAMERA_IP", "10.62.74.79")
CAMERA_USER = _camera_setting("DESK_CAMERA_USER", "SPOTIT_CAMERA_USER", "SpotItCamera")
CAMERA_PASS = _camera_setting("DESK_CAMERA_PASS", "SPOTIT_CAMERA_PASS", "")
RTSP_URL = f"rtsp://{CAMERA_USER}:{CAMERA_PASS}@{CAMERA_IP}:554/stream1"
ROTATE_CAMERA = False  # Set to True for portrait iPhone, False for Tapo CCTV

# ── A/B REPLAY MODE (Chapter 4 accuracy comparison) ──────────────────────
# SPOTIT_SOURCE=<path to .mp4> replays a recorded clip instead of the live
# camera, so this script and main_classical_only.py can be scored on
# byte-identical frames (docs/AB_ACCURACY_PROTOCOL.md). Replaying rather
# than running both arms live also dodges the Tapo's concurrent-RTSP-client
# limit, which would silently drop one arm to /stream2 at 640x360.
#
# Replay implies OFFLINE: no API posts, no heartbeats, no live-frame pushes.
# A scoring run must never write into the real detections table.
AB_SOURCE = _from_launch_dir(os.environ.get("SPOTIT_SOURCE", "").strip())
AB_REPLAY = bool(AB_SOURCE)
AB_CLIP = os.path.splitext(os.path.basename(AB_SOURCE))[0] if AB_REPLAY else ""
AB_EVENTS_CSV = "data/metrics/ab_events_gatekeeper.csv"

# ── ML DUTY-CYCLE INSTRUMENTATION ────────────────────────────────────────
# Answers the adviser's real question — "isn't this just an AI system?" — with
# a measurement instead of an argument. The classical absdiff stage runs on
# every ROI-frame; MobileNetV2 is consulted only on the ones it already
# flagged. dnn_calls / roi_frames IS the duty cycle of the ML stage, and it is
# the single most useful number in the A/B run. Always on: the cost is four
# integer increments per frame, and having it live means the figure quoted at
# the defense comes from a real session, not a replay.
AB_STATS = {
    "roi_frames": 0,  # ROI x frame evaluations handled by the classical stage
    "dnn_eligible": 0,  # ...of those, the ones the classical gate flagged
    "dnn_calls": 0,  # actual MobileNetV2 forward passes
    "dnn_seconds": 0.0,  # total wall time inside those forward passes
}
MATCH_SCORE_THRESHOLD = 0.48  # legacy template-match score — retained only by main_classical_only.py A/B baseline

# ── LIVE PIPELINE SWITCH (dashboard-controlled A/B demo) ─────────────────
# "gatekeeper" = dual-template presence test with the MobileNetV2 embedding.
# "classical"  = the pre-ML baseline: template match only, no network at all.
#
# Switched at runtime from the room monitor page via detection_mode.json, the
# same mtime-polled path that already carries mode / tracking_mode / timer_mode.
# Doing it inside ONE process rather than launching main_classical_only.py
# alongside is deliberate: the Tapo allows only a couple of concurrent RTSP
# clients, and when the second one is refused main.py silently falls back to
# /stream2 at 640x360 — so a side-by-side demo would compare pipelines running
# at different resolutions without ever saying so. One process, one stream, one
# feed, one set of ROIs; the ONLY thing the switch changes is the presence test.
PIPELINE_MODE = os.environ.get("SPOTIT_PIPELINE", "gatekeeper").strip().lower()
if PIPELINE_MODE not in ("gatekeeper", "classical", "yolo"):
    PIPELINE_MODE = "gatekeeper"

# The A/B baseline's own value (main_classical_only.py), not main.py's 0.48, so
# the live demo behaves exactly like the arm scored in AB_ACCURACY_PROTOCOL.md.
CLASSICAL_MATCH_THRESHOLD = 0.55

# ── DUAL-TEMPLATE PRESENCE TUNING (registered ROIs) ──────────────────────
# Measured on the real ROOM_1 reference frame across present / removed /
# occluded / +-25% lighting scenarios for all three registered items:
#   sim_present : item there 0.985-1.000 | removed 0.473-0.743 | occluded 0.302-0.509
#   sim_empty   : removed    0.765-0.819 | occluded  0.362-0.522
# Both thresholds sit in the middle of a wide empirical gap, not on an edge.
SIM_PRESENT = 0.80  # >= this vs the "item here" template  -> item is still there (lowered for position tolerance)
SIM_EMPTY = 0.55  # >= this vs the "item gone"  template  -> bare surface revealed (lowered for weak inpaints)
FOOTPRINT_MIN_FRAC = 0.03  # item smaller than 3% of its box -> ROI drawn far too loose

# ── LEFT-ITEM (unregistered) DETECTION GATES ────────────────────────────────
# Wholly separate from the registered-ROI path above: background differencing
# against the baseline, then an objectness gate to reject shadows. A genuinely
# left object must clear all four of these, in order. They were previously
# magic numbers buried in the contour loop.
#
# Loosened 2026-08-01. The originals (35 / 4500 / 85.0 / 0.03) were tuned on
# bright, high-texture test objects and rejected flatter, more distant ones —
# a closed book on a chair seat sat right on the edge of every one of them.
# LEFT_MIN_LAPLACIAN is the gate that most often blocks such items: a matte
# cover viewed at CCTV distance simply has little texture variance.
LEFT_DIFF_THRESHOLD = 30  # was 35   — per-pixel delta vs baseline
LEFT_MIN_AREA = 2500  # was 4500 — blob area in px (~50x50)
LEFT_MIN_LAPLACIAN = 40.0  # was 85.0 — texture variance (object vs flat shadow)
LEFT_MIN_EDGE_DENSITY = 0.02  # was 0.03 — crisp-outline requirement
# Print why near-miss blobs were rejected, so these can be tuned from measured
# numbers rather than by trial and error. Throttled to one report per second.
LEFT_DEBUG_REJECTS = True
_left_reject_log_t = 0.0
# Unregistered-item tracking (2026-11-11). See the left-item block in the loop.
LEFT_ROI_MARGIN = 8  # px around registered ROIs excluded from left-item search
LEFT_TRACK_IOU = 0.30  # overlap needed to treat a blob as the same object as before
LEFT_TAKEN_CONFIRM_SEC = (
    1.5  # object must be gone this long before Snapshot B ("taken")
)
LEFT_FORGET_SEC = 4.0  # gone this long -> track forgotten (returns as a new object)
LEFT_PERSON_FILTER = os.environ.get(
    "SPOTIT_LEFT_PERSON_FILTER", "1"
).strip().lower() not in ("0", "false", "no", "off")
LEFT_PERSON_OVERLAP = (
    0.50  # blob this much covered by a YOLO "person" box -> a person, not a belonging
)
_left_tracks = {}  # track id -> {"box": (x, y, w, h), "last_seen": t}
_left_next_id = [1]


def _box_iou(a, b):
    ax, ay, aw, ah = a
    bx, by, bw, bh = b
    ix = max(0, min(ax + aw, bx + bw) - max(ax, bx))
    iy = max(0, min(ay + ah, by + bh) - max(ay, by))
    inter = ix * iy
    union = aw * ah + bw * bh - inter
    return inter / union if union > 0 else 0.0


def _left_clock():
    """Clock for the left-item timers. In replay it follows the clip (like the
    registered branch), so a replayed test means the same seconds as live —
    it used wall-clock before, which made replays of this branch meaningless."""
    return cap.seq * cap.frame_dt if AB_REPLAY else time.time()


# ── YOLO (experimental, 2026-11-11) ───────────────────────────────────────
# YOLOX-S (COCO-80) via OpenCV DNN — see yolo_detector.py. Used by the YOLO
# monitoring mode, the left-item person filter and ROI suggestions. Loaded on
# first use; if the model or module is missing every caller falls back and
# says so once. It NAMES object classes, which goes beyond the MobileNetV2
# presence-only gate (CLAUDE.md §8): experimental pending adviser approval.
try:
    # Import from main.py's own folder explicitly. Under `python -I` (isolated
    # mode) or some service launchers the script folder is NOT on sys.path, and
    # the import silently failed — every YOLO feature quietly switched off.
    _here = os.path.dirname(os.path.abspath(__file__))
    if _here not in sys.path:
        sys.path.insert(0, _here)
    from yolo_detector import (
        YoloDetector,
        overlap_frac,
        iou as _yolo_iou,
        classes_for_label,
        suggest_rois,
    )

    _YOLO_IMPORT_ERROR = None
except Exception as _e:  # keep detection running without it
    YoloDetector = None
    _YOLO_IMPORT_ERROR = _e

    def overlap_frac(box, roi):
        return 0.0


YOLO_MODEL_PATH = os.path.join(DETECTOR_DIR, "models", "yolox_s.onnx")
YOLO_MIN_INTERVAL = 0.5  # seconds between YOLO passes (results cached in between)
YOLO_PRESENT_IOU = 0.20  # expected-class box this aligned with the ROI -> PRESENT
YOLO_CENTER_COVER = 0.50  # ...or centred in the ROI and covering this much of it
YOLO_PERSON_COVER = 0.15  # a person covering this much of the ROI -> OCCLUDED
_yolo = None
_yolo_warned = False
_yolo_cache = {"t": -1e9, "dets": []}
_yolo_roi_ok = (
    {}
)  # label -> True (YOLO sees it) / False (cannot) / None (no COCO class)
_yolo_calib_key = None
_yolo_person_over = {}  # label -> a person covers this ROI right now (YOLO mode)

# ── PERSON GUARD (RD-03, 2026-11-11) ───────────────────────────────────────
# Evidence (Nov 3 recordings, YOLO person boxes over each ROI): during the
# keyboard1/keyboard2 human-obstruction trials a person covered the ROI 0.6-1.0
# of its area throughout; during genuine removals a person covered it only in
# brief bursts while reaching in, then ~0 while the item stayed gone. So:
# an ABSENT verdict while a person covers >= PERSON_GUARD_COVER of the ROI is
# held as OCCLUDED, and the stuck-occlusion escape cannot fire for it. Applies
# to the MobileNetV2 and YOLO modes; the classical mode stays the untouched A/B
# baseline. SPOTIT_PERSON_GUARD=0 disables it. Uses YOLO person detection.
PERSON_GUARD_ENABLED = os.environ.get(
    "SPOTIT_PERSON_GUARD", "1"
).strip().lower() not in ("0", "false", "no", "off")
PERSON_GUARD_COVER = 0.20
_person_over = {}  # label -> a detected person covers this ROI right now

# ── ROOM MONITOR CATEGORY FILTER (display only, 2026-11-11) ─────────────────
# Room Monitor can show only one equipment category (e.g. Keyboard). This hides
# the OTHER ROIs' boxes on the video — it never stops their monitoring, timers
# or alerts. Set via detection_mode.json "display_filter" for the current room.
_display_filter = {"room": "", "name": "All", "keywords": [], "labels": None}


def roi_display_ok(label):
    if _display_filter["room"] not in ("", ROOM_ID):
        return True
    # Exact label list (the editor's per-ROI assignments) wins; keywords are the
    # fallback for a dashboard that only sent keywords.
    if _display_filter["labels"] is not None:
        return label.lower() in _display_filter["labels"]
    if not _display_filter["keywords"]:
        return True
    low = label.lower()
    return any(k in low for k in _display_filter["keywords"])


def get_yolo():
    global _yolo, _yolo_warned
    if _yolo is None and not _yolo_warned:
        if YoloDetector is None:
            print(
                f"[SPOT-IT][YOLO][WARN] yolo_detector unavailable ({_YOLO_IMPORT_ERROR}) — YOLO features off."
            )
            _yolo_warned = True
        else:
            det = YoloDetector(YOLO_MODEL_PATH, conf=0.30)
            if det.ok:
                _yolo = det
                print(f"[SPOT-IT][YOLO] YOLOX-S loaded from {YOLO_MODEL_PATH}.")
            else:
                print(
                    f"[SPOT-IT][YOLO][WARN] {YOLO_MODEL_PATH} not found — YOLO features off."
                )
                _yolo_warned = True
    return _yolo


# ── PERSON CHECK IN THE BACKGROUND (2026-12-02, MLH304 field test) ────────
# Measured on the test laptop: one YOLOX-S pass takes ~0.83 s alone and ~1.8 s with
# both cameras' detectors running, against ~2 ms (resize) + ~5 ms (OpenCV change
# check) + ~40-60 ms per changed zone (MobileNetV2) for everything else. The person
# guard asked for it every 0.5 s whenever a zone looked empty or covered, i.e. all
# the time while people were in the room, so each loop waited for it: the 0.4 fps
# seen in the field test. Live, it now runs in its own thread on the newest frame
# and the loop uses the latest result. Safety: a zone may only become MISSING once
# a person check taken AFTER it started looking empty has come back
# (see _absent_onset), so a person over a zone still never raises an alert; an
# alert can only come a little later. Replays stay synchronous, so results stay
# exactly repeatable. SPOTIT_YOLO_ASYNC=0 restores the old synchronous behaviour.
_YOLO_ASYNC_ENV = os.environ.get("SPOTIT_YOLO_ASYNC", "1").strip().lower()
# "force" = also in replay (speed measurements only; results are then not repeatable).
YOLO_ASYNC = _YOLO_ASYNC_ENV == "force" or (
    not AB_REPLAY and _YOLO_ASYNC_ENV not in ("0", "false", "no", "off")
)
_yolo_req = {"frame": None, "t": 0.0, "asked": 0.0}
_yolo_lock = threading.Lock()
_yolo_thread = None


def _yolo_worker():
    """Runs person checks on the newest requested frame while the loop keeps going."""
    while True:
        with _yolo_lock:
            fr, ft, asked = _yolo_req["frame"], _yolo_req["t"], _yolo_req["asked"]
            _yolo_req["frame"] = None
        if fr is None or time.time() - asked > 3.0:
            time.sleep(0.05)
            continue
        y = get_yolo()
        if y is None:
            time.sleep(0.5)
            continue
        try:
            dets = y.detect(fr)
        except Exception as e:  # never let a person check stop detection
            print(f"[SPOT-IT][YOLO][WARN] person check failed: {e}")
            time.sleep(0.5)
            continue
        with _yolo_lock:
            _yolo_cache["dets"] = dets
            _yolo_cache["t"] = ft  # the time of the frame it looked at
        time.sleep(YOLO_MIN_INTERVAL)


def yolo_detections(frame, now):
    """Cached YOLO detections, re-run at most every YOLO_MIN_INTERVAL s. None when
    YOLO is unavailable. Live (YOLO_ASYNC, not the YOLO pipeline): returns the latest
    background result at once and asks for a check of this frame."""
    global _yolo_thread
    y = get_yolo()
    if y is None:
        return None
    if YOLO_ASYNC and PIPELINE_MODE != "yolo":
        with _yolo_lock:
            _yolo_req["frame"] = frame.copy()
            _yolo_req["t"] = now
            _yolo_req["asked"] = time.time()
            dets = list(_yolo_cache["dets"])
        if _yolo_thread is None:
            _yolo_thread = threading.Thread(target=_yolo_worker, daemon=True)
            _yolo_thread.start()
        return dets
    if now - _yolo_cache["t"] >= YOLO_MIN_INTERVAL or now < _yolo_cache["t"]:
        _yolo_cache["dets"] = y.detect(frame)
        _yolo_cache["t"] = now
    return _yolo_cache["dets"]


def _people_boxes(frame, now):
    dets = yolo_detections(frame, now)
    if dets is None:
        return None
    return [d["box"] for d in dets if d["cls"] == "person"]


def _yolo_matches(det_box, roi_xywh):
    x, y, w, h = roi_xywh
    cx, cy = (det_box[0] + det_box[2]) / 2, (det_box[1] + det_box[3]) / 2
    centred = x <= cx <= x + w and y <= cy <= y + h
    return _yolo_iou(det_box, roi_xywh) >= YOLO_PRESENT_IOU or (
        centred and overlap_frac(det_box, roi_xywh) >= YOLO_CENTER_COVER
    )


def yolo_calibrate(rois):
    """Which ROIs can YOLO actually see on the baseline? An ROI whose expected
    class is not detected on its own baseline would read ABSENT forever, so it
    falls back to the MobileNetV2 gatekeeper instead — and the console says so,
    so the lost YOLO coverage is never hidden."""
    global _yolo_calib_key
    _yolo_calib_key = (id(ref_bgr), tuple(r["label"] for r in rois))
    _yolo_roi_ok.clear()
    y = get_yolo()
    if y is None or ref_bgr is None:
        return
    dets = y.detect_tiled(ref_bgr)
    for r in rois:
        label = r["label"]
        want = classes_for_label(label)
        box = (r["x"], r["y"], r["w"], r["h"])
        if not want:
            _yolo_roi_ok[label] = None
            print(
                f"[SPOT-IT][YOLO][CALIB] '{label}': no COCO class for this equipment — uses the MobileNetV2 gatekeeper."
            )
            continue
        seen = any(d["cls"] in want and _yolo_matches(d["box"], box) for d in dets)
        _yolo_roi_ok[label] = seen
        print(
            f"[SPOT-IT][YOLO][CALIB] '{label}': "
            + (
                f"YOLO sees {sorted(want)} on the baseline — YOLO decides."
                if seen
                else f"YOLO does NOT see {sorted(want)} on the baseline (too small/unclear) — uses the MobileNetV2 gatekeeper."
            )
        )


# ── Automatic ROI suggestions (independent of the monitoring mode) ──────────
# auth/suggest_rois.php writes runtime/suggest_{ROOM}.request.json; this picks it
# up, runs tiled YOLO on the FULL-resolution frame, converts the boxes into the
# detection frame's coordinates (the size the baseline and ROI editor use) and
# writes runtime/suggest_{ROOM}.result.json, which the editor loads for review.
# File-based, so it needs the shared disk of local mode (remote: not yet).
SUGGEST_DIR = os.environ.get("SPOTIT_RUNTIME_DIR", "runtime")
SUGGEST_DEFAULT_CLASSES = ("keyboard", "mouse", "tv", "laptop")
_suggest_handled = {}
_suggest_check_t = [0.0]


def handle_roi_suggestion_request(raw_frame, frame):
    now = time.time()
    if now - _suggest_check_t[0] < 1.0:
        return
    _suggest_check_t[0] = now
    req = os.path.join(SUGGEST_DIR, f"suggest_{room_key()}.request.json")
    if not os.path.exists(req):
        return
    mtime = os.path.getmtime(req)
    if _suggest_handled.get(ROOM_ID) == mtime:
        return
    _suggest_handled[ROOM_ID] = mtime
    try:
        with open(req, encoding="utf-8") as f:
            request = json.load(f) or {}
    except Exception:
        request = {}
    classes = set(request.get("classes") or SUGGEST_DEFAULT_CLASSES)
    fh, fw = frame.shape[:2]
    rh, rw = raw_frame.shape[:2]
    # Which RTSP profile actually supplied raw_frame. The stream1->stream2 fallback
    # (VideoStream.update(), ~line 1042) is silent on purpose for live monitoring —
    # detection still works at 640x360 — but a suggestion run on the sub-stream can
    # miss small items like mice that native resolution would catch, with nothing
    # in the UI to say why. source_w/source_h alone (640x360) hints at this but
    # doesn't name the cause; stream_name does.
    stream = getattr(cap, "stream_name", None) or "unknown"
    result = {
        "room_id": ROOM_ID,
        "request_mtime": mtime,
        "created_at": datetime.now().isoformat(timespec="seconds"),
        "frame_w": fw,
        "frame_h": fh,
        "source_w": rw,
        "source_h": rh,
        "stream": stream,
        "classes": sorted(classes),
        "suggestions": [],
        "error": None,
        "warning": None,
    }
    if stream == "stream2":
        result["warning"] = (
            f"Generated from the low-resolution sub-stream (stream2, {rw}x{rh}) because the camera's "
            "main stream (stream1) was unavailable — likely another RTSP viewer already connected. "
            "Small items (mice, distant keyboards) may be missed. Close other live viewers for this "
            "room and click Suggest again for a full-resolution pass."
        )
    y = get_yolo()
    if y is None:
        result["error"] = (
            "YOLO model unavailable on the detector PC (models/yolox_s.onnx)."
        )
    else:
        t0 = time.time()
        # Same function the standalone image tool uses (yolo_detector.suggest_rois).
        result["suggestions"], _ = suggest_rois(
            y,
            raw_frame,
            classes=classes,
            out_size=(fw, fh),
            min_score=float(request.get("min_score", 0.30)),
        )
        result["elapsed_ms"] = int((time.time() - t0) * 1000)
    os.makedirs(SUGGEST_DIR, exist_ok=True)
    out = os.path.join(SUGGEST_DIR, f"suggest_{room_key()}.result.json")
    with open(out + ".tmp", "w", encoding="utf-8") as f:
        json.dump(result, f)
    os.replace(out + ".tmp", out)
    print(
        f"[SPOT-IT][SUGGEST] {len(result['suggestions'])} ROI suggestion(s) for {ROOM_ID} "
        f"from a {rw}x{rh} frame ({stream}) -> {fw}x{fh} coordinates"
        + (f" — {result['error']}" if result["error"] else "")
        + (f" — WARNING: {result['warning']}" if result["warning"] else "")
    )


def evaluate_roi_presence_yolo(frame_bgr, roi, now, prev_state=None):
    """YOLO mode: PRESENT if the expected class is detected on the ROI, OCCLUDED
    if a person covers it, else ABSENT. ROIs YOLO cannot see fall back to the
    gatekeeper (see yolo_calibrate). Returns the usual 4-tuple: sim_present =
    best expected-class confidence, sim_empty = person coverage."""
    label = roi["label"]
    _yolo_person_over[label] = False
    dets = yolo_detections(frame_bgr, now) if _yolo_roi_ok.get(label) else None
    if dets is None:
        return evaluate_roi_presence(frame_bgr, roi, prev_state=prev_state)
    box = (roi["x"], roi["y"], roi["w"], roi["h"])
    want = classes_for_label(label)
    best = max(
        (d["score"] for d in dets if d["cls"] in want and _yolo_matches(d["box"], box)),
        default=0.0,
    )
    person = max(
        (overlap_frac(d["box"], box) for d in dets if d["cls"] == "person"), default=0.0
    )
    if best > 0:
        return "PRESENT", best, person, True
    if person >= YOLO_PERSON_COVER:
        _yolo_person_over[label] = True
        return "OCCLUDED", best, person, True
    return "ABSENT", best, person, True


# Confirmation is wall-clock, not frame counts: the loop outruns the RTSP frame
# rate, so counting iterations does not measure elapsed time (see BUGS.md,
# "Instant Stage Escalation in Loop" — same fix already applied to left items).
MISSING_CONFIRM_SEC = 1.0  # continuous ABSENT time before an item is flagged RED
RECOVER_CONFIRM_SEC = 0.5  # continuous PRESENT time before a RED alert auto-resolves

# ── STUCK-OCCLUSION ESCAPE ───────────────────────────────────────────────
# The dual-template test can only declare ABSENT when the "item gone" template
# wins. That template is an inpainted reconstruction, and inpainting is
# unreliable for large items: over a big mask cv2.inpaint returns a diffused
# smear that resembles neither the item nor the real bare surface. Measured on
# the sandbox laptop, sim_empty read 0.39 with the item present and 0.41 with it
# removed — no information at all — so removal parked in OCCLUDED forever while
# sim_present correctly collapsed 0.86 -> 0.46. The item could be carried out of
# the room and the box would stay blue.
#
# Escape: occlusion is by nature TEMPORARY — something is in the way, and things
# that get in the way move. An empty surface does not. So when an ROI has been
# continuously OCCLUDED for OCCLUDED_MAX_SEC *and* has shown no pixel motion of
# its own for that whole window, the ambiguity is resolved as absence.
#
# The motion requirement is what keeps a hand resting on an item safe: skin at
# this resolution is never perfectly still, and any flicker above
# OCCLUDED_STILL_MOTION resets the accumulator. This is why the escape is not a
# plain timeout — a plain timeout would eventually alarm on a motionless hand,
# which is the exact false positive BUGS.md §3.3 exists to avoid.
OCCLUDED_MAX_SEC = 5.0  # continuous still-occlusion before it counts as absence
# Auto-flood gate: never call it a mass deviation (pause + recalibrate) unless at
# least this many items went missing within 60 s, whatever share of the zones
# that is. 1-2 missing items are always reported as normal MISSING events.
MASS_DEVIATION_MIN_ITEMS = 3
OCCLUDED_STILL_MOTION = 0.02  # ROI frame-to-frame motion below which it is "not moving"

# ── SURROUNDING-AREA (RING) OBSTRUCTION GUARD — Fix 2, controlled experiment ──
# Lab evidence (MLH305 Test 5, 2026-11-03 14:06:29): a person standing over
# keyboard1 produced 7 s of CONTINUOUS ABSENT (gone 0.73 > here 0.59) — the body
# matched the "item gone" template. No timer setting separates that from a real
# removal; what does is WHERE the scene changed. A person reaching in or standing
# there changes the area AROUND the box. A removed item changes only what is
# inside it. So an ABSENT verdict is only accepted while a ring around the ROI is
# clear of foreground; otherwise it is held as OCCLUDED ("view not clear").
#
# Foreground is measured against a slowly adapting background (running average,
# ~RING_BG_SEC memory) rather than the fixed baseline, so a chair moved for good
# stops counting as an obstruction after about that long. Classical background
# subtraction only — no extra ML.
#
# Known trade-offs: a removal is confirmed only once the person has stepped
# clear; and someone standing perfectly still for longer than RING_BG_SEC is
# absorbed into the background, after which the guard no longer sees them.
#
# OFF BY DEFAULT (2026-11-11). Offline evaluation on the Nov 3 lab recordings
# (8 labelled removals, 2 obstructions): with the guard at 0.10 only 3/8 genuine
# removals were still flagged, vs 7/8 with the unbroken-streak rule alone. In the
# lab protocol the tester stays at the desk, so the ring stays busy for the whole
# removal; leftover ring changes (cables, mousepad) also hold it for 10-30 s.
# ring_fg is still computed and logged so live lab data can settle the tuning.
# SPOTIT_RING_GUARD=1 enables it for experiments.
RING_GUARD_ENABLED = os.environ.get("SPOTIT_RING_GUARD", "0").strip().lower() in (
    "1",
    "true",
    "yes",
    "on",
)
RING_BG_SEC = 30.0  # background memory: how long until a static change is absorbed
RING_MARGIN_FRAC = 0.5  # ring width as a fraction of the ROI's shorter side...
RING_MIN_PX = 12  # ...but never thinner than this (small mouse ROIs)
RING_BUSY_FRAC = 0.10  # ring foreground fraction above which the view is "not clear"

# ── TEXTURE CHECK — Fix 3A, experimental (SPOTIT_TEXTURE_GATE=0 disables) ──────
# Lab evidence (Nov 3 recordings, box interiors): MobileNetV2 scored BARE DESK at
# 0.79-0.88 against keyboard2's "item here" template — on the SIM_PRESENT line —
# so a removed keyboard kept flickering back to PRESENT and the ROI never resolved
# (RD-01). Texture separates the cases the embedding cannot: a keyboard has keys,
# bare desk and clothing do not. Edge density inside the box, relative to the
# baseline:  present 0.96-1.05 | removed 0.26-0.44 | person covering 0.39-0.68.
#   * PRESENT now also needs edge ratio >= TEXTURE_PRESENT_MIN.
#   * The stuck-occlusion escape (OCCLUDED -> ABSENT) also needs the texture to be
#     mostly gone (< TEXTURE_GONE_MAX). Without this, every PRESENT verdict the
#     texture check removes would become extra exposure to that escape — a hand
#     resting on a keyboard could time out into a false MISSING.
# Classical (Canny) only; MobileNetV2 stays a secondary signal. Applied only to
# ROIs whose baseline has some texture at all.
TEXTURE_GATE_ENABLED = os.environ.get(
    "SPOTIT_TEXTURE_GATE", "1"
).strip().lower() not in ("0", "false", "no", "off")
TEXTURE_MIN_EDGE = 0.08  # baseline edge density below which the check is skipped
# Only equipment whose identity IS its texture. Keyboards (keys) and instrument
# front panels lose most of their edges when removed (measured 0.26-0.44 of
# baseline). A mouse does not: lifting it off its mousepad leaves the pad's edges
# in the box, so the ratio stays high, the escape safeguard below never releases,
# and the removal can never resolve — the mouse2 regression measured on the
# Nov 3 recordings (caught before Fix 3, missed after). Mice therefore keep the
# pre-Fix-3 behaviour. Override with SPOTIT_TEXTURE_KEYWORDS (comma-separated).
TEXTURE_GATE_KEYWORDS = tuple(
    k.strip().lower()
    for k in os.environ.get(
        "SPOTIT_TEXTURE_KEYWORDS", "keyboard,oscilloscope,powersupply,power_supply,psu"
    ).split(",")
    if k.strip()
)


# ── BRIGHTNESS CHECK — experimental (SPOTIT_CONTRAST_GATE=0 disables), 2026-11-30 ──
# The equipment in the CEAT labs is black (monitors, PC units, power supplies) on
# light desks. A black monitor panel is flat, and so is bare desk: MobileNetV2 sees
# "flat, featureless" in both and scored a removed monitor as still PRESENT (replay
# of the MLH301 frames, 2026-11-30). What does change is how dark the item is
# compared with the desk right around it. At calibration we record
#     contrast = mean brightness of the item / median brightness of a ring around its box
# (a black monitor on a white desk ~0.15). PRESENT now also needs that darkness to be
# mostly kept: |log(live/ref)| <= CONTRAST_KEEP * |log(ref)|. Because it is a ratio
# against the item's own surroundings, a room getting dimmer or brighter changes both
# sides and leaves it unchanged. A hand also breaks it, so the check never decides
# ABSENT on its own: like the texture check, it only withholds PRESENT, and the
# existing rules (OCCLUDED while moving, ABSENT after OCCLUDED_MAX_SEC of stillness)
# take over. Classical (pixel brightness) only; MobileNetV2 stays secondary.
# Applied only when the item clearly differs from its surroundings at calibration.
CONTRAST_GATE_ENABLED = os.environ.get(
    "SPOTIT_CONTRAST_GATE", "1"
).strip().lower() not in ("0", "false", "no", "off")
CONTRAST_MIN_DIFF = 0.35  # |log(ref)| below this (item within ~1.4x of its surroundings) -> check skipped
CONTRAST_KEEP = 0.5  # share of the calibrated darkness (in log terms) that must remain
CONTRAST_RING = 8  # px around the box used as "the surroundings"


def _ring_brightness(gray, x, y, w, h, r=CONTRAST_RING):
    """Median brightness of a ring around the box (the item's surroundings)."""
    H, W = gray.shape[:2]
    x0, y0, x1, y1 = max(0, x - r), max(0, y - r), min(W, x + w + r), min(H, y + h + r)
    patch = gray[y0:y1, x0:x1]
    mask = np.ones(patch.shape, bool)
    mask[y - y0 : y - y0 + h, x - x0 : x - x0 + w] = False
    vals = patch[mask]
    return float(np.median(vals)) if vals.size else None


# ── LIGHTING HOLD (2026-12-02, MLH304 field test) ─────────────────────────
# Switching some room lights off changed every keyboard zone 100% against the
# baseline; the dark keyboards blended into the dark desk ("item here" 0.65-0.73,
# "item gone" 0.68-0.78, texture 14-24% of normal) and two zones timed out into
# MISSING with the keyboards untouched (#19, #20). What separates a lighting change
# from a removal is the desk AROUND the box: taking an item away leaves it as it was,
# a lighting change does not. Measured on the field-test frames, |log(live/ref)| of
# the median brightness of a band 5-13 px around each box: lights off 0.56-0.95 on
# the three affected zones; 22 real removals median 0.02, max 0.22. So while that
# shift is >= LIGHT_SHIFT_MAX, a zone that looks absent is held as OCCLUDED and the
# stuck-occlusion escape cannot fire (like the person guard). It clears by itself
# when the light is back. Trade-off: an item removed while the lights are off is
# reported once the light returns (or after a new baseline for the darker room).
# Not applied in the classical arm (the frozen A/B baseline). SPOTIT_LIGHT_HOLD=0 disables.
LIGHT_HOLD_ENABLED = os.environ.get("SPOTIT_LIGHT_HOLD", "1").strip().lower() not in (
    "0",
    "false",
    "no",
    "off",
)
LIGHT_SHIFT_MAX = 0.30  # |log| brightness change of the surroundings; ~35% brighter / ~26% darker
LIGHT_BAND = (5, 13)  # px outside the box: skips the box edge, stays on the desk around it
_light_hold = {}  # label -> the surroundings' lighting changed (held this frame)

# Camera-wide "lights off" (Sab's idea, 2026-12-02). The per-zone hold above keeps
# each zone quiet, but nobody could see WHY nothing was detected. Here the whole
# camera decides: the median, over all its zones, of the brightness shift of the desk
# around each zone. Measured on the MLH304 field-test frames: left camera with the
# lights off 0.30-0.44 for the whole dark period; with the lights on (people moving)
# never above 0.03; the window-side right camera stayed 0.06-0.14 during lights-off
# and kept detecting, which is what we want. While it is >= LIGHTS_OFF_ENTER every
# zone of this camera is held at once; the "lights off" state (video banner,
# heartbeat -> dashboard banner, System Logs line) starts after LIGHTS_STATE_SEC and
# ends once the shift is < LIGHTS_OFF_EXIT for LIGHTS_STATE_SEC (no flicker at the edge).
LIGHTS_OFF_ENTER = 0.25  # lights off measured 0.30-0.44; daylight drift on the window side up to 0.14
LIGHTS_OFF_EXIT = 0.12
LIGHTS_STATE_SEC = 2.0
LIGHTS_OFF = False  # this camera's lights-off state (published)
_lights_cam_shift = 0.0  # latest camera-wide shift (metrics / messages)
_lights_since = None  # when the shift first crossed the current threshold
_lights_hold_now = False  # hold every zone this frame


def camera_light_shift(gray):
    """Median over this camera's zones of |log(band now / band at calibration)|."""
    vals = []
    for r in roi_list:
        ref = (roi_templates.get(r["label"]) or {}).get("band_ref")
        if not ref or ref < 8:
            continue
        live = _band_brightness(gray, r["x"], r["y"], r["w"], r["h"])
        if live:
            vals.append(abs(float(np.log(max(live, 1.0) / ref))))
    return float(np.median(vals)) if vals else 0.0


def update_lights_state(gray, now):
    """Hold every zone while the room looks dark; publish/log the state after it settles."""
    global LIGHTS_OFF, _lights_cam_shift, _lights_since, _lights_hold_now
    _lights_cam_shift = camera_light_shift(gray)
    dark = _lights_cam_shift >= LIGHTS_OFF_ENTER
    clear = _lights_cam_shift < LIGHTS_OFF_EXIT
    _lights_hold_now = dark or (LIGHTS_OFF and not clear)
    crossing = (dark and not LIGHTS_OFF) or (clear and LIGHTS_OFF)
    if not crossing:
        _lights_since = None
        return
    if _lights_since is None:
        _lights_since = now
    if now - _lights_since < LIGHTS_STATE_SEC:
        return
    _lights_since = None
    LIGHTS_OFF = not LIGHTS_OFF
    _lights_hold_now = LIGHTS_OFF
    if LIGHTS_OFF:
        print(
            f"[SPOT-IT][LIGHT] Lights off / lighting changed on this camera (shift "
            f"{_lights_cam_shift:.2f} >= {LIGHTS_OFF_ENTER}) - detection on hold until the light is back."
        )
    else:
        print(f"[SPOT-IT][LIGHT] Lighting back to normal (shift {_lights_cam_shift:.2f}) - detection resumed.")
    post_lighting_event(LIGHTS_OFF, _lights_cam_shift)
    send_heartbeat(
        fps=globals().get("_fps_value"),
        camera_state=_camera_state_now[0],
        frame_age=_camera_state_now[1],
        force=True,
    )


def _band_brightness(gray, x, y, w, h, a=LIGHT_BAND[0], b=LIGHT_BAND[1]):
    """Median brightness of the band a..b px outside the box."""
    H, W = gray.shape[:2]
    x0, y0, x1, y1 = max(0, x - b), max(0, y - b), min(W, x + w + b), min(H, y + h + b)
    patch = gray[y0:y1, x0:x1]
    if patch.size == 0:
        return None
    mask = np.ones(patch.shape, bool)
    ix0, iy0 = max(0, x - a) - x0, max(0, y - a) - y0
    ix1, iy1 = min(W, x + w + a) - x0, min(H, y + h + a) - y0
    mask[iy0:iy1, ix0:ix1] = False
    vals = patch[mask]
    return float(np.median(vals)) if vals.size else None


def roi_contrast(frame_bgr, roi, footprint):
    """Item brightness / surroundings brightness, or None if it cannot be measured."""
    x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
    fx, fy, fw, fh = footprint
    gray = cv2.cvtColor(frame_bgr, cv2.COLOR_BGR2GRAY) if frame_bgr.ndim == 3 else frame_bgr
    item = gray[y + fy : y + fy + fh, x + fx : x + fx + fw]
    ring = _ring_brightness(gray, x, y, w, h)
    if item.size == 0 or not ring or ring < 8:
        return None
    return max(float(item.mean()), 1.0) / ring


_contrast_ratio = {}  # label -> live/ref contrast factor this frame (metrics)


def texture_gate_applies(label):
    low = label.lower()
    return any(k in low for k in TEXTURE_GATE_KEYWORDS)


TEXTURE_PRESENT_MIN = 0.75  # live/baseline edge ratio needed to call it PRESENT
TEXTURE_GONE_MAX = 0.50  # ratio below which the texture counts as "mostly gone"

# ── LOW VISIBILITY — Fix 3B, experimental (SPOTIT_LOW_VIS=0 disables) ──────────
# If, at calibration, the "item here" and "item gone" templates already look
# alike, the system cannot tell present from removed for that ROI — any verdict
# would be noise. Measured cos(here, gone): mouse1 0.79-0.82, every other lab ROI
# 0.52-0.65. Such ROIs show grey LOW VISIBILITY, never alert, and are left out of
# the dashboard state (so they can neither raise nor auto-resolve an alert).
LOW_VIS_ENABLED = os.environ.get("SPOTIT_LOW_VIS", "1").strip().lower() not in (
    "0",
    "false",
    "no",
    "off",
)
LOW_VIS_SEPARABILITY = 0.75  # cos(here, gone) at or above this -> LOW VISIBILITY
# Brightness rescue (2026-12-01, MLH304): a small, far item can still be far darker or
# brighter than its surroundings. When |log(contrast)| is at least this, the brightness
# check (CONTRAST_GATE) can tell a removal on its own, so the ROI stays monitored even
# though the two pictures look alike. 0.60 = item at most ~0.55x (or 1.8x) as bright as
# the desk around it. Measured at MLH304: middle-row keyboards 0.41-0.51 (rescued),
# back row 0.61-1.24 (stay LOW VISIBILITY). SPOTIT_LOW_VIS_RESCUE=0 turns the rescue off.
LOW_VIS_CONTRAST_RESCUE = 0.60
LOW_VIS_RESCUE_ENABLED = os.environ.get("SPOTIT_LOW_VIS_RESCUE", "1").strip().lower() not in (
    "0",
    "false",
    "no",
    "off",
)
# v2 adds frame_w / frame_h / stream / roi_res, so every row proves what
# resolution and RTSP profile it was measured on. A new file rather than extra
# columns on the old one: photos/detection_metrics.csv holds the Nov 2026 lab
# evidence in the 11-column format and must stay readable as-is.
METRICS_CSV = "data/metrics/detection_metrics_v2.csv"
# Per-frame acquisition facts for the metrics rows, refreshed every loop.
_frame_meta = {"w": 0, "h": 0, "stream": "unknown", "roi_res": "unknown"}
# Latest ring-foreground measurement per ROI label (see RING_GUARD_ENABLED).
_ring_fg = {}
# Latest live/baseline texture ratio per ROI label (Fix 3A); None = not measured.
_edge_ratio = {}
# ─────────────────────────────────────────────────────────────────────────

# ── MOBILENETV2 DNN GATEKEEPER CONFIG (Phase 2, Step 2.1) ──────────────────
# Per CLAUDE.md §3a: MobileNetV2 is a SECONDARY validation gate only. The
# classical absdiff/threshold pipeline above still does the first-pass
# "did anything change" job — this DNN only answers "is the target object
# still visually present in the flagged ROI crop, regardless of exact pose."
DNN_MODEL_DIR = os.path.join(DETECTOR_DIR, "models")
DNN_MODEL_PATH = os.path.join(DNN_MODEL_DIR, "mobilenetv2-7.onnx")
DNN_RAW_LABELS_PATH = os.path.join(DNN_MODEL_DIR, "synset_raw.txt")
DNN_LABELS_PATH = os.path.join(DNN_MODEL_DIR, "imagenet_classes.txt")

DNN_INPUT_SIZE = (224, 224)  # MobileNetV2 expects 224x224 RGB
DNN_TOP_K = 5  # target_label must appear in top-K predictions
DNN_CONFIDENCE_THRESHOLD = 0.15  # min softmax confidence to count as "present"

# ImageNet normalization constants (torchvision/ONNX MobileNetV2 preprocessing)
IMAGENET_MEAN = np.array([0.485, 0.456, 0.406], dtype=np.float32)
IMAGENET_STD = np.array([0.229, 0.224, 0.225], dtype=np.float32)

# Multiple sources tried in order — onnx/models moved to Git LFS-only hosting
# and Hugging Face mirrors it without requiring LFS on the client side, so
# it's listed first for reliability.
MOBILENET_MODEL_URLS = [
    "https://huggingface.co/onnxmodelzoo/mobilenetv2-7/resolve/main/mobilenetv2-7.onnx",
    "https://github.com/onnx/models/raw/main/validated/vision/classification/mobilenet/model/mobilenetv2-7.onnx",
]
MOBILENET_LABELS_URLS = [
    "https://raw.githubusercontent.com/onnx/models/main/validated/vision/classification/synset.txt",
]
# ─────────────────────────────────────────────────────────────────────────


def rescaleFrame(frame, scale=STREAM_SCALE):
    width = int(frame.shape[1] * scale)
    height = int(frame.shape[0] * scale)
    return cv2.resize(frame, (width, height), interpolation=cv2.INTER_AREA)


os.makedirs(SNAPSHOT_DIR, exist_ok=True)

# ── LOAD ROIs ─────────────────────────────────────────────────────────────
if not os.path.exists(ROI_FILE):
    with open(ROI_FILE, "w") as f:
        json.dump([], f)

with open(ROI_FILE, "r") as f:
    roi_list = json.load(f)
print(f"[SPOT-IT] Loaded {len(roi_list)} ROIs: {[r['label'] for r in roi_list]}")

BASELINE_COUNT = len(roi_list)  # all items present = baseline

# ── REFERENCE FRAME VARIABLES ──────────────────────────────────────────────
ref_bgr = None
ref_gray = None
ref_blur = None
TARGET_SIZE = (960, 540)


# ── MOBILENETV2 DNN GATEKEEPER — DOWNLOAD + INIT ──────────────────────────
def _download_with_fallback(urls, dest_path, min_size_bytes=1024, description="file"):
    """
    Downloads `dest_path` from the first URL in `urls` that works.
    Skips the download entirely if a valid-looking file already exists.
    Guards against saving HTML error pages or Git-LFS pointer stubs by
    rejecting anything smaller than `min_size_bytes`.
    """
    if os.path.exists(dest_path) and os.path.getsize(dest_path) >= min_size_bytes:
        print(
            f"[SPOT-IT][DNN] {description} already present at {dest_path} — skipping download."
        )
        return True

    os.makedirs(os.path.dirname(dest_path), exist_ok=True)

    for url in urls:
        try:
            print(f"[SPOT-IT][DNN] Downloading {description} from {url} ...")
            resp = requests.get(url, stream=True, timeout=30)
            resp.raise_for_status()

            tmp_path = dest_path + ".tmp"
            with open(tmp_path, "wb") as f:
                for chunk in resp.iter_content(chunk_size=8192):
                    if chunk:
                        f.write(chunk)

            if os.path.getsize(tmp_path) < min_size_bytes:
                print(
                    f"[SPOT-IT][DNN][WARN] Downloaded file too small "
                    f"({os.path.getsize(tmp_path)} bytes) — probably not the "
                    f"real file (e.g. an LFS pointer or HTML error page). "
                    f"Trying next source..."
                )
                os.remove(tmp_path)
                continue

            os.replace(tmp_path, dest_path)
            print(f"[SPOT-IT][DNN] Saved {description} -> {dest_path}")
            return True

        except Exception as e:
            print(f"[SPOT-IT][DNN][WARN] Failed to download from {url}: {e}")
            continue

    print(
        f"[SPOT-IT][DNN][ERROR] All sources failed for {description}. "
        f"DNN gatekeeper will be disabled and validate_presence_dnn() will fail OPEN."
    )
    return False


def _build_clean_labels_file(raw_path, clean_path):
    """
    Converts the raw ImageNet synset.txt (format: 'n01440764 tench, Tinca tinca')
    into a plain ordered list of class-name strings, one per line, index-aligned
    with MobileNetV2's 1000-way softmax output.
    """
    with open(raw_path, "r") as f_in:
        lines = f_in.readlines()

    cleaned = []
    for line in lines:
        line = line.strip()
        if not line:
            continue
        parts = line.split(" ", 1)  # drop the leading wnid (e.g. 'n01440764')
        cleaned.append(parts[1] if len(parts) > 1 else parts[0])

    with open(clean_path, "w") as f_out:
        f_out.write("\n".join(cleaned))

    print(f"[SPOT-IT][DNN] Parsed {len(cleaned)} class labels -> {clean_path}")


def ensure_mobilenet_assets():
    """Downloads the MobileNetV2 ONNX model + ImageNet labels if not already present."""
    model_ok = _download_with_fallback(
        MOBILENET_MODEL_URLS,
        DNN_MODEL_PATH,
        min_size_bytes=1_000_000,
        description="MobileNetV2 ONNX model",
    )
    labels_ok = _download_with_fallback(
        MOBILENET_LABELS_URLS,
        DNN_RAW_LABELS_PATH,
        min_size_bytes=5_000,
        description="ImageNet synset labels",
    )
    if labels_ok and not os.path.exists(DNN_LABELS_PATH):
        _build_clean_labels_file(DNN_RAW_LABELS_PATH, DNN_LABELS_PATH)

    return model_ok and os.path.exists(DNN_LABELS_PATH)


dnn_net = None
DNN_CLASS_LABELS = []

if ensure_mobilenet_assets():
    try:
        dnn_net = cv2.dnn.readNetFromONNX(DNN_MODEL_PATH)
        dnn_net.setPreferableBackend(cv2.dnn.DNN_BACKEND_OPENCV)
        dnn_net.setPreferableTarget(cv2.dnn.DNN_TARGET_CPU)
        with open(DNN_LABELS_PATH, "r") as f:
            DNN_CLASS_LABELS = [line.strip() for line in f if line.strip()]
        print(
            f"[SPOT-IT][DNN] MobileNetV2 gatekeeper loaded — "
            f"{len(DNN_CLASS_LABELS)} ImageNet classes ready."
        )
    except Exception as e:
        print(f"[SPOT-IT][DNN][ERROR] Failed to initialize DNN network: {e}")
        print(
            "[SPOT-IT][DNN] Continuing with classical-only detection "
            "(validate_presence_dnn will fail OPEN)."
        )
        dnn_net = None
        DNN_CLASS_LABELS = []
else:
    print(
        "[SPOT-IT][DNN] MobileNetV2 assets unavailable — "
        "continuing with classical-only detection."
    )


# ═══════════════════════════════════════════════════════════════════════════
# MOBILENETV2 AS A PERCEPTUAL SIMILARITY METRIC  (secondary gate)
# ═══════════════════════════════════════════════════════════════════════════
# docs/BUGS.md §3.2 correctly found that CLASSIFICATION fails
# here: asking the network to name an 80x60 blurry mouse crop against ImageNet's
# 1000 classes returns noise, because the features it needs were destroyed by
# the camera before inference ever started.
#
# But comparing TWO CROPS FROM THE SAME CAMERA through the same encoder is a
# different problem. Both sides carry identical blur and identical downsampling
# damage, so that degradation is common-mode and cancels in the comparison. We
# use the network as a learned, shift- and lighting-tolerant feature extractor
# and compare feature vectors by cosine similarity — never asking it "what is
# this object?", only "do these two views contain the same thing?".
#
# This keeps CLAUDE.md §8 intact: no class name is ever emitted, so this is not
# object-identity recognition. And it stays a genuine gatekeeper (§3a) on two
# counts — it runs ONLY inside the ambiguous similarity band, and it can only
# ever resolve PRESENT vs OCCLUDED. It can never declare an item ABSENT. ML in
# this pipeline can suppress an alarm; it can never raise one.

# Verified against models/mobilenetv2-7.onnx: this layer outputs (1, 1280, 1, 1),
# the global-average-pool immediately before the 1x1-conv classifier head. The
# "onnx_node!" prefix is required — there is no unprefixed alias for this node.
DNN_EMBED_LAYER = "onnx_node!mobilenetv20_features_pool0_fwd"
_dnn_embed_ok = dnn_net is not None
_dnn_embed_warned = False


def dnn_embed(bgr_crop):
    """Return the L2-normalised 1280-d MobileNetV2 feature vector for a crop.

    Returns None if the model or layer is unavailable — callers must treat None
    as "no opinion" and fall back to the classical decision, never as absence.
    Stopping at the pooling layer skips the classifier head, so this is actually
    cheaper than the full forward pass the old code ran.
    """
    global _dnn_embed_ok, _dnn_embed_warned
    if not _dnn_embed_ok or bgr_crop is None or bgr_crop.size == 0:
        return None
    if bgr_crop.shape[0] < 8 or bgr_crop.shape[1] < 8:
        return None
    try:
        resized = cv2.resize(bgr_crop, DNN_INPUT_SIZE, interpolation=cv2.INTER_AREA)
        rgb = cv2.cvtColor(resized, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        normalized = (rgb - IMAGENET_MEAN) / IMAGENET_STD
        blob = normalized.transpose(2, 0, 1)[np.newaxis, :, :, :].astype(np.float32)
        dnn_net.setInput(blob)
        _t0 = time.perf_counter()
        vec = dnn_net.forward(DNN_EMBED_LAYER).flatten().astype(np.float32)
        AB_STATS["dnn_calls"] += 1
        AB_STATS["dnn_seconds"] += time.perf_counter() - _t0
        norm = float(np.linalg.norm(vec))
        if norm < 1e-6:
            return None
        return vec / norm
    except Exception as e:
        if not _dnn_embed_warned:
            _dnn_embed_warned = True
            _dnn_embed_ok = False
            print(
                f"[SPOT-IT][DNN][WARN] Embedding layer '{DNN_EMBED_LAYER}' unavailable "
                f"({e}). Falling back to classical-only presence decisions; ambiguous "
                f"cases will be treated as PRESENT (fail open, never a false alarm)."
            )
        return None


def validate_presence_dnn(
    roi_crop,
    target_label,
    top_k=DNN_TOP_K,
    conf_threshold=DNN_CONFIDENCE_THRESHOLD,
    verbose=False,
):
    """
    Secondary ML validation gate (gatekeeper pattern, CLAUDE.md §3a).

    Classifies a cropped ROI image with MobileNetV2 (ImageNet-1k, 1000 classes)
    and checks whether `target_label` appears among the model's top-K predicted
    classes with sufficient confidence. This does NOT replace the classical
    absdiff/threshold pipeline — it is only called on crops the classical
    pipeline has already flagged as changed, to answer "is the expected object
    still visually present here" (e.g. after being nudged, not removed).

    Args:
        roi_crop     : BGR image crop (numpy array) of the flagged ROI.
        target_label : Expected object label, e.g. "keyboard", "mouse",
                        "monitor", "backpack". Matched case-insensitively
                        against MobileNetV2's ImageNet class names.
        top_k         : How many top predictions to search for a match.
        conf_threshold: Minimum softmax confidence required to count as present.
        verbose       : Whether to print classification diagnostic output.

    Returns:
        (is_present: bool, confidence: float)
        - If the target label is found in the top-K predictions with
          confidence >= conf_threshold  -> (True, confidence)
        - If found but below threshold, or not found at all -> (False, confidence
          of the best matching class, or of the top-1 class if no match)
        - If the DNN isn't available or inference fails, this fails OPEN
          (True, 0.0) so a missing/broken model never blocks the classical
          pipeline's own decision-making.
    """
    if (
        dnn_net is None
        or not DNN_CLASS_LABELS
        or roi_crop is None
        or roi_crop.size == 0
    ):
        return True, 0.0

    try:
        resized = cv2.resize(roi_crop, DNN_INPUT_SIZE, interpolation=cv2.INTER_AREA)
        rgb = cv2.cvtColor(resized, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        normalized = (rgb - IMAGENET_MEAN) / IMAGENET_STD
        blob = normalized.transpose(2, 0, 1)[np.newaxis, :, :, :].astype(np.float32)

        dnn_net.setInput(blob)
        raw_output = dnn_net.forward().flatten()

        exp_scores = np.exp(raw_output - np.max(raw_output))
        probs = exp_scores / exp_scores.sum()

        top_indices = np.argsort(probs)[::-1][:top_k]
        target = target_label.strip().lower()

        # Map custom labels to standard ImageNet synonyms
        label_mappings = {
            "mini_fan": ["fan", "blower", "ventilator"],
            "headphones": ["headphones", "earphone", "headset"],
            "tumbler": ["tumbler", "cup", "mug", "bottle", "water bottle"],
            "box": [
                "box",
                "carton",
                "crate",
                "package",
                "container",
                "chest",
                "cube",
                "block",
            ],
            "mouse": ["mouse", "computer mouse", "pointing device", "trackball"],
            "keyboard": [
                "keyboard",
                "computer keyboard",
                "typewriter keyboard",
                "keypad",
            ],
            "monitor": [
                "monitor",
                "screen",
                "television",
                "computer monitor",
                "display",
            ],
            "pc": ["desktop computer", "computer", "screen", "monitor"],
            "computer": ["desktop computer", "computer", "screen", "monitor"],
            "laptop": ["laptop", "notebook", "notebook computer", "computer"],
            "watch": [
                "watch",
                "stopwatch",
                "digital watch",
                "wrist watch",
                "wristwatch",
                "clock",
                "timepiece",
            ],
            "umbrella": ["umbrella", "parasol", "brolly"],
        }

        search_terms = [target]
        if target in label_mappings:
            search_terms.extend(label_mappings[target])

        for idx in top_indices:
            class_names = [n.strip().lower() for n in DNN_CLASS_LABELS[idx].split(",")]
            for term in search_terms:
                if any(
                    term == name or term in name or name in term for name in class_names
                ):
                    confidence = float(probs[idx])
                    is_present = confidence >= conf_threshold
                    if verbose:
                        print(
                            f"[SPOT-IT][DNN] Target '{target_label}' matched ImageNet class '{DNN_CLASS_LABELS[idx]}' "
                            f"with {confidence:.1%} confidence (thresh: {conf_threshold:.1%}) -> Result: {'Present' if is_present else 'Absent'}"
                        )
                    return is_present, confidence

        # target_label never appeared in the top-K at all
        top1_idx = top_indices[0]
        top1_name = DNN_CLASS_LABELS[top1_idx]
        top1_confidence = float(probs[top1_idx])
        if verbose:
            print(
                f"[SPOT-IT][DNN] Target '{target_label}' NOT in top-{top_k} predictions. Top 1 predicted: '{top1_name}' ({top1_confidence:.1%}) -> Result: Absent"
            )
        return False, top1_confidence

    except Exception as e:
        print(f"[SPOT-IT][DNN][WARN] Inference failed: {e} — failing OPEN.")
        return True, 0.0


# ─────────────────────────────────────────────────────────────────────────

# ── THREADED VIDEO STREAM TO ELIMINATE RTSP LATENCY ───────────────────────
import threading


class VideoStream:
    STALE_TIMEOUT_SEC = 15  # reconnect if stream goes dead for 15 seconds

    def __init__(self, src):
        self.src = src
        self.fallback_src = (
            src.replace("/stream1", "/stream2") if "/stream1" in src else src
        )
        self.cap = None
        self.ret = False
        self.frame = None
        # Monotonic counter incremented on every genuinely NEW decoded frame.
        # The detection loop spins faster (~33 Hz) than the RTSP stream delivers
        # (15-20 fps), so without this it re-processes the same cached frame and
        # any frame-counting logic silently counts iterations, not observations.
        self.seq = 0
        self.last_good_frame_at = time.time()
        self.stopped = False
        self.lock = threading.Lock()
        # Which RTSP profile actually opened. The fallback below is silent by
        # design, so without this a test could run on the 640x360 sub-stream
        # and nothing in the evidence would say so.
        self.stream_name = None
        # True while (re)opening the stream. read() keeps returning the last
        # cached frame when the camera stops, so callers cannot tell a frozen
        # picture from a live one by the frame alone — see camera_status().
        self.reconnecting = True
        # False until the first real frame arrives, so "last frame" is never
        # reported as the detector's start time.
        self.ever_received = False

    @staticmethod
    def _profile(url):
        if "/stream2" in url:
            return "stream2"
        if "/stream1" in url:
            return "stream1"
        return "other"

    def start(self):
        threading.Thread(target=self.update, args=(), daemon=True).start()
        threading.Thread(target=self._watchdog, args=(), daemon=True).start()
        return self

    def _try_open(self, url):
        try:
            temp_cap = cv2.VideoCapture(url)
            temp_cap.set(cv2.CAP_PROP_BUFFERSIZE, 1)
            if temp_cap.isOpened():
                r, f = temp_cap.read()
                if r and f is not None:
                    return temp_cap, r, f
            temp_cap.release()
        except Exception:
            pass
        return None, False, None

    def update(self):
        # Try main stream1 first; fallback to stream2 if stream1 is locked
        used = self.src
        cap_obj, r, f = self._try_open(self.src)
        if cap_obj is None and self.fallback_src != self.src:
            print(
                "[SPOT-IT][VideoStream] Main stream locked — attempting fallback to the sub-stream (stream2)..."
            )
            used = self.fallback_src
            cap_obj, r, f = self._try_open(self.fallback_src)

        with self.lock:
            if cap_obj is not None:
                self.cap = cap_obj
                self.ret = r
                self.frame = f
                self.seq += 1
                self.last_good_frame_at = time.time()
                self.ever_received = True
                self.stream_name = self._profile(used)
            self.reconnecting = False
        if cap_obj is not None and self.stream_name == "stream2":
            print(
                "[SPOT-IT][VideoStream][WARN] Running on stream2 (sub-stream, lower "
                "resolution). Detection will hold until the baseline matches."
            )

        while not self.stopped:
            with self.lock:
                current_cap = self.cap

            if current_cap is None or not current_cap.isOpened():
                time.sleep(0.5)
                continue

            try:
                ret, frame = current_cap.read()
                if ret and frame is not None:
                    with self.lock:
                        self.ret = ret
                        self.frame = frame
                        self.seq += 1
                        self.last_good_frame_at = time.time()
                        self.ever_received = True
                else:
                    time.sleep(0.05)
            except Exception:
                time.sleep(0.1)

    def _reconnect(self):
        if self.stopped:
            return
        print(f"[SPOT-IT][WATCHDOG] Dead stream detected. Reconnecting RTSP...")
        with self.lock:
            old_cap = self.cap
            self.cap = None
            self.reconnecting = True

        if old_cap is not None:
            try:
                old_cap.release()
            except Exception:
                pass

        used = self.src
        cap_obj, r, f = self._try_open(self.src)
        if cap_obj is None and self.fallback_src != self.src:
            used = self.fallback_src
            cap_obj, r, f = self._try_open(self.fallback_src)

        with self.lock:
            if cap_obj is not None:
                self.cap = cap_obj
                self.ret = r
                self.frame = f
                self.seq += 1
                self.last_good_frame_at = time.time()
                self.ever_received = True
                self.stream_name = self._profile(used)
                print(
                    f"[SPOT-IT][WATCHDOG] Reconnected successfully ({self.stream_name})."
                )
            else:
                print("[SPOT-IT][WATCHDOG] Reconnect attempt failed — will retry.")
            self.reconnecting = False

    def _watchdog(self):
        while not self.stopped:
            time.sleep(4)
            with self.lock:
                no_stream = self.cap is None
                last_time = self.last_good_frame_at
                busy = self.reconnecting

            if busy:
                continue
            # Retry when the stream is gone as well as when it is stale. The old
            # condition required a live capture object, so after ONE failed
            # reconnect (cap = None) — or a camera that was off at startup — the
            # watchdog never tried again and the feed stayed dead until restart.
            if no_stream or (time.time() - last_time > self.STALE_TIMEOUT_SEC):
                self._reconnect()

    def camera_status(self):
        """(state, seconds since the last NEW frame) — 'live', 'offline' or
        'reconnecting'. The frame itself cannot tell you this: read() keeps
        returning the last cached frame after the camera stops."""
        with self.lock:
            age = (
                (time.time() - self.last_good_frame_at) if self.ever_received else None
            )
            if self.reconnecting:
                return "reconnecting", age
            if self.cap is None:
                return "offline", age
        return (
            "live" if age is not None and age <= CAMERA_STALE_SEC else "offline"
        ), age

    def read(self):
        with self.lock:
            return self.ret, self.frame

    def read_seq(self):
        """Like read(), but also returns the frame's sequence number so callers
        can tell a freshly decoded frame from a re-read of the cached one."""
        with self.lock:
            return self.ret, self.frame, self.seq

    def isOpened(self):
        with self.lock:
            return self.cap is not None and self.cap.isOpened() and self.ret

    def release(self):
        self.stopped = True
        with self.lock:
            old_cap = self.cap
            self.cap = None
            self.ret = False

        if old_cap is not None:
            try:
                old_cap.release()
            except Exception:
                pass


class FileStream:
    """VideoStream's interface, backed by a recorded clip instead of RTSP.

    Deliberately synchronous, unlike VideoStream: a background reader thread
    would race to the end of the file while the detection loop was still
    working on frame 3, so most of the clip would never be scored. Here one
    read_seq() call yields exactly one frame, which is what makes the replay
    a fair, repeatable comparison — both arms see every frame, in order.
    """

    def __init__(self, path):
        self.path = path
        self.cap = cv2.VideoCapture(path)
        self.ret, self.frame = (False, None)
        self.seq = 0
        self.stream_name = "replay"
        self.finished = False
        fps = self.cap.get(cv2.CAP_PROP_FPS) if self.cap.isOpened() else 0
        # A clip with broken FPS metadata would otherwise divide by zero below.
        self.fps = fps if fps and 1.0 < fps < 120.0 else 15.0
        self.frame_dt = 1.0 / self.fps
        self.total_frames = (
            int(self.cap.get(cv2.CAP_PROP_FRAME_COUNT)) if self.cap.isOpened() else 0
        )

    def camera_status(self):
        return "live", 0.0

    def start(self):
        return self

    def read_seq(self):
        if self.finished:
            return False, self.frame, self.seq
        ret, frame = self.cap.read()
        if not ret or frame is None:
            self.finished = True
            return False, self.frame, self.seq
        self.ret, self.frame = True, frame
        self.seq += 1
        return True, frame, self.seq

    def read(self):
        ret, frame, _ = self.read_seq()
        return ret, frame

    def isOpened(self):
        return self.cap is not None and self.cap.isOpened() and not self.finished

    def release(self):
        self.finished = True
        if self.cap is not None:
            try:
                self.cap.release()
            except Exception:
                pass


def get_camera_rtsp_url(room_id):
    """
    Query get_room_camera.php dynamically to fetch camera credentials and RTSP URL for the given room.
    """
    try:
        # Build URL dynamically from API_URL to support localhost or production server domain
        base_url = API_URL.split("/auth/")[0]
        url = f"{base_url}/auth/get_room_camera.php?room_id={room_id}&api_key={API_KEY}"
        if CAMERA_NO != 1:
            url += f"&camera={CAMERA_NO}"

        response = requests.get(url, timeout=5)
        if response.status_code == 200:
            data = response.json()
            if data.get("success") and data.get("configured"):
                rtsp_url = data.get("rtsp_url")
                print(
                    f"[SPOT-IT] Retrieved camera RTSP url for room '{room_id}' dynamically."
                )
                return rtsp_url
            else:
                print(
                    f"[SPOT-IT][INFO] Room '{room_id}' has NO camera configured in database."
                )
                if room_id == "DESK":
                    return RTSP_URL
                return None
        else:
            print(
                f"[SPOT-IT][WARN] Failed to contact get_room_camera.php, status: {response.status_code}"
            )
    except Exception as e:
        print(f"[SPOT-IT][ERROR] Error fetching dynamic camera credentials: {e}")

    if room_id == "DESK":
        return RTSP_URL
    return None


# ── RESOLVE THIS ROOM'S CAMERA BEFORE OPENING ANYTHING ────────────────────
# Must run before VideoStream opens. A lab room's real RTSP URL/credentials
# live in spotit_monitor_db.rooms (via get_room_camera.php), not in the
# DESK-only RTSP_URL built above from DESK_CAMERA_*. Opening with RTSP_URL
# first — the old bug — meant a lab room's very first connection attempt
# always used the DESK sandbox account and failed 401, silently "corrected"
# later only if a dynamic room switch happened to run (it never does for a
# room passed on the command line — see CLI_ROOM_ID below).
if AB_REPLAY:
    CURRENT_RTSP_URL = AB_SOURCE
elif ROOM_ID == "DESK":
    CURRENT_RTSP_URL = RTSP_URL
else:
    CURRENT_RTSP_URL = get_camera_rtsp_url(ROOM_ID)
print(
    f"[SPOT-IT] Room '{ROOM_ID}' camera resolution: "
    + (
        "replay file"
        if AB_REPLAY
        else (
            "DESK sandbox config"
            if ROOM_ID == "DESK"
            else (
                "assigned (get_room_camera.php)"
                if CURRENT_RTSP_URL
                else "NONE — no camera assigned or lookup failed"
            )
        )
    )
)

# ── CONNECT TO STREAM ─────────────────────────────────────────────────────
if AB_REPLAY:
    if not os.path.exists(AB_SOURCE):
        print(f"[ERROR] A/B replay file not found: {AB_SOURCE}")
        exit()
    print(f"[SPOT-IT][A/B] REPLAY MODE — source: {AB_SOURCE}")
    cap = FileStream(AB_SOURCE).start()
    if not cap.isOpened():
        print(f"[ERROR] Cannot decode video file: {AB_SOURCE}")
        exit()
    print(
        f"[SPOT-IT][A/B] Clip: {cap.total_frames} frames @ {cap.fps:.1f} fps "
        f"(~{cap.total_frames / cap.fps:.1f}s) | API posting DISABLED"
    )
elif CURRENT_RTSP_URL is None:
    # No camera assigned to this room (or the get_room_camera.php lookup
    # failed — the function above already printed which). Do not fall back to
    # DESK and do not try to open a capture at all; the main loop's existing
    # `CURRENT_RTSP_URL is None or cap is None` branch renders a STANDBY frame
    # and keeps polling for a camera assignment instead of crashing.
    print(
        f"[SPOT-IT][STANDBY] No camera for room '{ROOM_ID}'. Assign one in Room Setup; "
        f"not opening any capture."
    )
    cap = None
else:
    # Never print the password: console output ends up in logs and screenshots.
    _rtsp_redacted = re.sub(r"//([^:/@]+):[^@]*@", r"//\1:***@", CURRENT_RTSP_URL)
    print(f"[SPOT-IT] Connecting to stream: {_rtsp_redacted}")
    cap = VideoStream(CURRENT_RTSP_URL).start()

    # Wait up to 15 seconds for the background connection to resolve
    start_wait = time.time()
    while not cap.isOpened() and time.time() - start_wait < 15.0:
        time.sleep(0.5)

    if not cap.isOpened():
        # Keep running (WEB-07). Exiting here made an unreachable camera look like
        # a dead detector; now the watchdog keeps retrying and the dashboard
        # shows CAMERA OFFLINE / RECONNECTING instead of DETECTOR OFFLINE.
        print("[SPOT-IT][WARN] Camera not reachable yet — will keep retrying. Check:")
        print("  1. Camera and this PC are on the same network")
        print(f"  2. URL is correct: {_rtsp_redacted}")
        print(
            "  3. The room-config lookup itself succeeded (see 'camera resolution' above) "
            "— if it did, this failure is the camera's RTSP response, not the lookup."
        )

if cap is not None:
    print("[SPOT-IT] Stream connected. Starting detection loop...")
else:
    print(
        "[SPOT-IT] Starting in standby — no camera assigned. Detection loop running, scoring nothing."
    )
print("[SPOT-IT] Press Q to quit.\n")

# ── LOAD / AUTO-CAPTURE REFERENCE FRAME ──────────────────────────────────
ref_bgr = cv2.imread(REF_IMAGE)
if (ref_bgr is None or ref_bgr.shape[0] < 50) and cap is None:
    # Standby (no camera assigned): nothing to read a baseline from. Don't
    # touch `cap.read()` here — the main loop's own STANDBY branch is what
    # actually waits for a camera to show up.
    print(
        "[SPOT-IT] No baseline and no camera assigned — staying in standby, no auto-capture attempted."
    )
    ref_bgr = None
elif ref_bgr is None or ref_bgr.shape[0] < 50:
    print(
        f"[SPOT-IT] Reference image missing or invalid! Capturing baseline directly from VideoStream..."
    )
    ref_wait_start = time.time()
    ret_ref, frame_ref = cap.read()
    while (not ret_ref or frame_ref is None) and (time.time() - ref_wait_start < 10.0):
        time.sleep(0.2)
        ret_ref, frame_ref = cap.read()

    if ret_ref and frame_ref is not None:
        width = int(frame_ref.shape[1] * STREAM_SCALE)
        height = int(frame_ref.shape[0] * STREAM_SCALE)
        ref_bgr = cv2.resize(frame_ref, (width, height), interpolation=cv2.INTER_AREA)
        os.makedirs(os.path.dirname(REF_IMAGE), exist_ok=True)
        cv2.imwrite(REF_IMAGE, ref_bgr)
        print(
            f"[SPOT-IT] Successfully captured and saved new baseline image: {REF_IMAGE}"
        )
    else:
        # Keep running (WEB-07). Exiting here made an unreachable camera look like
        # a dead detector. The main loop already handles a missing baseline: it
        # shows "NO BASELINE" and reloads as soon as a baseline file appears.
        print(
            "[SPOT-IT][WARN] No camera frame yet, so no baseline could be captured. "
            "Running without one until the camera delivers frames or a baseline is captured."
        )
        ref_bgr = None

if ref_bgr is not None:
    ref_gray = cv2.cvtColor(ref_bgr, cv2.COLOR_BGR2GRAY)
    ref_blur = cv2.GaussianBlur(ref_gray, (21, 21), 0)
    TARGET_SIZE = (ref_bgr.shape[1], ref_bgr.shape[0])
    print(
        f"[SPOT-IT] Reference frame loaded — size: {TARGET_SIZE} | Baseline items count: {BASELINE_COUNT}"
    )
else:
    ref_gray = ref_blur = None

# ── PER-ROI STATE ─────────────────────────────────────────────────────────
consistency_count = {roi["label"]: 0 for roi in roi_list}
active_events = {roi["label"]: False for roi in roi_list}

# Phase 2 Upgrades State
active_detection_ids = {roi["label"]: None for roi in roi_list}
snapshot_b_triggered = {roi["label"]: False for roi in roi_list}
clean_snapshot_saved = {roi["label"]: False for roi in roi_list}
seq_completed = {roi["label"]: False for roi in roi_list}
last_seq_snapshot_time = {roi["label"]: 0 for roi in roi_list}
ok_consistency_count = {roi["label"]: 0 for roi in roi_list}
prev_roi_gray = {roi["label"]: None for roi in roi_list}
shifted_locations = {roi["label"]: None for roi in roi_list}
missing_timestamps = {}
registered_seq_count = {
    roi["label"]: 0 for roi in roi_list
}  # unlimited progression frame counter per Tier 1 item
unreg_first_seen = {}
stage2_triggered = {}
item_occupied_crops = {}
unreg_absence_count = {}
monitoring_paused = False

# ── DUAL-TEMPLATE PRESENCE STATE (see CLAUDE.md §3a) ──────────────────────
# label -> {footprint, frac, embed_present, embed_empty, hist_present, hist_empty}
# Built once against ref_bgr by calibrate_roi_baselines() and rebuilt on every
# config/baseline reload.
roi_templates = {}

# Wall-clock presence/absence accumulators. Frame counting is unreliable here
# because the loop outruns the RTSP frame rate (see VideoStream.seq).
absent_time = {roi["label"]: 0.0 for roi in roi_list}
present_time = {roi["label"]: 0.0 for roi in roi_list}
# Continuous *motionless* OCCLUDED time — drives the stuck-occlusion escape.
occluded_time = {roi["label"]: 0.0 for roi in roi_list}
# One "confirming..." line per absence, cleared when the item is seen again.
absence_announced = {roi["label"]: False for roi in roi_list}
_absent_onset = {}  # label -> clock when its current absent streak began (YOLO_ASYNC)
roi_state = {roi["label"]: "PRESENT" for roi in roi_list}
prev_roi_gray_prev = {roi["label"]: None for roi in roi_list}
last_tick_time = time.time()
last_processed_seq = -1

last_rois_mtime = os.path.getmtime(ROI_FILE) if os.path.exists(ROI_FILE) else 0
last_ref_mtime = os.path.getmtime(REF_IMAGE) if os.path.exists(REF_IMAGE) else 0
last_mode_mtime = 0
# Room-tagged dashboard signals (2026-11-23, auth/detector_state.php
# detector_tag_signal). Last id seen per kind; None until the first poll, so a
# signal already in the file when this detector starts is not replayed.
_signal_seen = {"reset": None, "clear": None}


def _room_signal(mode_data, kind, legacy_flag):
    """Should this detector act on a reset/clear signal, and may it clear the flag?

    Not pinned to a room (no room argument): exactly the old behaviour — act
    on the boolean flag and clear it. Pinned: act once per new signal id
    addressed to this room ('' = every room) and leave the flag for the other
    detectors (camera 2 of the same room, other rooms). Returns (act, clear_flag).
    """
    sig_id = str(mode_data.get(f"{kind}_signal_id") or "")
    if CLI_ROOM_ID is None:
        return bool(legacy_flag), True
    if not sig_id:
        # Written by an older writer (no id): old behaviour. Still counts as
        # this detector's first poll, so the next tagged signal is not skipped.
        _signal_seen[kind] = ""
        return bool(legacy_flag), True
    sig_room = str(mode_data.get(f"{kind}_signal_room") or "").upper()
    first_poll = _signal_seen[kind] is None
    is_new = sig_id != _signal_seen[kind]
    _signal_seen[kind] = sig_id
    return (bool(legacy_flag) and is_new and not first_poll and sig_room in ("", ROOM_ID)), False


IS_PRODUCTION_MODE = False  # updated dynamically from detection_mode.json
SANDBOX_TRACKING_MODE = (
    "registered"  # 'registered' | 'unregistered' — updated dynamically
)


# ── HELPERS ───────────────────────────────────────────────────────────────
def validate_presence_classical(crop, label="object"):
    """
    Secondary Computer Vision Gatekeeper Filter for the left-item path.
    Analyzes texture variance and edge density to reject shadows and lighting noise.

    Returns (is_real_object, confidence, measurements) — the measurements dict is
    what makes the gates tunable from data instead of guesswork when a real item
    is being rejected.
    """
    if crop is None or crop.shape[0] < 20 or crop.shape[1] < 20:
        return (
            False,
            0.0,
            {"reason": "crop too small", "w": 0 if crop is None else crop.shape[1]},
        )
    try:
        gray_crop = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY)
        laplacian_var = cv2.Laplacian(gray_crop, cv2.CV_64F).var()
        edges = cv2.Canny(gray_crop, 40, 120)
        total_px = float(crop.shape[0] * crop.shape[1])
        edge_density = cv2.countNonZero(edges) / total_px

        # A physical object has texture variance and a crisp outline; a cast
        # shadow is flat and soft-edged. Both gates must pass.
        ok_lap = laplacian_var >= LEFT_MIN_LAPLACIAN
        ok_edge = edge_density >= LEFT_MIN_EDGE_DENSITY
        confidence = min(1.0, (laplacian_var / 250.0) * (edge_density / 0.08))
        return (
            ok_lap and ok_edge,
            confidence,
            {
                "laplacian": laplacian_var,
                "edge_density": edge_density,
                "ok_lap": ok_lap,
                "ok_edge": ok_edge,
            },
        )
    except Exception:
        return True, 0.5, {"reason": "measurement failed"}


prev_frame_blur = None


def is_scene_stable(frame_blur):
    global prev_frame_blur

    # In classical mode this must behave like the pre-MobileNetV2 system, which
    # measured motion against the BASELINE photo, not against the previous frame
    # (main_classical_only.py: cv2.absdiff(ref_blur, frame_blur)). The two are
    # not equivalent — vs-baseline stays elevated for as long as the scene
    # differs from the reference, vs-previous-frame falls back to zero as soon as
    # movement stops. Reproducing the old gate is what makes "Classical Only"
    # an honest reproduction of the old system rather than a lookalike.
    if PIPELINE_MODE == "classical" and ref_blur is not None:
        full_diff = cv2.absdiff(ref_blur, frame_blur)
        _, full_thr = cv2.threshold(full_diff, THRESHOLD, 255, cv2.THRESH_BINARY)
        motion_pct = cv2.countNonZero(full_thr) / (TARGET_SIZE[0] * TARGET_SIZE[1])
        prev_frame_blur = frame_blur.copy()  # keep warm for a switch back
        return motion_pct < SCENE_MOTION_LIMIT, motion_pct

    if prev_frame_blur is None:
        prev_frame_blur = frame_blur.copy()
        return True, 0.0
    full_diff = cv2.absdiff(prev_frame_blur, frame_blur)
    _, full_thr = cv2.threshold(full_diff, THRESHOLD, 255, cv2.THRESH_BINARY)
    total_px = TARGET_SIZE[0] * TARGET_SIZE[1]
    changed_px = cv2.countNonZero(full_thr)
    motion_pct = changed_px / total_px
    prev_frame_blur = frame_blur.copy()
    return motion_pct < SCENE_MOTION_LIMIT, motion_pct


def check_roi(roi, thresh_mask):
    x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
    roi_mask = thresh_mask[y : y + h, x : x + w]
    total_pixels = w * h
    changed_pixels = cv2.countNonZero(roi_mask)
    change_pct = changed_pixels / total_pixels
    return change_pct >= MIN_CHANGE_PERCENT, change_pct


# ═══════════════════════════════════════════════════════════════════════════
# DUAL-TEMPLATE PRESENCE DETECTION
# ═══════════════════════════════════════════════════════════════════════════
# THE PROBLEM (docs/BUGS.md §3.1)
# The old pipeline asked "can I find the item's reference crop near this ROI?"
# and answered it with cv2.matchTemplate. On a textured wooden desk that
# question is unanswerable: the reference crop is mostly desk, so BARE DESK
# correlates against it at ~0.65 and a removed mouse still reads as present.
# Raising the threshold to reject that then rejects the item itself under a
# passing shadow. It is a formulation problem, not a tuning problem.
#
# THE FIX — give the removal something of its own to match against.
# The old comparison was one-sided: only "does this look like the item?", with
# no competing hypothesis. So we build a SECOND template at calibration time by
# inpainting the item out of the reference frame, reconstructing that patch of
# desk from the texture immediately around it. That is a physically meaningful
# prediction of what the camera will see once the item is lifted away.
#
# Every live frame is then scored against BOTH:
#     sim_present  = similarity(live, "item is here"  template)
#     sim_empty    = similarity(live, "item is gone"  template)
#
#     sim_present high                  -> PRESENT   (item still there)
#     sim_present low, sim_empty high   -> ABSENT    (bare surface revealed)
#     both low                          -> OCCLUDED  (a hand/bag is in the way)
#
# Wood grain can no longer cause a false PRESENT, because bare wood now matches
# the empty template far better than it matches the item template. The wood is
# still there in both — but it is no longer the only thing being compared.
#
# WHY THIS SURVIVES LIGHTING CHANGES
# Comparison is by MobileNetV2 feature-space cosine, not raw pixels. Measured on
# the real ROOM_1 frame at +-25% brightness, sim_present moved by less than 0.02.
#
# WHY OCCLUSION IS SAFE
# A hand matches neither template, so it lands in OCCLUDED, which HOLDS the
# timers rather than advancing them. A motionless hand resting on the mouse
# therefore cannot raise an alarm — the case the old local_motion > 0.05 hack
# structurally could not handle (BUGS.md §3.3).
#
# ML BOUNDARY (CLAUDE.md §3a, §8)
# The classical absdiff/threshold gate (check_roi) still does the first pass and
# decides whether anything changed at all; the network is consulted only on
# already-flagged crops. It compares two crops from the same camera and never
# emits a class name, so this is perceptual similarity, not object identity
# recognition. See dnn_embed() for why comparison succeeds on small crops where
# classification failed. classical_similarity() below is the fallback whenever
# the model is unavailable, so detection degrades rather than stopping.


def _chroma_hist(bgr_crop):
    """Chroma-only (a*, b*) Lab histogram — the classical similarity fallback.

    Excludes L* deliberately: lightness tracks illumination, so binning it makes
    a 25% dimming look like a different object. Hue/saturation is what actually
    identifies the item.
    """
    if bgr_crop is None or bgr_crop.size == 0:
        return None
    lab = cv2.cvtColor(bgr_crop, cv2.COLOR_BGR2LAB)
    hist = cv2.calcHist([lab], [1, 2], None, [16, 16], [0, 256, 0, 256])
    cv2.normalize(hist, hist, 0, 1, cv2.NORM_MINMAX)
    return hist.flatten()


def classical_similarity(ref_hist, live_crop):
    """Fallback similarity when MobileNetV2 is unavailable. Weaker than the
    embedding (chroma alone cannot tell a red tumbler from a red mug) but it
    keeps the same three-way decision working with no model present."""
    if ref_hist is None:
        return None
    live_hist = _chroma_hist(live_crop)
    if live_hist is None:
        return None
    try:
        return float(max(0.0, cv2.compareHist(ref_hist, live_hist, cv2.HISTCMP_CORREL)))
    except Exception:
        return None


def _inpaint_item_away(image_bgr, box):
    """Reconstruct the surface hidden behind an item, from its own surroundings.

    cv2.inpaint propagates the neighbouring texture inward, so for an item on a
    wooden desk it returns that patch of desk complete with plausible grain —
    exactly the appearance the camera will produce once the item is lifted.
    """
    x, y, w, h = box
    H, W = image_bgr.shape[:2]
    pad = max(w, h)
    px1, py1 = max(0, x - pad), max(0, y - pad)
    px2, py2 = min(W, x + w + pad), min(H, y + h + pad)
    region = image_bgr[py1:py2, px1:px2].copy()

    mask = np.zeros(region.shape[:2], np.uint8)
    mx, my = x - px1, y - py1
    mask[my + 2 : my + h - 2, mx + 2 : mx + w - 2] = 255
    if cv2.countNonZero(mask) == 0:
        return None

    filled = cv2.inpaint(region, mask, 5, cv2.INPAINT_TELEA)
    out = image_bgr.copy()
    out[py1:py2, px1:px2] = filled
    return out


def _item_footprint(ref_crop, empty_crop):
    """Locate the item's actual outline inside its ROI box.

    The item sits exactly where the reference frame disagrees with its own
    inpainted version, so differencing the two recovers its silhouette without
    any manual annotation.

    This matters a lot for small items: the mouse box is ~47% bare desk, and
    that padding dilutes every comparison equally, shrinking the gap between
    "present" and "removed" to almost nothing. Cropping to the footprint took
    the mouse's removal margin from 0.03 to a clean separation.

    Returns ((fx, fy, fw, fh), area_fraction) in ROI-local coordinates.
    """
    try:
        a = cv2.cvtColor(ref_crop, cv2.COLOR_BGR2LAB).astype(np.float32)
        b = cv2.cvtColor(empty_crop, cv2.COLOR_BGR2LAB).astype(np.float32)
        diff = np.linalg.norm(a - b, axis=2)
        thr = max(12.0, float(np.percentile(diff, 60)))
        m = (diff > thr).astype(np.uint8) * 255
        m = cv2.morphologyEx(m, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
        m = cv2.morphologyEx(m, cv2.MORPH_OPEN, np.ones((3, 3), np.uint8))
        n, _, stats, _ = cv2.connectedComponentsWithStats(m, 8)
        if n <= 1:
            return None, 0.0
        big = 1 + int(np.argmax(stats[1:, cv2.CC_STAT_AREA]))
        fx, fy, fw, fh, area = stats[big]
        pad = 2
        fx, fy = max(0, int(fx) - pad), max(0, int(fy) - pad)
        fw = min(ref_crop.shape[1] - fx, int(fw) + 2 * pad)
        fh = min(ref_crop.shape[0] - fy, int(fh) + 2 * pad)
        if fw < 6 or fh < 6:
            return None, 0.0
        frac = float(area) / float(ref_crop.shape[0] * ref_crop.shape[1])
        return (fx, fy, fw, fh), frac
    except Exception as e:
        print(f"[SPOT-IT][CALIB] footprint extraction failed: {e}")
        return None, 0.0


def evaluate_roi_presence(frame_bgr, roi, prev_state=None):
    """Classify one ROI as PRESENT / ABSENT / OCCLUDED for the current frame.

    Returns (state, sim_present, sim_empty, used_dnn).
    Fails safe: if this ROI was never calibrated, report PRESENT rather than
    inventing an alarm from a measurement we know is meaningless.

    Hysteresis: if coming out of ABSENT state, require higher confidence (0.85)
    to flip back to PRESENT, preventing oscillation on frame-to-frame noise.
    """
    label = roi["label"]
    tpl = roi_templates.get(label)
    if not tpl:
        return "PRESENT", 1.0, 0.0, False

    x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
    fx, fy, fw, fh = tpl["footprint"]
    live = frame_bgr[y + fy : y + fy + fh, x + fx : x + fx + fw]
    if live.size == 0 or live.shape[0] < 4 or live.shape[1] < 4:
        return "PRESENT", 1.0, 0.0, False

    used_dnn = False
    sim_p = sim_e = None
    if tpl.get("embed_present") is not None:
        live_vec = dnn_embed(live)
        if live_vec is not None:
            sim_p = float(np.dot(tpl["embed_present"], live_vec))
            sim_e = (
                float(np.dot(tpl["embed_empty"], live_vec))
                if tpl.get("embed_empty") is not None
                else 0.0
            )
            used_dnn = True

    if sim_p is None:  # model unavailable — classical chroma fallback
        sim_p = classical_similarity(tpl.get("hist_present"), live)
        sim_e = classical_similarity(tpl.get("hist_empty"), live)
        if sim_p is None:
            return "PRESENT", 1.0, 0.0, False
        if sim_e is None:
            sim_e = 0.0

    # Hysteresis: use slightly higher threshold to flip out of ABSENT to prevent noise
    # oscillation, but not so high that nudged items can't recover. 0.82 allows recovery
    # when the item is repositioned while still blocking frame-to-frame jitter at 0.75-0.80.
    present_threshold = 0.82 if prev_state == "ABSENT" else SIM_PRESENT

    # Fix 3A: "looks like the item" is not enough on its own — the item's texture
    # must also still be there. Measured on the whole box (inset), the same region
    # the baseline texture was measured on.
    edge_ratio = None
    if (
        TEXTURE_GATE_ENABLED
        and tpl.get("edge_ref", 0.0) >= TEXTURE_MIN_EDGE
        and texture_gate_applies(label)
    ):
        box = frame_bgr[y : y + h, x : x + w]
        edge_ratio = _edge_density(_inset(box)) / tpl["edge_ref"]
    _edge_ratio[label] = edge_ratio
    texture_ok = edge_ratio is None or edge_ratio >= TEXTURE_PRESENT_MIN

    # Brightness check (see CONTRAST_GATE_ENABLED): a dark item must stay dark
    # against its surroundings to count as PRESENT.
    contrast_ok = True
    c_ref = tpl.get("contrast_ref")
    if CONTRAST_GATE_ENABLED and c_ref and abs(np.log(c_ref)) >= CONTRAST_MIN_DIFF:
        c_live = roi_contrast(frame_bgr, roi, tpl["footprint"])
        if c_live:
            shift = abs(np.log(c_live / c_ref))
            _contrast_ratio[label] = c_live / c_ref
            contrast_ok = shift <= CONTRAST_KEEP * abs(np.log(c_ref))

    # This is a two-hypothesis test, so absence must be *won*, not merely reached.
    # Requiring sim_empty > sim_present is what separates "the surface is showing"
    # from "something I cannot identify is in the way":
    #
    #   item present   here 1.00  gone 0.00   -> here wins        -> PRESENT
    #   item removed   here 0.50  gone 0.80   -> gone wins        -> ABSENT
    #   hand holding   here 0.77  gone 0.60   -> neither wins     -> OCCLUDED
    #
    # Without the comparison the last row fell through to ABSENT purely because
    # gone cleared an absolute floor, and a hand resting on the mouse raised an
    # alarm — the exact failure BUGS.md §3.3 exists to prevent.
    # SIM_EMPTY now acts only as a floor beneath that comparison.
    if sim_p >= present_threshold and texture_ok and contrast_ok:
        state = "PRESENT"
    elif sim_e >= SIM_EMPTY and sim_e > sim_p:
        state = "ABSENT"
    else:
        state = "OCCLUDED"
    return state, sim_p, sim_e, used_dnn


# ── CALIBRATION RESOLUTION GUARD ─────────────────────────────────────────
# ROI boxes are raw pixel coordinates on the baseline image they were drawn
# over. They only mean anything on a live frame of that exact size. The old
# behaviour on a mismatch was to stretch the baseline photo to the live size and
# carry on: the boxes were never moved and the presence templates were never
# rebuilt, so every ROI silently compared the wrong patch of desk. Measured
# case: the Tapo delivering 1920x1080 against 2304x1296 baselines shifts a box
# at x=700 by ~117 px — a different object.
#
# Stretching is not attempted here, on purpose: a different resolution can also
# mean a different crop or field of view (sub-stream, camera re-mounted), and
# nothing on this side can prove the scene still lines up. The detector instead
# holds — no PRESENT/MISSING verdicts, no timers advancing — until someone
# recaptures the baseline and redraws the boxes, which re-establishes alignment
# by construction.
#
# save_rois.php stamps every ROI with frame_w/frame_h (the size
# of the image the boxes were drawn on). Files from before that stamp are
# "legacy": accepted only when the baseline matches the live frame AND every box
# fits inside it, and reported as legacy in the metrics so it is never mistaken
# for a verified calibration.


def roi_recorded_size(rois):
    """Size the ROI boxes were drawn at: (w, h), "legacy" if no ROI records it,
    or None when the file is inconsistent (partly stamped, or mixed sizes)."""
    if not rois:
        return "legacy"
    sizes = {(r.get("frame_w"), r.get("frame_h")) for r in rois}
    if sizes == {(None, None)}:
        return "legacy"
    if len(sizes) != 1:
        return None
    w, h = next(iter(sizes))
    try:
        return (int(w), int(h))
    except (TypeError, ValueError):
        return None


def roi_in_frame(roi, frame_w, frame_h):
    """True only if the whole box lies inside the frame. A partly-outside box
    yields a truncated crop (and numpy wraps negative indices to the far edge),
    so any measurement taken from it would be meaningless."""
    try:
        x, y, w, h = int(roi["x"]), int(roi["y"]), int(roi["w"]), int(roi["h"])
    except (KeyError, TypeError, ValueError):
        return False
    return (
        w > 0 and h > 0 and x >= 0 and y >= 0 and x + w <= frame_w and y + h <= frame_h
    )


def check_calibration(live_w, live_h):
    """Can this frame be judged against the loaded baseline and ROIs?

    Returns (trusted, reason, roi_res, bad_labels). bad_labels are ROIs to skip
    individually when the rest of the calibration is trustworthy.
    """
    ref_h, ref_w = ref_bgr.shape[:2]
    rec = roi_recorded_size(roi_list)
    roi_res = (
        "legacy"
        if rec == "legacy"
        else "inconsistent" if rec is None else f"{rec[0]}x{rec[1]}"
    )
    if (live_w, live_h) != (ref_w, ref_h):
        return (
            False,
            f"Live frame {live_w}x{live_h} does not match baseline {ref_w}x{ref_h}",
            roi_res,
            set(),
        )
    if rec is None:
        return False, "ROI file has inconsistent resolution records", roi_res, set()
    if rec != "legacy" and rec != (ref_w, ref_h):
        return (
            False,
            f"ROIs were drawn on a {rec[0]}x{rec[1]} image, baseline is {ref_w}x{ref_h}",
            roi_res,
            set(),
        )
    bad = {r["label"] for r in roi_list if not roi_in_frame(r, ref_w, ref_h)}
    if bad and rec == "legacy":
        # An unstamped file with boxes past the edge is direct evidence it was
        # drawn at another resolution, so none of its boxes can be trusted.
        return (
            False,
            f"{len(bad)} ROI(s) fall outside the {ref_w}x{ref_h} frame - "
            f"ROI file was probably drawn at another resolution",
            roi_res,
            bad,
        )
    return True, "", roi_res, bad


def ring_foreground(fg_mask, roi):
    """Fraction of the ring around an ROI that differs from the slow background.

    The ring is the ROI box expanded by max(RING_MIN_PX, RING_MARGIN_FRAC x its
    shorter side), clipped to the frame, minus the box itself. Computed from two
    rectangle counts, so it costs nothing measurable per frame.
    """
    H, W = fg_mask.shape[:2]
    x, y, w, h = int(roi["x"]), int(roi["y"]), int(roi["w"]), int(roi["h"])
    m = max(RING_MIN_PX, int(RING_MARGIN_FRAC * min(w, h)))
    ox0, oy0 = max(0, x - m), max(0, y - m)
    ox1, oy1 = min(W, x + w + m), min(H, y + h + m)
    outer = cv2.countNonZero(fg_mask[oy0:oy1, ox0:ox1])
    inner = cv2.countNonZero(fg_mask[y : y + h, x : x + w])
    ring_area = (ox1 - ox0) * (oy1 - oy0) - w * h
    return (outer - inner) / ring_area if ring_area > 0 else 0.0


def _inset(crop, px=2):
    """Trim a thin border so edges of the box itself never count as texture."""
    h, w = crop.shape[:2]
    return crop[px : h - px, px : w - px] if h > 2 * px + 4 and w > 2 * px + 4 else crop


def _edge_density(bgr_crop):
    """Fraction of pixels on a Canny edge — a plain measure of visible texture
    (keys on a keyboard, terminals on a power supply). Bare desk and clothing
    score low. Fix 3A."""
    if bgr_crop is None or bgr_crop.size == 0:
        return 0.0
    gray = cv2.cvtColor(bgr_crop, cv2.COLOR_BGR2GRAY)
    return float((cv2.Canny(gray, 40, 120) > 0).mean())


def calibrate_roi_baselines(ref_image_bgr, rois):
    """Build both templates for every ROI. Runs at startup and on every reload.

    Cost is a handful of inpaints and DNN passes, paid once per calibration —
    nothing here runs per frame.
    """
    roi_templates.clear()
    if ref_image_bgr is None or not rois:
        return

    ref_h, ref_w = ref_image_bgr.shape[:2]
    for r in rois:
        label = r["label"]
        if not roi_in_frame(r, ref_w, ref_h):
            print(
                f"[SPOT-IT][CALIB][WARN] '{label}' lies outside the {ref_w}x{ref_h} "
                f"baseline — not calibrated. Redraw this ROI."
            )
            continue
        x, y, w, h = r["x"], r["y"], r["w"], r["h"]
        ref_crop = ref_image_bgr[y : y + h, x : x + w]
        if ref_crop.size == 0 or w < 10 or h < 10:
            print(f"[SPOT-IT][CALIB][WARN] '{label}' ROI is too small to monitor.")
            continue

        empty_full = _inpaint_item_away(ref_image_bgr, (x, y, w, h))
        if empty_full is None:
            print(f"[SPOT-IT][CALIB][WARN] '{label}' inpainting failed; skipping.")
            continue
        empty_crop = empty_full[y : y + h, x : x + w]

        footprint, frac = _item_footprint(ref_crop, empty_crop)
        if footprint is None:
            # Nothing distinguishes the ROI from its own surroundings, which
            # means the baseline was captured with the item already absent, or
            # the item is invisible at this camera distance.
            print(
                f"[SPOT-IT][CALIB][WARN] '{label}' — no item found inside this ROI. "
                f"Re-capture the baseline with the item in place, or redraw the box."
            )
            continue
        if frac < FOOTPRINT_MIN_FRAC:
            print(
                f"[SPOT-IT][CALIB][WARN] '{label}' fills only {frac:.1%} of its box. "
                f"Redraw the ROI tighter around the item — detection will be weak."
            )

        fx, fy, fw, fh = footprint
        sub_ref = ref_crop[fy : fy + fh, fx : fx + fw]
        sub_empty = empty_crop[fy : fy + fh, fx : fx + fw]

        tpl = roi_templates[label] = {
            "footprint": footprint,
            "frac": frac,
            "embed_present": dnn_embed(sub_ref),
            "embed_empty": dnn_embed(sub_empty),
            "hist_present": _chroma_hist(sub_ref),
            "hist_empty": _chroma_hist(sub_empty),
            # Fix 3A: how textured the item looks in the baseline.
            "edge_ref": _edge_density(_inset(ref_crop)),
            # Brightness check: how dark/bright the item is against its surroundings.
            "contrast_ref": roi_contrast(ref_image_bgr, r, footprint),
            # Lighting hold: brightness of the desk around the box at calibration.
            "band_ref": _band_brightness(
                cv2.cvtColor(ref_image_bgr, cv2.COLOR_BGR2GRAY), r["x"], r["y"], r["w"], r["h"]
            ),
            # Fix 3B: how alike "item here" and "item gone" already are.
            "separability": None,
            "low_vis": False,
        }
        if tpl["embed_present"] is not None and tpl["embed_empty"] is not None:
            tpl["separability"] = float(
                np.dot(tpl["embed_present"], tpl["embed_empty"])
            )
            tpl["low_vis"] = (
                LOW_VIS_ENABLED and tpl["separability"] >= LOW_VIS_SEPARABILITY
            )
            c_ref = tpl["contrast_ref"]
            if (
                tpl["low_vis"]
                and LOW_VIS_RESCUE_ENABLED
                and CONTRAST_GATE_ENABLED
                and c_ref
                and abs(np.log(c_ref)) >= LOW_VIS_CONTRAST_RESCUE
            ):
                tpl["low_vis"] = False
                tpl["low_vis_rescued"] = True

        mode = "DNN" if tpl["embed_present"] is not None else "classical"
        sep = "n/a" if tpl["separability"] is None else f"{tpl['separability']:.2f}"
        print(
            f"[SPOT-IT][CALIB] '{label}': item footprint {fw}x{fh}px "
            f"({frac:.0%} of box) | {mode} templates ready | here/gone similarity {sep} "
            f"| texture {tpl['edge_ref']:.2f}"
            f" | contrast {('n/a' if tpl['contrast_ref'] is None else format(tpl['contrast_ref'], '.2f'))}"
        )
        if tpl.get("low_vis_rescued"):
            print(
                f"[SPOT-IT][CALIB] '{label}': 'item here' and 'item gone' look alike ({sep}), "
                f"but the item stands out in brightness (contrast {tpl['contrast_ref']:.2f}), "
                f"so it stays monitored through the brightness check."
            )
        if tpl["low_vis"]:
            print(
                f"[SPOT-IT][CALIB][WARN] '{label}' is LOW VISIBILITY: 'item here' and 'item gone' "
                f"look alike at this size/distance ({sep}). It will be shown grey and will "
                f"never raise an alert. A closer or better-angled view is the real fix."
            )


_metrics_header_written = False
_metrics_last = {}  # label -> last_state (for state-transition detection)
_ab_events_header = False


def ab_log_event(label, state, elapsed_sec):
    """Append one row per state change to photos/ab_events_gatekeeper.csv.

    Deliberately a separate, tiny file from detection_metrics.csv: this one is
    keyed by clip name so a scoring run produces a table you can read straight
    across against the classical arm's file, with no filtering by timestamp.
    """
    global _ab_events_header
    if not AB_REPLAY:
        return
    try:
        if not _ab_events_header:
            _ab_events_header = True
            if not os.path.exists(AB_EVENTS_CSV) or os.path.getsize(AB_EVENTS_CSV) == 0:
                with open(AB_EVENTS_CSV, "w", encoding="utf-8") as f:
                    f.write("clip,arm,label,state,clip_time_sec\n")
        with open(AB_EVENTS_CSV, "a", encoding="utf-8") as f:
            # Label the row with the pipeline that actually produced it — the
            # classical arm can now run inside this process too, and an event
            # file that says "gatekeeper" for a classical verdict is worse than
            # no file at all.
            f.write(f"{AB_CLIP},{PIPELINE_MODE},{label},{state},{elapsed_sec:.2f}\n")
        print(f"    [A/B] t={elapsed_sec:6.2f}s  {label:<14} -> {state}")
    except Exception:
        pass  # instrumentation must never break detection


def ab_print_summary():
    """Print the duty-cycle figures. Registered with atexit so a Ctrl-C or a
    clip reaching EOF still produces the numbers — losing a 30-minute session's
    measurement to an ungraceful exit would be maddening."""
    r = AB_STATS["roi_frames"]
    if r == 0:
        return
    calls = AB_STATS["dnn_calls"]
    secs = AB_STATS["dnn_seconds"]
    print("\n" + "=" * 68)
    print("  ML DUTY CYCLE  (evidence that the ML stage is secondary)")
    print("=" * 68)
    print(
        f"  Active pipeline                       : "
        f"{'CLASSICAL ONLY (no ML)' if PIPELINE_MODE == 'classical' else 'MOBILENETV2 GATEKEEPER'}"
    )
    print(f"  ROI-frames handled by classical stage : {r:,} (100.0%)")
    print(
        f"  ...flagged as changed (ML eligible)    : {AB_STATS['dnn_eligible']:,} "
        f"({AB_STATS['dnn_eligible'] / r:.2%})"
    )
    print(f"  MobileNetV2 forward passes            : {calls:,} ({calls / r:.2%})")
    if calls:
        print(f"  Mean latency per forward pass         : {secs / calls * 1000:.1f} ms")
        print(f"  Total time inside the network         : {secs:.2f} s")
    print("=" * 68 + "\n")


atexit.register(ab_print_summary)


def log_roi_metrics(
    label,
    change_pct,
    sim_present,
    sim_empty,
    used_dnn,
    state,
    t_absent,
    t_present,
    scene_motion,
):
    """Append one row per ROI per frame to photos/detection_metrics.csv.

    Three jobs at once: it turns threshold tuning into reading a distribution
    instead of guessing, it produces the TP/FP/FN/TN evidence Chapter 4 needs,
    and it is the measurement substrate for the A/B run against
    main_classical_only.py (CLAUDE.md §3c).
    """
    global _metrics_header_written
    try:
        # Only log on state transitions. Steady-state rows are noise for Chapter 4 analysis
        # and create massive CSV files during long test runs. State transitions are what
        # matter: they mark the evidence for TP/FP/FN/TN classification.
        prev_state = _metrics_last.get(label)
        test_mode = os.environ.get("SPOTIT_TEST_REPLACEMENT", "").strip().lower() in (
            "1",
            "true",
            "yes",
        )
        now_ts = time.time()
        state_changed = state != prev_state

        if not state_changed:
            if not test_mode:
                return
            if now_ts - _metrics_last_write.get(label, 0.0) < 1.0:
                return

        _metrics_last[label] = state
        _metrics_last_write[label] = now_ts

        # Same transition, second consumer: the A/B scoring log (replay only).
        if AB_REPLAY and state_changed:
            try:
                ab_log_event(label, state, cap.seq * cap.frame_dt)
            except Exception:
                pass

        if not _metrics_header_written:
            _metrics_header_written = True
            if not os.path.exists(METRICS_CSV) or os.path.getsize(METRICS_CSV) == 0:
                with open(METRICS_CSV, "w", encoding="utf-8") as mf:
                    mf.write(
                        "ts,room,label,change_pct,sim_present,sim_empty,used_dnn,"
                        "state,absent_time,present_time,scene_motion,"
                        "frame_w,frame_h,stream,roi_res,ring_fg,ring_guard,"
                        "edge_ratio,texture_gate,separability\n"
                    )
        with open(METRICS_CSV, "a", encoding="utf-8") as mf:
            mf.write(
                f"{datetime.now().isoformat(timespec='milliseconds')},{room_key()},{label},"
                f"{change_pct:.4f},{sim_present:.4f},{sim_empty:.4f},{int(used_dnn)},"
                f"{state},{t_absent:.2f},{t_present:.2f},{scene_motion:.4f},"
                f"{_frame_meta['w']},{_frame_meta['h']},{_frame_meta['stream']},"
                f"{_frame_meta['roi_res']},{_ring_fg.get(label, -1.0):.4f},"
                f"{int(RING_GUARD_ENABLED)},"
                f"{-1.0 if _edge_ratio.get(label) is None else _edge_ratio[label]:.4f},"
                f"{int(TEXTURE_GATE_ENABLED)},"
                f"{-1.0 if (roi_templates.get(label) or {}).get('separability') is None else roi_templates[label]['separability']:.4f}\n"
            )
    except Exception:
        pass  # instrumentation must never break detection


_last_console_log = {}
_last_console_state = {}
_last_console_changed = {}
_metrics_last_write = {}


def log_realtime_console(
    pipeline,
    label,
    state,
    change_pct,
    sim_present,
    sim_empty,
    used_dnn,
    changed,
    t_absent,
    t_present,
    elapsed_sec,
):
    """Outputs real-time console logging for item replacement / A/B verification tests.

    Prints difference mask ratio and MobileNetV2 similarity score at a clean, throttled rate
    (default: 0.5s if SPOTIT_TEST_REPLACEMENT=1, else 1.0s) and immediately on any state or change transition.
    """
    now_ts = time.time()
    interval = float(
        os.environ.get(
            "SPOTIT_LOG_INTERVAL",
            "0.5" if os.environ.get("SPOTIT_TEST_REPLACEMENT") else "1.0",
        )
    )

    prev_state = _last_console_state.get(label)
    prev_changed = _last_console_changed.get(label)

    is_first_eval = prev_state is None
    state_transition = prev_state is not None and state != prev_state
    change_transition = prev_changed is not None and changed != prev_changed
    time_elapsed = now_ts - _last_console_log.get(label, 0.0) >= interval

    if not (is_first_eval or state_transition or change_transition or time_elapsed):
        return

    _last_console_log[label] = now_ts
    _last_console_state[label] = state
    _last_console_changed[label] = changed

    tag = ""
    if state_transition:
        tag = f" [{prev_state} -> {state}]"
    elif change_transition:
        tag = f" [{'CHANGE >= 8%' if changed else 'SETTLED < 8%'}]"

    if pipeline == "classical":
        sim_desc = (
            f"TemplateMatch: {sim_present:.4f} | MobileNetV2: N/A (Classical Pipeline)"
        )
    else:
        if used_dnn:
            sim_desc = f"MobileNetV2 Sim: {sim_present:.4f} (empty: {sim_empty:.4f}) [DNN ACTIVE]"
        elif not changed:
            test_mode = os.environ.get(
                "SPOTIT_TEST_REPLACEMENT", ""
            ).strip().lower() in ("1", "true", "yes")
            if test_mode:
                sim_desc = f"MobileNetV2 Sim: {sim_present:.4f} (empty: {sim_empty:.4f}) [TEST EVAL]"
            else:
                sim_desc = f"MobileNetV2 Sim: {sim_present:.4f} (ML Idle, <8% diff)"
        else:
            sim_desc = f"MobileNetV2 Sim: {sim_present:.4f} (chroma fallback)"

    pipe_tag = "GATEKEEPER" if pipeline == "gatekeeper" else "CLASSICAL"
    diff_tag = ">= 8%" if changed else "< 8%"
    print(
        f"[{pipe_tag}] t={elapsed_sec:6.2f}s | ROI: {label:<10} | State: {state:<8} | "
        f"DiffMask: {change_pct:6.4f} ({change_pct*100:5.1f}%, {diff_tag}) | "
        f"{sim_desc} | Timers: abs={t_absent:.1f}s pres={t_present:.1f}s{tag}"
    )


# ═══════════════════════════════════════════════════════════════════════════
# REMOTE CONTROL PLANE  (only active when SPOTIT_DEPLOY=remote)
# ═══════════════════════════════════════════════════════════════════════════
# In a hosted deployment the web app cannot see this machine's disk and cannot
# open a connection to it, so everything below is detector-initiated:
#
#   poll  get_detector_config.php   -> mode, ROIs, baseline, pending commands
#   push  ingest_live_frame.php     -> the live view the dashboard displays
#   push  ingest_baseline.php       -> a fresh baseline, on command
#   push  detector_heartbeat.php    -> proof this service is still alive
#
# Every function here fails soft. A dropped network must degrade the dashboard,
# never stop detection — the last synced config stays on disk and remains valid.

_last_config_poll = 0.0
_last_heartbeat = 0.0
_last_live_push = 0.0
_remote_viewers_active = False
_last_config_version = None
_last_baseline_version = None
_remote_warned = False

# Most recent un-annotated frame, kept so a queued capture_baseline command can
# be served immediately rather than waiting for the next camera read. Populated
# by save_frames_atomic, which every code path already calls.
_last_clean_frame = None

# Rolling frame rate, reported in the heartbeat so the dashboard can show not
# just "alive" but "keeping up" — a detector crawling at 2 fps is a real problem
# that a binary online/offline badge would hide.
_fps_window = []
_fps_value = 0.0


def _record_frame_tick():
    global _fps_window, _fps_value
    now = time.time()
    _fps_window.append(now)
    if len(_fps_window) > 30:
        _fps_window = _fps_window[-30:]
    if len(_fps_window) >= 2:
        span = _fps_window[-1] - _fps_window[0]
        _fps_value = (len(_fps_window) - 1) / span if span > 0 else 0.0


def _remote_warn_once(msg):
    """Report a connectivity problem once, not on every failed poll."""
    global _remote_warned
    if not _remote_warned:
        _remote_warned = True
        print(f"[SPOT-IT][REMOTE] {msg}")


def sync_remote_config():
    """Fetch server config and materialise it into the local files.

    Deliberately does NOT introduce a second config path. It writes
    data/detection_mode.json / data/rois/{ROOM}.json / data/baselines/{ROOM}.jpg and then
    lets the existing mtime-driven reload logic downstream pick the changes up,
    so remote and local mode share one code path and cannot behave differently.

    Returns the list of pending commands (empty on any failure).
    """
    global _last_config_poll, _remote_viewers_active
    global _last_config_version, _last_baseline_version, _remote_warned

    now = time.time()
    if now - _last_config_poll < CONFIG_POLL_SEC:
        return []
    _last_config_poll = now

    try:
        resp = requests.get(
            CONFIG_URL, params={"api_key": API_KEY, "room_id": room_key()}, timeout=5
        )
        if resp.status_code != 200:
            _remote_warn_once(
                f"config poll returned HTTP {resp.status_code} — running on last known config."
            )
            return []
        cfg = resp.json()
    except Exception as e:
        _remote_warn_once(
            f"cannot reach {CONFIG_URL} ({e}) — running on last known config."
        )
        return []

    if not cfg.get("success"):
        return []

    if _remote_warned:
        _remote_warned = False
        print("[SPOT-IT][REMOTE] Reconnected to server.")

    _remote_viewers_active = bool(cfg.get("viewers_active"))

    # Only rewrite files when something actually changed — otherwise every poll
    # would bump mtimes and trigger a pointless full recalibration every 3s.
    version = cfg.get("config_version")
    if version and version != _last_config_version:
        _last_config_version = version
        try:
            with open("data/detection_mode.json", "w") as mf:
                json.dump(
                    {
                        "mode": cfg.get("mode", "testing"),
                        "tracking_mode": cfg.get("tracking_mode", "registered"),
                        "timer_mode": cfg.get("timer_mode", "testing_speed"),
                        "pipeline": cfg.get("pipeline", "gatekeeper"),
                        "room_id": cfg.get("room_id", ROOM_ID),
                        "reset_paused": False,
                        "reset_rois": False,
                        "updated_at": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
                    },
                    mf,
                    indent=2,
                )

            rois = cfg.get("rois")
            if isinstance(rois, list):
                roi_target = f"data/rois/{room_key()}.json"
                os.makedirs(os.path.dirname(roi_target), exist_ok=True)
                with open(roi_target, "w") as rf:
                    json.dump(rois, rf, indent=2)

            print(
                f"[SPOT-IT][REMOTE] Config synced (version {version}, "
                f"{cfg.get('roi_count', 0)} ROIs)."
            )
        except Exception as e:
            print(f"[SPOT-IT][REMOTE] Could not write synced config: {e}")

    # Baseline is fetched separately — it is large and changes rarely.
    b_version = cfg.get("baseline_version")
    b_url = cfg.get("baseline_url")
    if b_url and b_version and b_version != _last_baseline_version:
        if download_remote_baseline(b_url):
            _last_baseline_version = b_version

    return cfg.get("commands") or []


def download_remote_baseline(url):
    """Pull the server's baseline down to this machine.

    Writes both the file main.py calibrates against and the copy the ROI editor
    draws on, from identical bytes — if those two ever diverge, boxes drawn in
    the browser stop lining up with what detection actually compares.
    """
    try:
        resp = requests.get(url, timeout=15)
        if resp.status_code != 200 or len(resp.content) < 1000:
            print(
                f"[SPOT-IT][REMOTE] Baseline download failed (HTTP {resp.status_code})."
            )
            return False

        ref_target = (
            f"data/baselines/{room_key()}.jpg"
        )
        os.makedirs("data/baselines", exist_ok=True)
        tmp = ref_target + ".tmp"
        with open(tmp, "wb") as f:
            f.write(resp.content)
        os.replace(tmp, ref_target)

        copy_target = os.path.join(SNAPSHOT_DIR, f"{room_key()}_baseline.jpg")
        try:
            with open(copy_target, "wb") as f:
                f.write(resp.content)
        except Exception:
            pass  # editor copy is a convenience; the ref image is what matters

        print(
            f"[SPOT-IT][REMOTE] Baseline updated from server ({len(resp.content)} bytes)."
        )
        return True
    except Exception as e:
        print(f"[SPOT-IT][REMOTE] Baseline download error: {e}")
        return False


def push_live_frame(output_frame, clean_frame):
    """Upload the annotated frame so the hosted dashboard has something to show.

    Rate-limited by whether anyone is actually watching. This is the difference
    between roughly 5 GB and 0.3 GB of upload per room per day, and almost all of
    that traffic would otherwise be sent to an empty room.
    """
    global _last_live_push, _remote_viewers_active

    if AB_REPLAY:
        return

    now = time.time()
    interval = LIVE_FRAME_ACTIVE_SEC if _remote_viewers_active else LIVE_FRAME_IDLE_SEC
    if now - _last_live_push < interval:
        return
    _last_live_push = now

    try:
        frame = output_frame
        h, w = frame.shape[:2]
        if w > LIVE_FRAME_MAX_WIDTH:
            scale = LIVE_FRAME_MAX_WIDTH / float(w)
            frame = cv2.resize(frame, (LIVE_FRAME_MAX_WIDTH, int(h * scale)))

        ok, buf = cv2.imencode(
            ".jpg", frame, [int(cv2.IMWRITE_JPEG_QUALITY), LIVE_FRAME_QUALITY]
        )
        if not ok:
            return

        files = {"frame": ("live.jpg", buf.tobytes(), "image/jpeg")}

        # The clean frame is what Capture Baseline and the ROI editor want — a
        # baseline with ROI boxes burned into it would corrupt every future
        # comparison. Sent at the idle rate only; it is not needed per-frame.
        if clean_frame is not None and not _remote_viewers_active:
            c = clean_frame
            if c.shape[1] > LIVE_FRAME_MAX_WIDTH:
                s = LIVE_FRAME_MAX_WIDTH / float(c.shape[1])
                c = cv2.resize(c, (LIVE_FRAME_MAX_WIDTH, int(c.shape[0] * s)))
            ok_c, buf_c = cv2.imencode(".jpg", c, [int(cv2.IMWRITE_JPEG_QUALITY), 85])
            if ok_c:
                files["clean"] = ("clean.jpg", buf_c.tobytes(), "image/jpeg")

        resp = requests.post(
            LIVE_FRAME_URL,
            data={"api_key": API_KEY, "room_id": room_key()},
            files=files,
            timeout=5,
        )
        if resp.status_code == 200:
            try:
                _remote_viewers_active = bool(resp.json().get("viewers_active"))
            except Exception:
                pass
    except Exception:
        pass  # the live view is cosmetic; never let it interrupt detection


def send_heartbeat(fps=None, camera_state="unknown", frame_age=None, force=False):
    """Report liveness so the dashboard can show an offline badge.

    Once this runs as an unattended service there is no terminal to glance at.
    Without a heartbeat a crashed detector looks exactly like a quiet room — all
    green, no alerts — which is the most dangerous way for a security system to
    fail.

    Sent in BOTH deploy modes (it used to be remote-only, so on XAMPP the
    dashboard always said DETECTOR OFFLINE). `frame_age` is the seconds since
    the last NEW camera frame, so the server can tell a frozen picture from a
    live one. `force` sends immediately — used when the camera state changes,
    so CAMERA OFFLINE appears within seconds, not after the next 10 s tick.
    Posted from a short-lived thread: a slow or stopped web server must never
    stall the detection loop.
    """
    global _last_heartbeat
    if AB_REPLAY:
        return
    now = time.time()
    if not force and now - _last_heartbeat < HEARTBEAT_SEC:
        return
    _last_heartbeat = now
    payload = {
        "api_key": API_KEY,
        "room_id": room_key(),
        "fps": f"{fps:.1f}" if fps else "",
        "camera": camera_state,
        "frame_age": f"{frame_age:.1f}" if frame_age is not None else "",
        "deploy": DEPLOY_MODE,
        "roi_count": len(roi_list),
        "missing_count": count_missing_items(),
        "lighting": "off" if LIGHTS_OFF else "ok",
    }

    def _post():
        try:
            requests.post(HEARTBEAT_URL, data=payload, timeout=5)
        except Exception:
            pass

    threading.Thread(target=_post, daemon=True).start()


_camera_state_now = ("unknown", None)  # (state, frame_age) — refreshed every loop


def current_camera_status():
    """'no_camera' when no stream is assigned, else the VideoStream's own view."""
    if cap is None or CURRENT_RTSP_URL is None:
        return "no_camera", None
    return cap.camera_status()


def upload_baseline_capture(clean_frame):
    """Execute a queued `capture_baseline` command.

    Capture Baseline used to run server-side via ffmpeg. That cannot work once
    hosted: rtsp://192.168.x.x only exists inside the lab. So the flow inverts —
    the dashboard queues a request, and this machine, the only one that can see
    the camera, grabs the frame and posts it back.
    """
    if clean_frame is None:
        print(
            "[SPOT-IT][REMOTE] capture_baseline requested but no clean frame available yet."
        )
        return False
    try:
        ok, buf = cv2.imencode(".jpg", clean_frame, [int(cv2.IMWRITE_JPEG_QUALITY), 92])
        if not ok:
            return False
        resp = requests.post(
            BASELINE_URL,
            data={"api_key": API_KEY, "room_id": room_key()},
            files={"baseline": ("baseline.jpg", buf.tobytes(), "image/jpeg")},
            timeout=20,
        )
        if resp.status_code == 200 and resp.json().get("success"):
            print("[SPOT-IT][REMOTE] Fresh baseline captured and uploaded.")
            return True
        print(f"[SPOT-IT][REMOTE] Baseline upload rejected: HTTP {resp.status_code}")
    except Exception as e:
        print(f"[SPOT-IT][REMOTE] Baseline upload error: {e}")
    return False


def apply_remote_commands(commands, clean_frame):
    """Carry out instructions left by the dashboard.

    reset_paused / clear_alerts are written into detection_mode.json rather than
    handled here, so the existing in-loop handlers stay the single implementation
    of what those actually mean.
    """
    if not commands:
        return
    for cmd in commands:
        print(f"[SPOT-IT][REMOTE] Command received: {cmd}")
        if cmd == "capture_baseline":
            upload_baseline_capture(clean_frame)
        elif cmd in ("reset_paused", "clear_alerts", "reload_rois"):
            try:
                data = {}
                if os.path.exists("data/detection_mode.json"):
                    with open("data/detection_mode.json", "r") as mf:
                        data = json.load(mf) or {}
                if cmd == "reload_rois":
                    data["reset_rois"] = True
                else:
                    data[cmd] = True
                data["updated_at"] = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
                with open("data/detection_mode.json", "w") as mf:
                    json.dump(data, mf, indent=2)
            except Exception as e:
                print(f"[SPOT-IT][REMOTE] Could not apply '{cmd}': {e}")


def _stamp_stale_banner(output_frame):
    """WEB-07: burn the camera state into the ANNOTATED frame when it is not live,
    so even a screenshot of a frozen picture says so. The clean frame (used for
    baseline capture) is never touched."""
    state, age = _camera_state_now
    if state not in ("offline", "reconnecting") or output_frame is None or age is None:
        return output_frame
    out = output_frame.copy()
    h, w = out.shape[:2]
    last = time.strftime("%H:%M:%S", time.localtime(time.time() - age))
    text = (
        f"{'RECONNECTING TO CAMERA' if state == 'reconnecting' else 'CAMERA OFFLINE'}"
        f" - NOT LIVE - last new frame {last} ({age:.0f}s ago)"
    )
    cv2.rectangle(out, (0, h - 34), (w, h), (0, 0, 0), -1)
    cv2.putText(
        out, text, (10, h - 11), cv2.FONT_HERSHEY_SIMPLEX, 0.55, (0, 80, 255), 2
    )
    return out


def save_frames_atomic(output_frame, clean_frame):
    output_frame = _stamp_stale_banner(output_frame)
    try:
        live_path = os.path.join(SNAPSHOT_DIR, f"live_{room_key()}.jpg")
        live_tmp = os.path.join(SNAPSHOT_DIR, f"live_{room_key()}_tmp.jpg")
        clean_path = os.path.join(SNAPSHOT_DIR, f"clean_{room_key()}.jpg")
        clean_tmp = os.path.join(SNAPSHOT_DIR, f"clean_{room_key()}_tmp.jpg")

        res_live, buf_live = cv2.imencode(
            ".jpg", output_frame, [int(cv2.IMWRITE_JPEG_QUALITY), 85]
        )
        if res_live:
            with open(live_tmp, "wb") as f:
                f.write(buf_live.tobytes())
            os.replace(live_tmp, live_path)

        res_clean, buf_clean = cv2.imencode(
            ".jpg", clean_frame, [int(cv2.IMWRITE_JPEG_QUALITY), 85]
        )
        if res_clean:
            with open(clean_tmp, "wb") as f:
                f.write(buf_clean.tobytes())
            os.replace(clean_tmp, clean_path)
    except Exception:
        pass

    # Single hook point for the remote path. Every branch of the main loop calls
    # this function, so pushing from here guarantees the hosted dashboard sees
    # the same frames the local one does — including the paused, standby and
    # flood-gate screens, which is exactly when an operator most wants to look.
    global _last_clean_frame
    _last_clean_frame = clean_frame
    _record_frame_tick()
    if IS_REMOTE:
        push_live_frame(output_frame, clean_frame)


def save_snapshot(frame, label, suffix="snapshot_A"):
    filename = f"{label}_{suffix}.jpg"
    filepath = os.path.join(SNAPSHOT_DIR, filename)
    cv2.imwrite(filepath, frame)
    return filepath


def count_missing_items():
    """Count how many ROIs are currently confirmed missing (consistency met)."""
    return sum(
        1
        for label in consistency_count
        if consistency_count[label] >= CONSISTENCY_FRAMES
    )


def get_roi_tier(roi):
    """Determine ROI tier based on label keywords (fallback if not in json).
    Handles both numeric (1) and string ('tier1') formats saved by the web editor.
    Falls back to keyword matching if 'tier' key is absent.
    """
    if "tier" in roi:
        t = roi["tier"]
        if isinstance(t, int):
            return t
        # Handle 'tier1', 'tier2', 'tier3', 'tier4' string formats
        if isinstance(t, str):
            t_lower = t.lower().replace("tier", "").strip()
            try:
                return int(t_lower)
            except ValueError:
                pass
    # Keyword fallback — Tier 1 = fixed lab equipment per thesis Table 3.2/3.3
    label = roi["label"].lower()
    fixed_keywords = [
        "monitor",
        "keyboard",
        "mouse",
        "pc",
        "laptop",
        "ups",
        "computer",
        "fan",
        "headphones",
        "mini_fan",
    ]
    if any(kw in label for kw in fixed_keywords):
        return 1
    return 2  # default to Tier 2 (personal/lost items)


def find_item_template_match(
    frame, ref_crop, roi, match_threshold=MATCH_SCORE_THRESHOLD
):
    """
    Progressively searches for the reference crop in wider zones of the frame:
    1.5x -> 2.0x -> full frame.
    Returns (found: bool, x: int, y: int, score: float)
    """
    h_f, w_f = frame.shape[:2]
    x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
    cx, cy = x + w // 2, y + h // 2

    scales = [1.5, 2.0, 0.0]  # 0.0 indicates full frame search

    for scale in scales:
        if scale > 0.0:
            sw = int(w * scale)
            sh = int(h * scale)
            sx = max(0, cx - sw // 2)
            sy = max(0, cy - sh // 2)
            if sx + sw > w_f:
                sw = w_f - sx
            if sy + sh > h_f:
                sh = h_f - sy
        else:
            sx, sy, sw, sh = 0, 0, w_f, h_f

        if sw < w or sh < h:
            continue

        search_area = frame[sy : sy + sh, sx : sx + sw]
        res = cv2.matchTemplate(search_area, ref_crop, cv2.TM_CCOEFF_NORMED)
        _, max_val, _, max_loc = cv2.minMaxLoc(res)

        if max_val >= match_threshold:
            found_x = sx + max_loc[0]
            found_y = sy + max_loc[1]
            return True, found_x, found_y, max_val

    return False, 0, 0, 0.0


def evaluate_roi_presence_classical(frame_bgr, roi):
    """Pre-ML baseline presence test — the control arm, running live.

    Ported verbatim from main_classical_only.py so the dashboard toggle shows
    the panel the *actual* baseline, not a paraphrase of it: fixed assets fall
    straight through on pixel change, everything else gets one expanding-zone
    template match against the reference crop.

    Returns the same 4-tuple as evaluate_roi_presence() so the caller does not
    care which pipeline produced it. sim_present carries the match score and
    sim_empty is always 0.0 — the baseline has no "item is gone" hypothesis at
    all, which is precisely the weakness the A/B run is designed to expose.
    OCCLUDED is never returned: the baseline cannot represent "I can't see",
    so a hand over an item reads as removal. That is the point, not a bug.
    """
    label = roi["label"]
    x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]

    # ── Tier 1 (fixed lab equipment): pixel change IS the verdict ─────────
    # The old system sent fixed assets straight to MISSING on any ROI change,
    # with no template rescue — that unforgiving behaviour is the classical
    # pipeline's defining characteristic and the source of its false alarms.
    #
    # It decided "is this a fixed asset?" by looking for words like "monitor" or
    # "laptop" IN THE LABEL TEXT. That silently fails for generically named
    # zones: `zone_1` matches no keyword, so every registered lab item fell
    # through to template matching, which then false-matched the bare desk at
    # ~0.60 against a 0.55 threshold and reported everything present forever.
    # The classical arm looked deceptively good because it was never actually
    # running the classical rule for these items.
    #
    # The tier is recorded in rois.json at registration, so read it instead of
    # inferring it from a string. Falls back to the old keyword sniff when a
    # legacy ROI has no tier field.
    tier = str(roi.get("tier", "")).lower()
    if tier in ("tier1", "1"):
        is_fixed = True
    elif tier:
        is_fixed = False
    else:
        fixed_keywords = [
            "monitor",
            "keyboard",
            "mouse",
            "pc",
            "laptop",
            "ups",
            "computer",
            "fan",
            "headphones",
            "mini_fan",
        ]
        is_fixed = any(kw in label.lower() for kw in fixed_keywords)

    if is_fixed:
        return "ABSENT", 0.0, 0.0, False

    if ref_bgr is None:
        return "ABSENT", 0.0, 0.0, False

    ref_crop = ref_bgr[y : y + h, x : x + w]
    if ref_crop.size == 0:
        return "ABSENT", 0.0, 0.0, False

    found, _fx, _fy, score = find_item_template_match(
        frame_bgr, ref_crop, roi, match_threshold=CLASSICAL_MATCH_THRESHOLD
    )
    return ("PRESENT" if found else "ABSENT"), float(score), 0.0, False


def post_to_api(label, snapshot_path):
    """
    POST detection event (Snapshot A) to ingest_detection.php.
    No scores are sent (2026-11-23): the server stores none (migration 16).
    """
    if AB_REPLAY:
        print(f"  → [A/B] event suppressed (replay mode): {label} MISSING")
        return None

    live_count = BASELINE_COUNT - count_missing_items()

    payload = {
        "api_key": API_KEY,
        "room_id": ROOM_ID,
        "object_type": label,
        "object_zone": label,
        "baseline_count": BASELINE_COUNT,
        "live_count": live_count,
    }
    camera_payload(payload)

    try:
        with open(snapshot_path, "rb") as img_file:
            files = {
                "snapshot": (os.path.basename(snapshot_path), img_file, "image/jpeg")
            }
            response = requests.post(API_URL, data=payload, files=files, timeout=5)

        if response.status_code == 200:
            result = response.json()
            if result.get("success"):
                detection_id = result.get("detection_id")
                print(
                    f"  -> API SUCCESS: detection_id={detection_id}, "
                    f"deviation={result.get('deviation')}, stage={result.get('stage')}"
                )
                return detection_id
            else:
                print(f"  -> API ERROR: {result.get('message')}")
        else:
            print(
                f"  -> API HTTP ERROR: {response.status_code} — {response.text[:200]}"
            )

    except requests.exceptions.RequestException as e:
        print(f"  -> API CONNECTION FAILED: {e}")
    return None


def post_snapshot_b(label, detection_id, snapshot_path_b):
    """
    POST Snapshot B (evidence of who touched/took the missing item)
    """
    if AB_REPLAY:
        return
    if not detection_id:
        print("[WARN] Cannot post Snapshot B: No active detection_id found.")
        return

    payload = {
        "api_key": API_KEY,
        "action": "snapshot_b",
        "detection_id": detection_id,
    }

    try:
        with open(snapshot_path_b, "rb") as img_file:
            files = {
                "snapshot": (os.path.basename(snapshot_path_b), img_file, "image/jpeg")
            }
            response = requests.post(API_URL, data=payload, files=files, timeout=5)

        if response.status_code == 200:
            result = response.json()
            if result.get("success"):
                print(f"  -> Snapshot B API SUCCESS for Detection #{detection_id}")
            else:
                print(f"  -> Snapshot B API ERROR: {result.get('message')}")
        else:
            print(f"  -> Snapshot B API HTTP ERROR: {response.status_code}")

    except requests.exceptions.RequestException as e:
        print(f"  -> Snapshot B API CONNECTION FAILED: {e}")


def post_lighting_event(off, shift):
    """Log lights off / back on for this camera (System Logs). Never blocks detection."""
    if AB_REPLAY:
        return
    payload = {
        "api_key": API_KEY,
        "action": "lighting",
        "room_id": ROOM_ID,
        "state": "off" if off else "on",
        "shift": f"{shift:.2f}",
    }
    camera_payload(payload)

    def _post():
        try:
            requests.post(API_URL, data=payload, timeout=5)
        except Exception:
            pass

    threading.Thread(target=_post, daemon=True).start()


def post_mass_deviation():
    """
    POST mass deviation event to pause room monitoring in the backend database.
    """
    if AB_REPLAY:
        return
    payload = {
        "api_key": API_KEY,
        "action": "mass_deviation",
        "room_id": ROOM_ID,
    }
    camera_payload(payload)

    try:
        response = requests.post(API_URL, data=payload, timeout=5)
        if response.status_code == 200:
            result = response.json()
            if result.get("success"):
                print(f"  -> Mass Deviation API SUCCESS: Room monitoring paused.")
            else:
                print(f"  -> Mass Deviation API ERROR: {result.get('message')}")
        else:
            print(f"  -> Mass Deviation API HTTP ERROR: {response.status_code}")
    except requests.exceptions.RequestException as e:
        print(f"  -> Mass Deviation API CONNECTION FAILED: {e}")


def post_item_recovered(label, frame=None):
    """
    POST item_recovered event to auto-resolve detection when item physically returns to ROI.
    With a frame (2026-11-26), the picture of the item back in its zone is sent
    along; the server keeps it as that event's Snapshot B ("item back").
    Detection itself is unchanged: this only adds the picture to the report.
    """
    if AB_REPLAY:
        print(f"  → [A/B] recovery suppressed (replay mode): {label} RECOVERED")
        return
    payload = {
        "api_key": API_KEY,
        "action": "item_recovered",
        "room_id": ROOM_ID,
        "object_zone": label,
    }
    camera_payload(payload)
    snap_path = None
    if frame is not None:
        try:
            snap_path = save_snapshot(frame, label, "recovered")
        except Exception as e:
            print(f"  -> Recovered snapshot not saved for '{label}': {e}")
            snap_path = None
    try:
        if snap_path and os.path.isfile(snap_path):
            with open(snap_path, "rb") as img_file:
                files = {"snapshot": (os.path.basename(snap_path), img_file, "image/jpeg")}
                response = requests.post(API_URL, data=payload, files=files, timeout=5)
        else:
            response = requests.post(API_URL, data=payload, timeout=5)
        if response.status_code == 200 and response.json().get("success"):
            print(f"  -> Item Recovered API SUCCESS for '{label}'" + (" (with recovered snapshot)" if snap_path else ""))
    except Exception as e:
        pass


# get_camera_rtsp_url() now lives earlier in the file, before the initial
# VideoStream connect (it must run before that, not after) — see the comment
# there for why.


# ── INITIALIZE RUNNING STATE FOR DYNAMIC ROOM MONITORING ──────────────────
current_running_room = ROOM_ID
# CURRENT_RTSP_URL was already resolved above, before the initial connect.

# Establish per-ROI occupancy baselines from the reference frame before the
# detection loop starts — every presence ratio is measured against these.
calibrate_roi_baselines(ref_bgr, roi_list)

# Calibration itself runs 2 forward passes per ROI. Those are a startup cost,
# not steady-state detection cost — counting them would overstate the duty cycle.
AB_STATS.update(
    {"roi_frames": 0, "dnn_eligible": 0, "dnn_calls": 0, "dnn_seconds": 0.0}
)

# Calibration-guard state (see check_calibration). bad_rois is read by the ROI
# loop and the dashboard state writer, so it must exist before the first frame.
bad_rois = set()
ring_bg = None  # slow background for the ring guard; reseeded on reload / hold
_ring_hold_announced = {}
_last_cal_reason = None
_legacy_warned = False
_bad_roi_warned = set()

# ── MAIN DETECTION LOOP ───────────────────────────────────────────────────
_loop_start_time = time.time()
while True:
    # ── CHECK FOR DYNAMIC ROOM SWITCH ─────────────────────────────────────
    if CLI_ROOM_ID is None and ROOM_ID != current_running_room:
        print(
            f"\n[SPOT-IT] Dynamic room switch detected! Swapped from '{current_running_room}' -> '{ROOM_ID}'"
        )
        current_running_room = ROOM_ID

        # 1. Update dynamic file paths
        ROI_FILE = f"data/rois/{room_key()}.json"
        REF_IMAGE = (
            f"data/baselines/{room_key()}.jpg"
        )

        # 2. Get the new RTSP URL
        new_rtsp_url = get_camera_rtsp_url(ROOM_ID)
        if new_rtsp_url != CURRENT_RTSP_URL:
            print(
                f"[SPOT-IT] Camera stream source updated for '{ROOM_ID}': "
                f"{re.sub(r'//([^:/@]+):[^@]*@', r'//\1:***@', new_rtsp_url) if new_rtsp_url else 'UNASSIGNED'}"
            )
            CURRENT_RTSP_URL = new_rtsp_url
            if cap is not None:
                cap.release()
                cap = None
            time.sleep(1)
            if CURRENT_RTSP_URL:
                cap = VideoStream(CURRENT_RTSP_URL).start()
                start_wait = time.time()
                while not cap.isOpened() and time.time() - start_wait < 5.0:
                    time.sleep(0.5)

        # 3. Force reload of ROIs and reference images on next frame
        last_rois_mtime = -1
        last_ref_mtime = -1

    # ── REMOTE CONTROL PLANE SYNC ─────────────────────────────────────────
    # Runs BEFORE the mtime checks below, deliberately: it writes the very files
    # those checks read, so a config change fetched now is picked up by the
    # existing reload logic in this same iteration. No-op in local mode.
    if IS_REMOTE:
        _pending_commands = sync_remote_config()
        if _pending_commands:
            apply_remote_commands(_pending_commands, _last_clean_frame)

    # ── HEARTBEAT (both deploy modes — WEB-07) ────────────────────────────
    _prev_camera_state = _camera_state_now[0]
    _camera_state_now = current_camera_status()
    if _camera_state_now[0] != _prev_camera_state:
        print(
            f"[SPOT-IT][CAMERA] state: {_prev_camera_state} -> {_camera_state_now[0]}"
        )
    send_heartbeat(
        fps=_fps_value,
        camera_state=_camera_state_now[0],
        frame_age=_camera_state_now[1],
        force=_camera_state_now[0] != _prev_camera_state,
    )

    # ── CHECK FOR CONFIG RECALIBRATION CHANGES ────────────────────────────
    current_rois_mtime = os.path.getmtime(ROI_FILE) if os.path.exists(ROI_FILE) else 0
    current_ref_mtime = os.path.getmtime(REF_IMAGE) if os.path.exists(REF_IMAGE) else 0

    # Check dynamic testing vs production mode toggle
    # In TESTING mode: flood gate only triggers at 100% (all items gone).
    # In PRODUCTION mode: flood gate triggers at >50% (realistic lab scenario).
    mode_file = "data/detection_mode.json"
    current_mode_mtime = os.path.getmtime(mode_file) if os.path.exists(mode_file) else 0
    if current_mode_mtime > last_mode_mtime:
        last_mode_mtime = current_mode_mtime
        try:
            with open(mode_file, "r") as mf:
                mode_data = json.load(mf)
                mode = mode_data.get("mode", "testing")
                IS_PRODUCTION_MODE = mode == "production"
                SANDBOX_TRACKING_MODE = mode_data.get("tracking_mode", "registered")
                TIMER_MODE = mode_data.get("timer_mode", "testing_speed")
                # Display-only category filter from Room Monitor (room_categories.php).
                _df = mode_data.get("display_filter") or {}
                _display_filter["room"] = str(_df.get("room_id", "")).upper()
                _display_filter["name"] = str(_df.get("name", "All"))
                _display_filter["keywords"] = [
                    str(k).lower()
                    for k in (_df.get("keywords") or [])
                    if str(k).strip()
                ]
                _lbl = _df.get("labels")
                _display_filter["labels"] = (
                    [str(l).lower() for l in _lbl]
                    if isinstance(_lbl, list) and str(_df.get("name", "All")) != "All"
                    else None
                )

                # Live pipeline switch. Ignored when SPOTIT_PIPELINE pinned the
                # value at launch, mirroring how CLI_ROOM_ID overrides room_id —
                # an A/B scoring run must not be re-routed by someone clicking
                # the dashboard mid-run.
                if not os.environ.get("SPOTIT_PIPELINE", "").strip():
                    new_pipeline = str(mode_data.get("pipeline", "gatekeeper")).lower()
                    if new_pipeline not in ("gatekeeper", "classical", "yolo"):
                        new_pipeline = "gatekeeper"
                    if new_pipeline != PIPELINE_MODE:
                        PIPELINE_MODE = new_pipeline
                        print(
                            f"[SPOT-IT] Detection pipeline switched -> "
                            f"{'CLASSICAL (no ML)' if PIPELINE_MODE == 'classical' else 'MOBILENETV2 GATEKEEPER'}"
                        )
                        # Presence history from the other pipeline is not
                        # comparable — carrying it over would let a verdict made
                        # by one pipeline confirm an event under the other.
                        for _r in roi_list:
                            absent_time[_r["label"]] = 0.0
                            present_time[_r["label"]] = 0.0
                            occluded_time[_r["label"]] = 0.0
                            roi_state[_r["label"]] = None
                # Only accept room_id from JSON if NOT launched with a CLI room argument
                if CLI_ROOM_ID is None:
                    new_room = mode_data.get("room_id", "DESK").upper()
                    if new_room != ROOM_ID:
                        ROOM_ID = new_room
                        ROI_FILE = (
                            f"data/rois/{room_key()}.json"
                        )
                        REF_IMAGE = (
                            f"data/baselines/{room_key()}.jpg"
                        )
                        last_rois_mtime = -1
                        last_ref_mtime = -1

                # Dynamic timer threshold selection
                STAGE1_THRESH = 1800.0 if TIMER_MODE == "production_speed" else 3.0
                STAGE2_THRESH = 3600.0 if TIMER_MODE == "production_speed" else 6.0

                # Unpause monitoring if reset signal is set (for this room — see _room_signal)
                _reset_act, _reset_clear = _room_signal(
                    mode_data, "reset",
                    mode_data.get("reset_paused", False) or mode_data.get("reset_rois", False),
                )
                if _reset_act:
                    print(
                        "[SPOT-IT] Recalibration / status reset signal received! Unpausing live monitoring..."
                    )
                    monitoring_paused = False
                    missing_timestamps.clear()
                    unreg_first_seen.clear()
                    stage2_triggered.clear()
                    item_occupied_crops.clear()
                    unreg_absence_count.clear()
                    for r in roi_list:
                        lbl = r["label"]
                        consistency_count[lbl] = 0
                        active_events[lbl] = False
                        shifted_locations[lbl] = None
                        snapshot_b_triggered[lbl] = False
                        active_detection_ids[lbl] = None

                    # Clear reset flags in detection_mode.json (not when pinned to a room:
                    # the other detectors may still need to see them)
                    try:
                        if not _reset_clear:
                            raise StopIteration
                        mode_data["reset_paused"] = False
                        mode_data["reset_rois"] = False
                        with open(mode_file, "w") as mf_out:
                            json.dump(mode_data, mf_out, indent=2)
                    except Exception:
                        pass

                # Dismiss active alerts (clear internal state)
                _clear_act, _clear_clear = _room_signal(
                    mode_data, "clear", mode_data.get("clear_alerts", False)
                )
                if _clear_act:
                    print(
                        "[SPOT-IT] Dismiss alerts signal received! Clearing active alerts..."
                    )
                    for r in roi_list:
                        lbl = r["label"]
                        absent_time[lbl] = 0
                        present_time[lbl] = 0
                        consistency_count[lbl] = 0
                        active_events[lbl] = False
                        active_detection_ids[lbl] = None
                    missing_timestamps.clear()
                    unreg_absence_count.clear()
                    try:
                        if not _clear_clear:
                            raise StopIteration
                        mode_data["clear_alerts"] = False
                        with open(mode_file, "w") as mf_out:
                            json.dump(mode_data, mf_out, indent=2)
                    except Exception:
                        pass

                if IS_PRODUCTION_MODE:
                    print(
                        f"[SPOT-IT] Production Mode active for Room '{ROOM_ID}' — Timer Speed: {TIMER_MODE} (S1:{STAGE1_THRESH}s / S2:{STAGE2_THRESH}s) | Dual Tracking Active"
                    )
                else:
                    tracking_label = (
                        "Registered Items"
                        if SANDBOX_TRACKING_MODE == "registered"
                        else "Unregistered/Left Items"
                    )
                    print(
                        f"[SPOT-IT] Testing Mode active for Room '{ROOM_ID}' — Timer Speed: {TIMER_MODE} (S1:{STAGE1_THRESH}s / S2:{STAGE2_THRESH}s) | Tracking: {tracking_label}"
                    )
        except Exception as me:
            print(f"[SPOT-IT][ERROR] Failed to load detection mode: {me}")

    if current_rois_mtime > last_rois_mtime or current_ref_mtime > last_ref_mtime:
        print(
            "[SPOT-IT] Config or reference frame change detected! Reloading parameters dynamically..."
        )
        time.sleep(1.0)  # Wait a second for any write operations to fully finish
        prev_frame_blur = None
        monitoring_paused = False
        missing_timestamps.clear()

        try:
            # 1. Reload ROIs
            with open(ROI_FILE, "r") as f:
                new_roi_list = json.load(f)

            # 2. Reload Reference Image
            new_ref_bgr = cv2.imread(REF_IMAGE)
            if new_ref_bgr is not None:
                roi_list = new_roi_list
                ref_bgr = new_ref_bgr
                ref_gray = cv2.cvtColor(ref_bgr, cv2.COLOR_BGR2GRAY)
                ref_blur = cv2.GaussianBlur(ref_gray, (21, 21), 0)
                TARGET_SIZE = (ref_bgr.shape[1], ref_bgr.shape[0])
            else:
                print(
                    "[SPOT-IT] Reference image cleared or deleted — resetting active ROIs to empty."
                )
                roi_list = []
                ref_bgr = None

            # Re-initialize state dictionaries for the new list
            for roi in roi_list:
                lbl = roi["label"]
                if lbl not in consistency_count:
                    consistency_count[lbl] = 0
                if lbl not in active_events:
                    active_events[lbl] = False
                if lbl not in active_detection_ids:
                    active_detection_ids[lbl] = None
                if lbl not in snapshot_b_triggered:
                    snapshot_b_triggered[lbl] = False
                if lbl not in clean_snapshot_saved:
                    clean_snapshot_saved[lbl] = False
                if lbl not in seq_completed:
                    seq_completed[lbl] = False
                if lbl not in last_seq_snapshot_time:
                    last_seq_snapshot_time[lbl] = 0
                if lbl not in ok_consistency_count:
                    ok_consistency_count[lbl] = 0
                if lbl not in prev_roi_gray:
                    prev_roi_gray[lbl] = None
                if lbl not in shifted_locations:
                    shifted_locations[lbl] = None
                if lbl not in registered_seq_count:
                    registered_seq_count[lbl] = 0
                if lbl not in absent_time:
                    absent_time[lbl] = 0.0
                if lbl not in present_time:
                    present_time[lbl] = 0.0
                if lbl not in occluded_time:
                    occluded_time[lbl] = 0.0
                if lbl not in absence_announced:
                    absence_announced[lbl] = False
                if lbl not in roi_state:
                    roi_state[lbl] = "PRESENT"
                if lbl not in prev_roi_gray_prev:
                    prev_roi_gray_prev[lbl] = None

            # Recompute per-ROI occupancy baselines against the new reference
            calibrate_roi_baselines(ref_bgr, roi_list)
            # New ROIs/baseline: re-evaluate the calibration guard from scratch.
            _last_cal_reason = None
            ring_bg = None
            _legacy_warned = False
            _bad_roi_warned.clear()

            BASELINE_COUNT = len(roi_list)
            last_rois_mtime = current_rois_mtime
            last_ref_mtime = current_ref_mtime
            # Reinitialize all per-label state for new/changed ROI set
            for roi in roi_list:
                lbl = roi["label"]
                if lbl not in registered_seq_count:
                    registered_seq_count[lbl] = 0
            print(
                f"[SPOT-IT] Dynamic reload state updated! Active ROIs: {len(roi_list)}"
            )
        except Exception as reload_err:
            print(f"[SPOT-IT][ERROR] Failed to reload config: {reload_err}")

    if CURRENT_RTSP_URL is None or cap is None:
        # Standby mode for unassigned room — write a clean status frame
        placeholder = np.zeros((540, 960, 3), dtype=np.uint8)
        cv2.putText(
            placeholder,
            f"STANDBY: NO CAMERA ASSIGNED TO '{ROOM_ID}'",
            (120, 260),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.75,
            (0, 165, 255),
            2,
        )
        cv2.putText(
            placeholder,
            "Go to Room Setup to assign a CCTV camera IP.",
            (170, 300),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.55,
            (200, 200, 200),
            1,
        )
        save_frames_atomic(placeholder, placeholder)
        time.sleep(1.0)
        continue

    ret, frame, frame_seq = cap.read_seq()

    if not ret or frame is None:
        # A finished clip is a normal end, not a dropped stream — without this
        # the loop would spin forever on the last frame at EOF.
        if AB_REPLAY and cap.finished:
            print(
                f"\n[SPOT-IT][A/B] Clip finished: {AB_CLIP} ({cap.seq} frames scored)"
            )
            break
        time.sleep(0.1)
        continue

    # Is this a genuinely new camera frame, or a re-read of the cached one?
    # Detection decisions are only advanced on new frames (see the wall-clock
    # timers in the ROI loop); rendering still happens every iteration so the
    # dashboard feed stays smooth.
    frame_is_new = frame_seq != last_processed_seq
    last_processed_seq = frame_seq

    if ROTATE_CAMERA:
        frame = cv2.rotate(frame, cv2.ROTATE_90_COUNTERCLOCKWISE)
    _raw_frame = frame  # full resolution, used for ROI suggestions
    frame = rescaleFrame(frame)
    handle_roi_suggestion_request(_raw_frame, frame)

    # ── CHECK REFERENCE FRAME IF MISSING / CLEARED ──────────────
    if ref_bgr is None:
        # Draw a warning overlay on the feed indicating no baseline is loaded
        output = frame.copy()
        cv2.putText(
            output,
            "NO BASELINE CAPTURED — calibration required.",
            (10, 30),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.55,
            (0, 165, 255),
            2,
        )
        for roi in roi_list:
            x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 165, 255), 1)
            cv2.putText(
                output,
                roi["label"],
                (x, y - 5),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (0, 165, 255),
                1,
            )
        save_frames_atomic(output, frame)
        if SHOW_GUI:
            cv2.imshow("S.P.O.T.-IT Live Detection", output)
            if cv2.waitKey(1) & 0xFF == ord("q"):
                break
        else:
            time.sleep(0.05)
        continue

    # ── CALIBRATION GUARD (see check_calibration) ─────────────────────────
    # Replaces the old "resize the reference to fit" step, which stretched the
    # baseline photo but left the ROI boxes and presence templates at the old
    # resolution — every verdict after that compared the wrong pixels.
    _live_h, _live_w = frame.shape[:2]
    cal_ok, cal_reason, _roi_res, bad_rois = check_calibration(_live_w, _live_h)
    _frame_meta.update(
        w=_live_w,
        h=_live_h,
        stream=getattr(cap, "stream_name", None) or "unknown",
        roi_res=_roi_res,
    )
    if cal_reason != _last_cal_reason:
        _last_cal_reason = cal_reason
        if cal_ok:
            print(
                "[SPOT-IT][CALIB] Calibration matches the live frame — monitoring resumed."
            )
        else:
            print(f"[SPOT-IT][CALIB][HOLD] RECALIBRATION REQUIRED: {cal_reason}")
    if cal_ok and _roi_res == "legacy" and roi_list and not _legacy_warned:
        _legacy_warned = True
        print(
            "[SPOT-IT][CALIB][WARN] This ROI file does not record the resolution it was "
            "drawn at. Accepted because the baseline matches the live frame and every box "
            "fits; re-save the ROIs in the editor to stamp it."
        )
    for _lbl in bad_rois if cal_ok else ():
        if _lbl not in _bad_roi_warned:
            _bad_roi_warned.add(_lbl)
            print(
                f"[SPOT-IT][CALIB][WARN] '{_lbl}' lies outside the frame — skipped. Redraw it."
            )

    if not cal_ok:
        # HOLD, exactly like an unstable scene: no verdicts, no timers advance,
        # and live_roi_state.json is NOT rewritten — the status endpoints treat
        # is_missing=false as "physically present" and would auto-resolve real
        # alerts. The clean frame IS still saved, so "Capture Baseline" in the
        # dashboard captures this resolution and clears the hold.
        last_tick_time = time.time()
        prev_frame_blur = None
        ring_bg = None
        for roi in roi_list:
            log_roi_metrics(
                roi["label"],
                0.0,
                0.0,
                0.0,
                False,
                "RECALIBRATE",
                absent_time.get(roi["label"], 0.0),
                present_time.get(roi["label"], 0.0),
                0.0,
            )
        output = frame.copy()
        cv2.rectangle(output, (0, 0), (_live_w, 64), (0, 0, 0), -1)
        cv2.putText(
            output,
            "RECALIBRATION REQUIRED - detection on hold",
            (10, 26),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.65,
            (255, 0, 255),
            2,
        )
        cv2.putText(
            output,
            cal_reason[:110],
            (10, 52),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.45,
            (255, 255, 255),
            1,
        )
        for roi in roi_list:
            x, y, w, h = int(roi["x"]), int(roi["y"]), int(roi["w"]), int(roi["h"])
            cv2.rectangle(output, (x, y), (x + w, y + h), (255, 0, 255), 1)
        save_frames_atomic(output, frame)
        if SHOW_GUI:
            cv2.imshow("S.P.O.T.-IT Live Detection", output)
            if cv2.waitKey(1) & 0xFF == ord("q"):
                break
        else:
            time.sleep(0.05)
        continue

    gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
    blur = cv2.GaussianBlur(gray, (21, 21), 0)

    full_diff = cv2.absdiff(ref_blur, blur)
    _, thresh = cv2.threshold(full_diff, THRESHOLD, 255, cv2.THRESH_BINARY)

    output = frame.copy()

    # ── CHECK MONITORING PAUSED ───────────────────────────────────────────
    if monitoring_paused:
        cv2.putText(
            output,
            "MASS DEVIATION DETECTED — paused. Recalibration required.",
            (10, 30),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.55,
            (0, 0, 255),
            2,
        )

        for roi in roi_list:
            x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 0, 255), 2)
            cv2.putText(
                output,
                f"LOCKED: {roi['label']}",
                (x, y - 5),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (0, 0, 255),
                1,
            )

        save_frames_atomic(output, frame)

        if SHOW_GUI:
            cv2.imshow("S.P.O.T.-IT Live Detection", output)
            if cv2.waitKey(1) & 0xFF == ord("q"):
                break
        else:
            time.sleep(0.03)  # Prevent CPU hogging
        continue

    # ── GATE 1: SCENE STABILITY ───────────────────────────────────────────
    stable, motion_pct = is_scene_stable(blur)

    if not stable:
        # HOLD, do not reset. Previously this zeroed every consistency counter,
        # which created a false-negative path: physically removing an item IS
        # motion, so the counter was wiped on exactly the frames that mattered
        # and an item taken during any activity could never be confirmed missing.
        # Freezing the accumulators is equally safe against false alarms (no
        # counter advances while we cannot see clearly) without that blind spot.
        last_tick_time = time.time()

        cv2.putText(
            output,
            f"SCENE UNSTABLE — holding ({motion_pct:.1%} motion)",
            (10, 30),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.55,
            (0, 165, 255),
            2,
        )

        for roi in roi_list:
            x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 165, 255), 2)
            cv2.putText(
                output,
                roi["label"],
                (x, y - 5),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (0, 165, 255),
                1,
            )

        save_frames_atomic(output, frame)

        if SHOW_GUI:
            cv2.imshow("S.P.O.T.-IT Live Detection", output)
            if cv2.waitKey(1) & 0xFF == ord("q"):
                break
        else:
            time.sleep(0.03)
        continue

    output = frame.copy()
    production_left_state = {}

    # ── UNREGISTERED / LEFT ITEMS MODE (Foreground Contour Tracking + ML Gate) ────────
    if SANDBOX_TRACKING_MODE == "unregistered" or IS_PRODUCTION_MODE:
        diff_unreg = cv2.absdiff(ref_blur, blur)
        _, thresh_unreg = cv2.threshold(
            diff_unreg, LEFT_DIFF_THRESHOLD, 255, cv2.THRESH_BINARY
        )
        kernel = cv2.getStructuringElement(cv2.MORPH_RECT, (9, 9))
        thresh_unreg = cv2.morphologyEx(thresh_unreg, cv2.MORPH_OPEN, kernel)
        thresh_unreg = cv2.morphologyEx(thresh_unreg, cv2.MORPH_DILATE, kernel)
        # Registered equipment is watched by the registered-ROI branch. Its
        # boxes (plus a margin) are removed here, so a removed or nudged
        # keyboard can never also be reported as an "unattended item".
        for _r in roi_list:
            _rx, _ry, _rw, _rh = int(_r["x"]), int(_r["y"]), int(_r["w"]), int(_r["h"])
            cv2.rectangle(
                thresh_unreg,
                (_rx - LEFT_ROI_MARGIN, _ry - LEFT_ROI_MARGIN),
                (_rx + _rw + LEFT_ROI_MARGIN, _ry + _rh + LEFT_ROI_MARGIN),
                0,
                -1,
            )

        contours, _ = cv2.findContours(
            thresh_unreg, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE
        )

        live_left_state = {}
        now_ts = _left_clock()
        current_seen_labels = set()

        # ── 1. Candidate blobs: area, border and objectness gates ──────────
        candidates = []
        for cnt in contours:
            area = cv2.contourArea(cnt)
            # Report blobs that were plausibly an item but fell under the area
            # gate — without this a too-small item is silently invisible.
            if LEFT_DEBUG_REJECTS and (LEFT_MIN_AREA * 0.4) <= area < LEFT_MIN_AREA:
                if now_ts - _left_reject_log_t >= 1.0:
                    _left_reject_log_t = now_ts
                    print(
                        f"[SPOT-IT][LEFT][reject] blob area {int(area)}px < "
                        f"LEFT_MIN_AREA {LEFT_MIN_AREA} — object too small or too "
                        f"far from camera."
                    )
            if area < LEFT_MIN_AREA:
                continue
            x, y, w, h = cv2.boundingRect(cnt)
            # Exclude camera edge border reflections
            if (
                y + h > TARGET_SIZE[1] - 15
                or y < 10
                or x < 10
                or x + w > TARGET_SIZE[0] - 10
            ):
                continue
            # Objectness: a real object, or a flat shadow / lighting change?
            # (validate_presence_classical — Laplacian variance + edge density.)
            crop = frame[y : y + h, x : x + w]
            is_real_obj, conf, meas = validate_presence_classical(
                crop, label="candidate"
            )
            if not is_real_obj:
                if LEFT_DEBUG_REJECTS and now_ts - _left_reject_log_t >= 1.0:
                    _left_reject_log_t = now_ts
                    if "laplacian" in meas:
                        failed = []
                        if not meas["ok_lap"]:
                            failed.append(
                                f"texture {meas['laplacian']:.0f} < {LEFT_MIN_LAPLACIAN:.0f}"
                            )
                        if not meas["ok_edge"]:
                            failed.append(
                                f"edges {meas['edge_density']:.3f} < {LEFT_MIN_EDGE_DENSITY:.3f}"
                            )
                        print(
                            f"[SPOT-IT][LEFT][reject] {w}x{h}px blob at ({x},{y}) "
                            f"failed objectness: {', '.join(failed)}."
                        )
                continue
            candidates.append((x, y, w, h, area, crop))

        # ── 2. People are not belongings ──────────────────────────────────
        # A person sitting or standing still is a large, textured, stationary
        # blob — exactly what the gates above accept — and would become an
        # "unattended item" once the timer ran out. Blobs mostly covered by a
        # YOLO "person" box are dropped. Without the YOLO model this filter is
        # off (and says so once), never silently assumed.
        if candidates and LEFT_PERSON_FILTER:
            people = _people_boxes(frame, now_ts)
            if people is not None:
                kept = []
                for c in candidates:
                    cx, cy, cw, ch = c[:4]
                    cover = max(
                        (overlap_frac(p, (cx, cy, cw, ch)) for p in people), default=0.0
                    )
                    if cover >= LEFT_PERSON_OVERLAP:
                        if LEFT_DEBUG_REJECTS and now_ts - _left_reject_log_t >= 1.0:
                            _left_reject_log_t = now_ts
                            print(
                                f"[SPOT-IT][LEFT][reject] {cw}x{ch}px blob at ({cx},{cy}) is a person ({cover:.0%} covered)."
                            )
                        continue
                    kept.append(c)
                candidates = kept

        # ── 3. Stable identities: match blobs to existing tracks by overlap ─
        # Labels used to be assigned by contour ORDER each frame, so object1 and
        # object2 could swap — and their timers with them — whenever the
        # contour list reordered. Tracks keep their id until the object has
        # been gone for LEFT_FORGET_SEC.
        pairs = sorted(
            (
                (_box_iou(c[:4], t["box"]), ci, tid)
                for ci, c in enumerate(candidates)
                for tid, t in _left_tracks.items()
            ),
            reverse=True,
        )
        used_c, used_t, assigned = set(), set(), {}
        for score, ci, tid in pairs:
            if score < LEFT_TRACK_IOU or ci in used_c or tid in used_t:
                continue
            used_c.add(ci)
            used_t.add(tid)
            assigned[ci] = tid
        for ci, c in enumerate(candidates):
            tid = assigned.get(ci)
            if tid is None:
                tid = _left_next_id[0]
                _left_next_id[0] += 1
            t = _left_tracks.setdefault(tid, {"box": c[:4], "last_seen": now_ts})
            t["box"], t["last_seen"] = c[:4], now_ts

            x, y, w, h, area, crop = c
            label = f"object{tid}"
            current_seen_labels.add(label)
            # unreg_first_seen is also cleared by the dashboard's reset signal,
            # which restarts this object's timer, as before.
            if label not in unreg_first_seen:
                unreg_first_seen[label] = now_ts
                active_events[label] = False
                stage2_triggered[label] = False
                snapshot_b_triggered[label] = False

            elapsed = now_ts - unreg_first_seen[label]

            # Determine Stage Color & Label based on elapsed time & Speed Mode
            if elapsed >= STAGE2_THRESH:
                box_color = (0, 0, 255)  # RED
                label_text = f"UNATTENDED (unverified): {label} ({elapsed:.1f}s)"
            elif elapsed >= STAGE1_THRESH:
                box_color = (0, 215, 255)  # YELLOW
                label_text = f"UNATTENDED: {label} ({elapsed:.1f}s)"
            else:
                box_color = (255, 255, 0)  # CYAN
                label_text = f"CHECKING: {label} ({elapsed:.1f}s)"
            cv2.rectangle(output, (x, y), (x + w, y + h), box_color, 2)
            cv2.putText(
                output,
                label_text,
                (x, y - 8),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.48,
                box_color,
                2,
            )

            live_left_state[label] = {"is_missing": False, "tier": "tier2"}

            # STAGE 1 (Yellow at STAGE1_THRESH): ONE candidate event per tracked object
            if elapsed >= STAGE1_THRESH and not active_events[label]:
                active_events[label] = True
                snapshot_path = save_snapshot(frame, label, "snapshot_A")
                print(
                    f"\n[STAGE 1 (YELLOW {STAGE1_THRESH}s): UNATTENDED ITEM CANDIDATE: {label}]"
                )
                det_id = post_to_api(label, snapshot_path)
                active_detection_ids[label] = det_id
                try:
                    item_occupied_crops[label] = cv2.cvtColor(
                        crop.copy(), cv2.COLOR_BGR2GRAY
                    )
                except Exception:
                    pass

            # STAGE 2 (Red at STAGE2_THRESH): escalate. This is a TIMER escalation —
            # the status reads "Escalated — awaiting staff check" on the dashboard
            # until a person confirms it (auth/event_kinds.php).
            if (
                elapsed >= STAGE2_THRESH
                and active_events[label]
                and not stage2_triggered.get(label, False)
            ):
                stage2_triggered[label] = True
                print(f"[STAGE 2 (RED {STAGE2_THRESH}s): TIMER ESCALATION: {label}]")
                if active_detection_ids.get(label):
                    try:
                        requests.post(
                            API_URL,
                            data={
                                "api_key": API_KEY,
                                "action": "escalate_status",
                                "detection_id": active_detection_ids[label],
                                "status": "confirmed_missing",
                            },
                            timeout=3,
                        )
                    except Exception:
                        pass

        # ── 4. Objects no longer seen: Snapshot B, then forget ─────────────
        # "Taken" needs the object to be gone for LEFT_TAKEN_CONFIRM_SEC — one
        # missed frame (a passing shadow, a person stepping in front) used to fire
        # Snapshot B immediately and record a false "item taken".
        for tid in list(_left_tracks):
            label = f"object{tid}"
            if label in current_seen_labels:
                unreg_absence_count[label] = 0
                continue
            gone = now_ts - _left_tracks[tid]["last_seen"]
            unreg_absence_count[label] = unreg_absence_count.get(label, 0) + 1
            if (
                gone >= LEFT_TAKEN_CONFIRM_SEC
                and active_events.get(label, False)
                and not snapshot_b_triggered.get(label, False)
            ):
                snapshot_b_triggered[label] = True
                snapshot_b_path = save_snapshot(frame, label, "snapshot_B")
                det_id = active_detection_ids.get(label)
                print(
                    f"\n[SNAPSHOT B: '{label}' gone for {gone:.1f}s — TAKEN / REMOVED]"
                )
                print(f"  Evidence Snapshot B: {snapshot_b_path}")
                if det_id:
                    post_snapshot_b(label, det_id, snapshot_b_path)
            if gone >= LEFT_FORGET_SEC:
                _left_tracks.pop(tid, None)
                for d in (
                    unreg_first_seen,
                    active_events,
                    stage2_triggered,
                    snapshot_b_triggered,
                    active_detection_ids,
                    item_occupied_crops,
                    unreg_absence_count,
                ):
                    d.pop(label, None)

        # In PRODUCTION both jobs must run on the same frame: watch the
        # registered lab equipment AND spot unregistered left items. Previously
        # this branch always `continue`d, so whenever production mode was on the
        # registered-ROI loop below never executed at all and no lab equipment
        # was monitored. Only the sandbox 'unregistered' test mode short-circuits
        # here; production falls through, carrying its left-item state along to
        # be merged into the single live_roi_state.json the dashboard polls.
        if not IS_PRODUCTION_MODE:
            try:
                with open(live_state_path(), "w") as sf:
                    json.dump(live_left_state, sf)
            except Exception:
                pass

            save_frames_atomic(output, frame)

            if SHOW_GUI:
                cv2.imshow("S.P.O.T.-IT Live Detection", output)
                if cv2.waitKey(1) & 0xFF == ord("q"):
                    break
            else:
                time.sleep(0.03)
            continue

        production_left_state = live_left_state

    # ── GATE 2 + 3: REGISTERED ROI PRESENCE + WALL-CLOCK CONFIRMATION ───────
    missing_count = 0

    # Elapsed wall-clock since the last evaluated frame. Presence/absence is
    # accumulated in seconds, not frames, because the loop spins faster than the
    # camera delivers and frame counts therefore do not measure time.
    _now = time.time()
    if AB_REPLAY:
        # Replay decodes far faster than real time, so wall-clock here would make
        # MISSING_CONFIRM_SEC fire after the wrong number of *video* seconds. Using
        # the clip's own frame interval means a 1.0 s confirmation is 1.0 s of
        # recorded footage — the replay behaves exactly like the live run, and the
        # timing results stay comparable to Protocol B.
        tick_dt = cap.frame_dt if frame_is_new else 0.0
    else:
        tick_dt = min(0.5, max(0.0, _now - last_tick_time))  # clamp to survive stalls
    last_tick_time = _now

    # ── SLOW BACKGROUND FOR THE RING GUARD (see RING_GUARD_ENABLED) ───────
    # Seeded from the baseline, then a time-based running average, so "foreground"
    # means "different from the last ~RING_BG_SEC of this scene". Measured before
    # this frame is blended in. Computed even with the guard off, so ring_fg is
    # logged in both arms of an A/B comparison.
    if ring_bg is None:
        ring_bg = ref_blur.astype(np.float32)
    ring_fg_mask = cv2.threshold(
        cv2.absdiff(blur, cv2.convertScaleAbs(ring_bg)),
        THRESHOLD,
        255,
        cv2.THRESH_BINARY,
    )[1]
    if frame_is_new and tick_dt > 0:
        cv2.accumulateWeighted(blur, ring_bg, min(1.0, tick_dt / RING_BG_SEC))

    # ── LIGHTS OFF, camera-wide (see LIGHTS_OFF_ENTER) ───────────────────
    if LIGHT_HOLD_ENABLED and PIPELINE_MODE != "classical":
        update_lights_state(gray, _left_clock())
    else:
        _lights_hold_now = False
        LIGHTS_OFF = False  # the classical arm stays the untouched baseline

    for roi in roi_list:
        x, y, w, h = roi["x"], roi["y"], roi["w"], roi["h"]
        label = roi["label"]

        # A box that does not fit inside the frame cannot be measured: skip it
        # entirely rather than judge a truncated or wrapped crop.
        if label in bad_rois:
            log_roi_metrics(
                label,
                0.0,
                0.0,
                0.0,
                False,
                "OUT_OF_FRAME",
                absent_time.get(label, 0.0),
                present_time.get(label, 0.0),
                motion_pct,
            )
            cv2.putText(
                output,
                f"OUT OF FRAME: {label}",
                (max(0, min(int(x), _live_w - 160)), max(15, min(int(y), _live_h - 5))),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (255, 0, 255),
                1,
            )
            continue

        # Fix 3B: an ROI whose "here" and "gone" templates already look alike is
        # never judged — it is reported as LOW VISIBILITY instead of a guess.
        _edge_ratio[label] = None
        if PIPELINE_MODE != "classical" and (roi_templates.get(label) or {}).get(
            "low_vis"
        ):
            log_roi_metrics(
                label,
                0.0,
                0.0,
                0.0,
                False,
                "LOW_VISIBILITY",
                absent_time.get(label, 0.0),
                present_time.get(label, 0.0),
                motion_pct,
            )
            cv2.rectangle(output, (x, y), (x + w, y + h), (160, 160, 160), 1)
            cv2.putText(
                output,
                f"LOW VISIBILITY: {label}",
                (x, max(12, y - 6)),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.4,
                (160, 160, 160),
                1,
            )
            continue

        base_tier = get_roi_tier(roi)

        # Safety guard: Ensure all state dictionaries contain 'label'
        if label not in active_events:
            active_events[label] = False
        if label not in consistency_count:
            consistency_count[label] = 0
        if label not in ok_consistency_count:
            ok_consistency_count[label] = 0
        if label not in active_detection_ids:
            active_detection_ids[label] = None
        if label not in snapshot_b_triggered:
            snapshot_b_triggered[label] = False
        if label not in clean_snapshot_saved:
            clean_snapshot_saved[label] = False
        if label not in seq_completed:
            seq_completed[label] = False
        if label not in last_seq_snapshot_time:
            last_seq_snapshot_time[label] = 0
        if label not in shifted_locations:
            shifted_locations[label] = None
        if label not in registered_seq_count:
            registered_seq_count[label] = 0

        # ── SANDBOX TRACKING MODE OVERRIDE ──────────────────────────────────
        # In production, use actual ROI tier from JSON/keywords (full pipeline).
        # In sandbox testing:
        #   'registered'   → treat ALL ROIs as Tier 1 (DNN check, sequential snapshots)
        #   'unregistered' → treat ALL ROIs as Tier 2 (template match, Snapshot A/B)
        if IS_PRODUCTION_MODE:
            tier = base_tier
        elif SANDBOX_TRACKING_MODE == "registered":
            tier = 1
        else:  # 'unregistered'
            tier = 2

        # Compute frame-to-frame pixel change inside this ROI (hand movement/typing).
        # Kept for the Snapshot B / clean-frame watchers below, which need the
        # PREVIOUS frame's crop — hence prev_roi_gray_prev, preserved before
        # prev_roi_gray is overwritten. Without that separation both watchers
        # diffed a crop against a copy of itself and always measured zero motion,
        # silently disabling Snapshot B entirely.
        roi_gray = gray[y : y + h, x : x + w]
        prev_roi_gray_prev[label] = prev_roi_gray.get(label)
        local_motion = 0.0
        if (
            prev_roi_gray_prev[label] is not None
            and prev_roi_gray_prev[label].shape == roi_gray.shape
        ):
            roi_diff = cv2.absdiff(prev_roi_gray_prev[label], roi_gray)
            _, roi_thr = cv2.threshold(roi_diff, 15, 255, cv2.THRESH_BINARY)
            local_motion = cv2.countNonZero(roi_thr) / (w * h)
        prev_roi_gray[label] = roi_gray.copy()

        # ── GATE 2: CLASSICAL CHANGE DETECTION (first pass) ───────────────
        # Purely classical absdiff vs the baseline. This decides WHETHER
        # anything in the ROI is worth a closer look; it never decides presence.
        # Keeping this first is what preserves "classical primary, ML secondary"
        # (CLAUDE.md §3a) — on a quiet frame the network is never invoked at all,
        # which is also why the added cost is negligible.
        changed, change_pct = check_roi(roi, thresh)
        AB_STATS["roi_frames"] += 1
        if changed:
            AB_STATS["dnn_eligible"] += 1

        # ══════════════════════════════════════════════════════════════════
        # GATE 3: PRESENCE DECISION — dual-template (see evaluate_roi_presence)
        # ══════════════════════════════════════════════════════════════════
        # Scores the ROI against BOTH "item is here" and "item is gone"
        # templates. Bare wood matches the empty template, so it can no longer
        # masquerade as the item the way it did under plain template matching.
        test_replacement_mode = os.environ.get(
            "SPOTIT_TEST_REPLACEMENT", ""
        ).strip().lower() in ("1", "true", "yes")

        if not changed and not test_replacement_mode:
            # Nothing changed against the baseline — the item is where it was.
            state, sim_present, sim_empty, used_dnn = "PRESENT", 1.0, 0.0, False
        elif PIPELINE_MODE == "classical":
            # Baseline arm, live. Everything up to this line is identical to the
            # gatekeeper path — same frame, same ROIs, same absdiff gate, same
            # confirmation timers below. Only the presence test differs, which is
            # what makes the on-screen comparison honest.
            state, sim_present, sim_empty, used_dnn = evaluate_roi_presence_classical(
                frame, roi
            )
        else:
            if PIPELINE_MODE == "yolo":
                # Experimental YOLO mode. The classical change gate above still
                # runs first, so YOLO is only consulted on ROIs that changed.
                if _yolo_calib_key != (
                    id(ref_bgr),
                    tuple(r["label"] for r in roi_list),
                ):
                    yolo_calibrate(roi_list)
                state, sim_present, sim_empty, used_dnn = evaluate_roi_presence_yolo(
                    frame, roi, _left_clock(), prev_state=roi_state.get(label)
                )
            else:
                state, sim_present, sim_empty, used_dnn = evaluate_roi_presence(
                    frame, roi, prev_state=roi_state.get(label)
                )

        # ── PERSON GUARD (see PERSON_GUARD_ENABLED) ───────────────────────
        _person_over[label] = (
            bool(_yolo_person_over.get(label)) if PIPELINE_MODE == "yolo" else False
        )
        if (
            PERSON_GUARD_ENABLED
            and PIPELINE_MODE != "classical"
            and state in ("ABSENT", "OCCLUDED")
        ):
            _people = _people_boxes(frame, _left_clock())
            if _people:
                _cover = max(overlap_frac(p, (x, y, w, h)) for p in _people)
                if _cover >= PERSON_GUARD_COVER:
                    _person_over[label] = True
                    if state == "ABSENT":
                        state = "OCCLUDED"
                        if not _ring_hold_announced.get(("person", label)):
                            _ring_hold_announced[("person", label)] = True
                            print(
                                f"[SPOT-IT][PERSON] '{label}' looks absent but a person covers "
                                f"{_cover:.0%} of it — holding as OCCLUDED."
                            )
        if not _person_over[label]:
            _ring_hold_announced[("person", label)] = False

        # ── LIGHTING HOLD (see LIGHT_HOLD_ENABLED) ─────────────────────────
        _light_hold[label] = False
        if (
            LIGHT_HOLD_ENABLED
            and PIPELINE_MODE != "classical"
            and state in ("ABSENT", "OCCLUDED")
        ):
            _bref = (roi_templates.get(label) or {}).get("band_ref")
            _blive = _band_brightness(gray, x, y, w, h)
            _shift = (
                abs(float(np.log(max(_blive, 1.0) / _bref)))
                if _bref and _blive and _bref >= 8
                else 0.0
            )
            # Held when the desk around this zone changed, or when the whole camera
            # is in lights-off (then every zone, measurable or not).
            if _shift >= LIGHT_SHIFT_MAX or _lights_hold_now:
                _light_hold[label] = True
                if state == "ABSENT":
                    state = "OCCLUDED"
                # The camera-wide state announces itself once; only a zone's own
                # lighting change is announced per zone.
                if _shift >= LIGHT_SHIFT_MAX and not _ring_hold_announced.get(("light", label)):
                    _ring_hold_announced[("light", label)] = True
                    print(
                        f"[SPOT-IT][LIGHT] '{label}': the desk around it changed brightness "
                        f"(shift {_shift:.2f} >= {LIGHT_SHIFT_MAX}) - lighting change, "
                        f"holding as OCCLUDED until the light is back."
                    )
        if not _light_hold[label]:
            _ring_hold_announced[("light", label)] = False

        # ── RING GUARD: absence only counts while the view is clear ──────
        # Gatekeeper pipeline only — the classical arm stays the untouched A/B
        # baseline. See RING_GUARD_ENABLED for the evidence and trade-offs.
        ring_fg = ring_foreground(ring_fg_mask, roi)
        _ring_fg[label] = ring_fg
        ring_busy = ring_fg > RING_BUSY_FRAC
        ring_guard_active = RING_GUARD_ENABLED and PIPELINE_MODE != "classical"
        if ring_guard_active and state == "ABSENT" and ring_busy:
            state = "OCCLUDED"
            if not _ring_hold_announced.get(label):
                _ring_hold_announced[label] = True
                print(
                    f"[SPOT-IT][RING] '{label}' looks absent but its surroundings are "
                    f"busy (ring_fg={ring_fg:.2f}) — holding as OCCLUDED until the view clears."
                )
        elif not ring_busy:
            _ring_hold_announced[label] = False

        # ── WALL-CLOCK CONFIRMATION ──────────────────────────────────────
        # Only advance timers on genuinely new camera frames; re-reads of the
        # cached frame carry no new evidence.
        if frame_is_new:
            if state == "OCCLUDED":
                # Stuck-occlusion escape (see OCCLUDED_MAX_SEC). With the ring
                # guard on, the clock runs only while the surroundings are clear —
                # an unexplained void with nobody near it. With it off, the
                # original rule: any motion inside the box restarts the clock.
                view_clear = (
                    not ring_busy
                    if ring_guard_active
                    else local_motion <= OCCLUDED_STILL_MOTION
                )
                # Fix 3A safeguard: only time out into ABSENT once the item's
                # texture is mostly gone. A resting hand or a partly covered
                # keyboard keeps much of its texture and is left OCCLUDED.
                _er = _edge_ratio.get(label)
                if _er is not None and _er >= TEXTURE_GONE_MAX:
                    view_clear = False
                # A detected person over the ROI explains the occlusion —
                # never let a person standing still time out into MISSING.
                if _person_over.get(label) or _light_hold.get(label):
                    view_clear = False
                if view_clear:
                    occluded_time[label] = occluded_time.get(label, 0.0) + tick_dt
                else:
                    occluded_time[label] = 0.0

                if occluded_time.get(label, 0.0) >= OCCLUDED_MAX_SEC:
                    if roi_state.get(label) != "ABSENT":
                        print(
                            f"[SPOT-IT] '{label}' occluded and motionless for "
                            f"{OCCLUDED_MAX_SEC:.0f}s — resolving as ABSENT "
                            f"(here={sim_present:.2f} gone={sim_empty:.2f})"
                        )
                    state = "ABSENT"
            elif state == "PRESENT":
                occluded_time[label] = 0.0

            if state == "ABSENT":
                if absent_time.get(label, 0.0) <= 0.0:
                    _absent_onset[label] = _left_clock()  # start of this absent streak
                absent_time[label] = absent_time.get(label, 0.0) + tick_dt
                present_time[label] = 0.0
            elif state == "PRESENT":
                present_time[label] = present_time.get(label, 0.0) + tick_dt
                absent_time[label] = 0.0
                absence_announced[label] = False  # re-arm for the next absence
            else:
                # OCCLUDED: MISSING needs an UNBROKEN absent streak. Holding the
                # timer here let brief ABSENT slices during an obstruction add up
                # (MLH305 keyboard2, 14:06:25: 0.13+0.15+... = 1.02 s -> false
                # MISSING). The present timer still holds, so a hand hovering
                # over an empty spot cannot clear a live alert.
                absent_time[label] = 0.0

        roi_state[label] = state
        is_actually_missing = absent_time.get(label, 0.0) >= MISSING_CONFIRM_SEC
        # Background person check (YOLO_ASYNC): not MISSING until a person check of a
        # frame taken after this zone started looking empty has come back.
        if (
            is_actually_missing
            and YOLO_ASYNC
            and PERSON_GUARD_ENABLED
            and PIPELINE_MODE == "gatekeeper"
            and not active_events.get(label)
            and get_yolo() is not None
        ):
            with _yolo_lock:
                _checked_at = _yolo_cache["t"]
            if _checked_at < _absent_onset.get(label, 0.0):
                is_actually_missing = False
        item_confirmed_present = present_time.get(label, 0.0) >= RECOVER_CONFIRM_SEC

        # Keep the frame-count fields the dashboard/JSON contract expects in sync
        # with the wall-clock truth, so no PHP or JS has to change.
        consistency_count[label] = (
            CONSISTENCY_FRAMES
            if is_actually_missing
            else int(
                min(
                    CONSISTENCY_FRAMES - 1,
                    (absent_time.get(label, 0.0) / MISSING_CONFIRM_SEC)
                    * CONSISTENCY_FRAMES,
                )
            )
        )
        shifted_locations[label] = None

        log_roi_metrics(
            label,
            change_pct,
            sim_present,
            sim_empty,
            used_dnn,
            state,
            absent_time.get(label, 0.0),
            present_time.get(label, 0.0),
            motion_pct,
        )

        elapsed_sec = (
            (cap.seq * cap.frame_dt) if AB_REPLAY else (time.time() - _loop_start_time)
        )
        log_realtime_console(
            pipeline=PIPELINE_MODE,
            label=label,
            state=state,
            change_pct=change_pct,
            sim_present=sim_present,
            sim_empty=sim_empty,
            used_dnn=used_dnn,
            changed=changed,
            t_absent=absent_time.get(label, 0.0),
            t_present=present_time.get(label, 0.0),
            elapsed_sec=elapsed_sec,
        )

        # NOTE: the old SHIFT-SEARCH MATCH GATE (cv2.matchTemplate + Canny edge
        # density ratio + colour-diff fallback) previously sat here. It has been
        # replaced by the dual-template decision above. The template-match
        # approach is preserved unmodified in main_classical_only.py as the A/B
        # baseline for Chapter 4 (CLAUDE.md §3c).

        if state == "ABSENT" and not active_events[label]:
            ok_consistency_count[label] = 0
            # Announce once per absence, not once per loop iteration. The old
            # guard ("absent_time still within one tick") assumed the loop ran
            # once per camera frame; it does not — it spins ~2x faster than the
            # stream delivers, and tick_dt jitters on stalls, so the window kept
            # re-opening and flooded the terminal with the identical line.
            if not absence_announced.get(label):
                absence_announced[label] = True
                print(
                    f"[SPOT-IT] '{label}' surface revealed where the item was "
                    f"(match vs item {sim_present:.2f}, vs empty surface "
                    f"{sim_empty:.2f}). Confirming..."
                )

            # ── PROGRESSION SNAPSHOT SEQUENCE (Tier 1 / Registered Items) ──
            # Captures sequential snapshots (registered_1.jpg to registered_5.jpg max)
            # as the item is moved/lifted. Throttled to ~200ms intervals.
            now_ts = time.time()
            if (
                tier == 1
                and not seq_completed[label]
                and registered_seq_count[label] < 5
            ):
                if now_ts - last_seq_snapshot_time[label] >= 0.20:
                    last_seq_snapshot_time[label] = now_ts
                    registered_seq_count[label] += 1
                    seq_filename = (
                        f"{label}_registered_{registered_seq_count[label]}.jpg"
                    )
                    save_snapshot(
                        frame, label, f"registered_{registered_seq_count[label]}"
                    )
                    print(
                        f"[SPOT-IT] Progression snapshot #{registered_seq_count[label]}/5 saved for '{label}' -> {seq_filename}"
                    )
                    if registered_seq_count[label] >= 5:
                        seq_completed[label] = True

        elif item_confirmed_present:
            # Item has been continuously and unambiguously present for
            # RECOVER_CONFIRM_SEC. Note this requires state == PRESENT that whole
            # time — an OCCLUDED zone freezes the timer, so a hand hovering over
            # an empty spot cannot clear a live alert.
            ok_consistency_count[label] += 1
            if active_events[label]:
                print(
                    f"[SPOT-IT] '{label}' confirmed returned to OK state. Auto-resolving alert..."
                )
                post_item_recovered(label, frame)
            active_events[label] = False
            active_detection_ids[label] = None
            snapshot_b_triggered[label] = False
            clean_snapshot_saved[label] = False
            seq_completed[label] = False
            last_seq_snapshot_time[label] = 0
            shifted_locations[label] = None
            registered_seq_count[label] = 0
            if label in missing_timestamps:
                del missing_timestamps[label]

        confirmed_missing = is_actually_missing and not active_events[label]

        if confirmed_missing:
            active_events[label] = True

            if tier == 1:
                curr_idx = max(1, min(5, registered_seq_count[label]))
                snapshot_path = os.path.join(
                    SNAPSHOT_DIR, f"{label}_registered_{curr_idx}.jpg"
                )
                if not os.path.exists(snapshot_path):
                    snapshot_path = save_snapshot(
                        frame, label, f"registered_{curr_idx}"
                    )
            else:
                snapshot_path = save_snapshot(frame, label, "snapshot_A")

            print(f"\n[CONFIRMED MISSING EVENT (RED) DETECTED]")
            print(f"  ROI Label    : {label} (Tier {tier})")
            print(f"  Room ID      : {ROOM_ID}")
            print(f"  Detected At  : {datetime.now().isoformat()}")
            print(f"  Snapshot     : {snapshot_path}")
            print(
                f"  Change       : {change_pct:.1%} over {CONSISTENCY_FRAMES} consecutive frames"
            )
            print(f"  Match Score  : {sim_present:.4f}")

            det_id = post_to_api(label, snapshot_path)
            active_detection_ids[label] = det_id
            missing_timestamps[label] = time.time()
            print()

            # ── AUTO-FLOOD GATE PROTECTION ────────────────────────────────
            recent_missing = [
                lbl for lbl, ts in missing_timestamps.items() if time.time() - ts <= 60
            ]
            n_rois = len(roi_list)
            n_missing = len(recent_missing)
            flood_triggered = False
            if IS_PRODUCTION_MODE:
                if n_rois > 0 and n_missing > 0.50 * n_rois:
                    flood_triggered = True
            else:
                if n_rois > 0 and n_missing >= n_rois:
                    flood_triggered = True
            # A rearranged room means MANY items at once. Below
            # MASS_DEVIATION_MIN_ITEMS the missing items are ordinary MISSING
            # events — otherwise a camera with 1-2 zones could never raise one
            # (1 of 1 zones = "all of them"; home test, MLB101, 2026-11-23).
            if n_missing < MASS_DEVIATION_MIN_ITEMS:
                flood_triggered = False
            if flood_triggered:
                print(
                    f"[ALERT] Auto-Flood Gate triggered! {n_missing}/{n_rois} items went missing ({'production' if IS_PRODUCTION_MODE else 'testing'} mode)."
                )
                monitoring_paused = True
                post_mass_deviation()
                break  # Exit ROI loop immediately

        # ── FINAL POST-REMOVAL FRAME COMPLETION ─────────────────────────────
        # Once item is confirmed missing, capture ONE final clean frame showing empty ROI after hand leaves
        if active_events[label] and not clean_snapshot_saved[label]:
            # Uses prev_roi_gray_prev (the PREVIOUS frame's crop). prev_roi_gray
            # was already overwritten with this frame's crop at the top of the
            # loop, so diffing against it always yielded 0.0 motion and this
            # "wait for the hand to leave" gate fired instantly on every event.
            if (
                prev_roi_gray_prev[label] is not None
                and prev_roi_gray_prev[label].shape == roi_gray.shape
            ):
                ftf_diff = cv2.absdiff(prev_roi_gray_prev[label], roi_gray)
                _, ftf_thresh = cv2.threshold(ftf_diff, 15, 255, cv2.THRESH_BINARY)
                motion_val = cv2.countNonZero(ftf_thresh) / (w * h)

                # When motion settles below 4%, hand has finished removing item and left ROI
                if motion_val < 0.04:
                    clean_snapshot_saved[label] = True
                    seq_completed[label] = True
                    final_path = os.path.join(
                        SNAPSHOT_DIR, f"{label}_registered_final.jpg"
                    )
                    cv2.imwrite(final_path, frame)
                    print(
                        f"[SPOT-IT] Movement finished for '{label}'. Final clean post-removal frame saved (hand left ROI)."
                    )

        # ── SNAPSHOT B LOGIC (Unregistered / Tier 2 Only) ──────────────────
        # If item is already confirmed missing, watch it for subsequent movement (theft/hand capture)
        if tier == 2 and active_events[label] and not snapshot_b_triggered[label]:
            # Also fixed to read prev_roi_gray_prev — against the clobbered
            # prev_roi_gray this diff was always exactly 0.0, so the >= 0.05 gate
            # could never be met and Snapshot B never once fired for a registered
            # ROI, despite being a documented requirement (CLAUDE.md §3c).
            if prev_roi_gray_prev[label] is not None:
                if prev_roi_gray_prev[label].shape == roi_gray.shape:
                    # Frame-to-frame difference within the empty ROI
                    ftf_diff = cv2.absdiff(prev_roi_gray_prev[label], roi_gray)
                    _, ftf_thresh = cv2.threshold(ftf_diff, 15, 255, cv2.THRESH_BINARY)
                    motion_val = cv2.countNonZero(ftf_thresh) / (w * h)

                    if motion_val >= 0.05:  # 5% of pixels changed frame-to-frame
                        snapshot_b_triggered[label] = True
                        snapshot_path_b = save_snapshot(frame, label, "snapshot_B")
                        print(f"\n[INTERACTION DETECTED (Snapshot B)]")
                        print(f"  ROI Label    : {label}")
                        print(f"  Detection ID : {active_detection_ids[label]}")
                        print(f"  Snapshot B   : {snapshot_path_b}")
                        post_snapshot_b(
                            label, active_detection_ids[label], snapshot_path_b
                        )
                        print()

        # ── DRAW ROI BOXES ────────────────────────────────────────────────
        # The Room Monitor category filter (e.g. "Keyboard") only hides boxes
        # on the video. Every ROI above was still evaluated, timed and alerted.
        _drawn = roi_display_ok(label)
        if not _drawn:
            pass
        elif is_actually_missing:
            missing_count += 1
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 0, 255), 2)
            cv2.putText(
                output,
                f"MISSING: {label}",
                (x, y - 10),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.5,
                (0, 0, 255),
                2,
            )
        elif state == "ABSENT":
            pct = min(1.0, absent_time.get(label, 0.0) / MISSING_CONFIRM_SEC)
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 255, 255), 2)
            cv2.putText(
                output,
                f"CHECKING: {label} ({pct:.0%})",
                (x, y - 10),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (0, 255, 255),
                1,
            )
        elif state == "OCCLUDED":
            # Blue = "cannot see the item, holding judgement". Distinct from
            # yellow (counting down to an alarm) so the operator can tell at a
            # glance that nothing is wrong — someone's hand is simply in the way.
            cv2.rectangle(output, (x, y), (x + w, y + h), (255, 180, 0), 2)
            cv2.putText(
                output,
                f"OCCLUDED: {label}",
                (x, y - 10),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.45,
                (255, 180, 0),
                1,
            )
        else:
            cv2.rectangle(output, (x, y), (x + w, y + h), (0, 255, 0), 2)
            cv2.putText(
                output,
                f"OK: {label}",
                (x, y - 10),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.5,
                (0, 255, 0),
                1,
            )

    # ── STATUS BAR ────────────────────────────────────────────────────────
    if not monitoring_paused:
        if missing_count > 0:
            status_text = f"ALERT: {missing_count} item(s) missing"
            cv2.putText(
                output,
                status_text,
                (10, 30),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.55,
                (0, 0, 255),
                2,
            )

        # Burn the active pipeline into the frame itself. A screenshot or a
        # recording of the demo is then self-evidencing — nobody has to take our
        # word for which pipeline produced the verdict on screen.
        # Top-right, not bottom-left: the dashboard draws its own HTML overlays
        # ("CHANNEL 01", the LIVE pill) along the bottom and top-left of the
        # video box, which covered this. On a screen recording this badge is the
        # only proof of which pipeline produced the verdict, so it has to sit
        # where nothing can obscure it.
        _is_classical = PIPELINE_MODE == "classical"
        _pipe_text = (
            "CLASSICAL ONLY (no ML)"
            if _is_classical
            else (
                "YOLO (EXPERIMENTAL)"
                if PIPELINE_MODE == "yolo"
                else "MOBILENETV2 GATEKEEPER"
            )
        )
        _pipe_colour = (0, 165, 255) if _is_classical else (0, 255, 128)
        (_tw, _th), _ = cv2.getTextSize(_pipe_text, cv2.FONT_HERSHEY_SIMPLEX, 0.55, 2)
        _px = max(10, TARGET_SIZE[0] - _tw - 14)
        cv2.rectangle(
            output, (_px - 8, 10), (_px + _tw + 8, 20 + _th + 6), (0, 0, 0), -1
        )
        cv2.putText(
            output,
            _pipe_text,
            (_px, 20 + _th),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.55,
            _pipe_colour,
            2,
        )

    # Lights off: say so on the video, so a screen recording shows why nothing alerts.
    if LIGHTS_OFF:
        _lt = "LIGHTS OFF - detection on hold until the light is back"
        (_lw, _lh), _ = cv2.getTextSize(_lt, cv2.FONT_HERSHEY_SIMPLEX, 0.6, 2)
        _ly = TARGET_SIZE[1] - 18
        cv2.rectangle(output, (8, _ly - _lh - 10), (8 + _lw + 16, _ly + 8), (0, 0, 0), -1)
        cv2.putText(output, _lt, (16, _ly), cv2.FONT_HERSHEY_SIMPLEX, 0.6, (0, 215, 255), 2)

    # ── WRITE REAL-TIME PHYSICAL ROI STATE FOR PHP ENDPOINTS ──────────────
    try:
        # Start from any left-item state produced earlier this frame so that in
        # production BOTH registered equipment and unregistered left items reach
        # the dashboard through the single file it polls.
        live_state_map = dict(production_left_state)
        for r in roi_list:
            lbl = r["label"]
            if lbl in bad_rois:
                continue  # unmeasured — must not tell the dashboard "present"
            if PIPELINE_MODE != "classical" and (roi_templates.get(lbl) or {}).get(
                "low_vis"
            ):
                continue  # LOW VISIBILITY — likewise never "present" or "missing"
            live_state_map[lbl] = {
                "is_missing": active_events.get(lbl, False)
                or absent_time.get(lbl, 0.0) >= MISSING_CONFIRM_SEC,
                "consistency": consistency_count.get(lbl, 0),
                "state": roi_state.get(lbl, "PRESENT"),
                "tier": r.get("tier", "tier1"),
            }
        with open(live_state_path(), "w") as sf:
            json.dump(live_state_map, sf)
    except Exception:
        pass

    # Write live stream frame and clean baseline frame for web dashboard
    save_frames_atomic(output, frame)

    if SHOW_GUI:
        cv2.imshow("S.P.O.T.-IT Live Detection", output)
        if cv2.waitKey(1) & 0xFF == ord("q"):
            break
    else:
        time.sleep(0.03)

cap.release()
cv2.destroyAllWindows()
print("[SPOT-IT] Stream closed.")
