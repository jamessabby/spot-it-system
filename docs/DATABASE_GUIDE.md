# S.P.O.T.-IT Database Guide

What every table and column holds, which part of the system writes it, and what a real value
looks like. Examples come from the MLH304 field test on 1 December 2026 (two Tapo cameras,
keyboards then mice).

---

## 1. The five databases

S.P.O.T.-IT is split into five services, and **each service has its own database**. One service
never reads another's database directly. When a value from another service is needed, it is
copied in as a plain number or text (for example a `user_id` or a `room_id`) without a foreign
key. This is the microservice design in Fig. 3.10.

| Database | Service | What it stores | Tables |
|---|---|---|---|
| `spotit_monitor_db` | Monitoring | Rooms, cameras, zones, detection events, the system log | `rooms`, `registered_lab_items`, `detections`, `monitoring_logs`, `accuracy_trials` |
| `spotit_auth_db` | Authentication | Accounts, sign-in protection, notifications | `users`, `login_attempts`, `password_resets`, `tour_status`, `notifications` |
| `spotit_lf_db` | Lost & Found | Items held at the Dispensing Room, hand-ins, claims | `recovered_items`, `surrender_logs`, `claims` |
| `spotit_user_db` | User profiles | Profile details and personal settings | `user_profiles`, `user_settings` |
| `spotit_community_db` | Community | Social Feed posts, comments, votes, reports, announcements | `forum_posts`, `forum_comments`, `forum_votes`, `forum_reports`, `announcements`, `announcement_reads`, `listing_handoffs` |

**22 tables in total.** Every one is in use; unused tables were removed in November 2026.

**Who writes the data:**
- **The detector** (`detector/main.py`, Python + OpenCV + MobileNetV2) runs on the computer
  next to the cameras. It never writes to the database itself: it sends each event over HTTP to
  `auth/ingest_detection.php`, protected by an API key. That file writes the rows.
- **The website** (PHP pages and the `auth/*.php` handlers) writes everything a person does:
  reviews, claims, posts, room setup, sign-ins.
- **The escalation timer** (`auth/escalate_detections.php`, every 5 minutes) moves alerts that
  stay open to the next stage: 30 minutes → *potential*, 60 minutes → *confirmed missing*.

**Times** are Philippine time (UTC+8) everywhere: PHP, every database connection and the browser.

---

## 2. One removal, followed through the database

Alert **#13** from the field test: `L_keyboard_2` was lifted off the front desk of the left camera.

| Time | What happened | What was written |
|---|---|---|
| 14:40:12 | The tester reaches in; the detector sees the zone covered. | Nothing yet. A covered zone (OCCLUDED) is held: no alert, no row. |
| 14:40:24 | The zone has looked empty for 1 continuous second (`MISSING_CONFIRM_SEC`). The detector takes **Snapshot A** and sends the event. | **`detections`** new row #13: `room_id` MLH304, `object_zone` L_keyboard_2, `camera_no` 1, `status` pending, `baseline_count` 12, `live_count` 11, `deviation` −1, `snapshot_path` = Snapshot A file, `validation_status` pending_review. |
| same second | | **`monitoring_logs`**: `event_type` detection, message `Detection #13 [inserted]: L_keyboard_2 deviation=-1`. |
| same second | | **`notifications`** (auth DB): one row per admin, `type` potential_lost, title `New Deviation Detected — L_keyboard_2`, `detection_id` 13. |
| 14:41:11 | The keyboard is back and has looked present for 0.5 s (`RECOVER_CONFIRM_SEC`). The detector takes the "item back" picture and reports the recovery. | **`detections`** #13: `status` → recovered, `snapshot_path_b` = the "item back" picture, `updated_at` 14:41:11. **`monitoring_logs`**: `event_type` item_recovered, `Item 'L_keyboard_2' automatically detected as physically restored on camera feed.` |

The pages show these rows: Alerts → MLH304 (the event and both snapshots), Inventory Monitor
(the log book), Records → System Logs (both log lines), Analytics (counts) and the notification bell.

**Field-test totals:** 33 alerts (#13–#45), 33 Snapshot A, 29 Snapshot B, 33 "detection" log
lines and 29 "item recovered" log lines. Four alerts (#19–#22) have no Snapshot B and no recovery
log line: the status poll bug, fixed the same day (§3.3).

---

## 3. Monitoring database (`spotit_monitor_db`)

### 3.1 `rooms` — one row per monitored laboratory

Written by Room Setup (`auth/add_room.php`, `auth/edit_room.php`, `auth/delete_room.php`) and by
zone saving / calibration.

| Column | Meaning | Where the value comes from | MLH304 example |
|---|---|---|---|
| `room_id` | Room code, the key every other table uses | Typed in Room Setup | `MLH304` |
| `room_name` | Display name | Typed in Room Setup | `Computer Laboratory` |
| `floor` | Floor label | Derived from the code: H = above ground, 3 = 3rd floor | `3rd Floor · MLH` |
| `room_type` | Old field, no longer filled (the name now covers it) | — | NULL |
| `camera_count` | 1 or 2 cameras | Room Setup | `2` |
| `camera_ip`, `camera_user`, `camera_pass` | Camera 1 (LEFT): local address and the camera's own account | Room Setup | `10.134.203.66`, `SPOTITCAM1`, (password) |
| `camera2_ip`, `camera2_user`, `camera2_pass` | Camera 2 (RIGHT) | Room Setup | `10.134.203.79`, `SPOTITCAM2` |
| `baseline_image` | Old field; baselines now live as files in `data/baselines/` | — | NULL |
| `baseline_count` | Number of zones registered for the room | Set by `auth/save_rois.php` when zones are saved | 42 after the mice were added |
| `monitoring_status` | `active` = being watched; `inactive` = paused (e.g. after a mass deviation, or no zones yet) | Saving zones sets `active`; a mass deviation sets `inactive` | `active` |
| `last_calibrated` | When zones were last saved | `auth/save_rois.php` | 2026-12-01 15:18:25 (after adding the mice) |
| `is_active` | 0 = archived (hidden, history kept) | Room Setup → Archive | `1` |
| `is_enabled` | 0 = out of service (frees the camera address for another room) | Room Setup → Take out of service | `1` |
| `created_at` | When the room was added | Database clock | 2026-12-01 14:12:10 |

### 3.2 `registered_lab_items` — one row per zone (the boxes drawn in Camera Setup)

Written by `auth/save_rois.php` when **Save** is clicked in Camera Setup. The same zones are also
saved as a file (`data/rois/<ROOM>.json`, plus `<ROOM>_CAM02.json` for the right camera), which is
what the detector reads.

| Column | Meaning | Where the value comes from | Example |
|---|---|---|---|
| `item_id` | Row number | Automatic | `40` |
| `room_id` | Which room | The room open in Camera Setup | `MLH304` |
| `item_name` | Display name | The zone name typed in Camera Setup | `L_keyboard_2` |
| `roi_label` | Zone code used in every event | Typed name + side prefix added automatically (`L_` left, `R_` right) | `L_keyboard_2`, `R_mouse_5` |
| `camera_no` | 1 = LEFT, 2 = RIGHT | The camera chosen in Camera Setup | `1` |
| `bounding_box` | Box position and size in the 1152×648 detection picture | Drawn with the mouse | `{"x":311, "y":473, "w":112, "h":30}` (L_keyboard_2) |
| `tolerance_zone`, `baseline_image` | Old fields, not used | — | NULL |
| `expected_count` | Items in the box (always 1) | Default | `1` |
| `tier` | Item tier (Table 3.2); registered lab equipment is tier 1 | Default | `tier1` |
| `tolerance_note` | Optional note | — | NULL |
| `is_active` | 1 = in use | Save | `1` |
| `registered_by` | Admin who saved the zones (user id from the auth DB) | Session | `6` |
| `registered_at` | When saved (each Save rewrites the camera's zones) | Database clock | 2026-12-01 15:16:38 (re-saved with the mice) |

MLH304 after the test: **LEFT 24 zones** (`L_keyboard_1`–`12`, `L_mouse_1`–`12`) and **RIGHT 18
zones** (`R_keyboard_1`–`9`, `R_mouse_1`–`9`).

### 3.3 `detections` — one row per alert (an item seen missing)

Written by `auth/ingest_detection.php` when the detector reports an item missing. Updated later
by the detector (recovered), by the escalation timer (potential / confirmed missing) and by staff
(dismiss, recovered, confirm, review). **One row = one incident from start to finish.** If the
detector reports the same open zone again, the row is updated, not duplicated.

| Column | Meaning | Where the value comes from | Example (#13) |
|---|---|---|---|
| `detection_id` | Alert number | Automatic | `13` |
| `room_id` | Room | Sent by the detector | `MLH304` |
| `object_type` | Item type; currently the zone name | Sent by the detector | `L_keyboard_2` |
| `object_zone` | The zone that went missing | Sent by the detector | `L_keyboard_2` |
| `camera_no` | Which camera saw it: 1 = LEFT, 2 = RIGHT | Sent by the detector | `1` |
| `detected_at` | When the alert was created | Database clock at insert | 2026-12-01 14:40:24 |
| `snapshot_path` | **Snapshot A**: the picture the moment the item was confirmed missing (empty zone) | Uploaded by the detector; renamed by the server to a unique name: `date_time_room_zone_a_<id>.jpg` | `20261201_144024_MLH304_Lkeyboard2_a_6b0e6bd8c669f.jpg` |
| `snapshot_path_b` | **Snapshot B**: for a recovered alert, the picture of the item back in place; for an open alert, a later interaction with the zone | Uploaded by the detector: `date_time_<alert id>_b_<id>.jpg` | `20261201_144111_13_b_6b0e6c079c675.jpg` |
| `baseline_count` | Zones this camera watches | Sent by the detector (number of zones loaded) | `12` |
| `live_count` | Zones present at that moment (baseline minus missing) | Sent by the detector | `11` |
| `deviation` | `live_count − baseline_count`, calculated by MySQL itself | Generated column | `−1` |
| `validation_status` | Staff review: `pending_review` (nobody has looked yet), `verified`, `rejected` (false alarm), `needs_review` | `pending_review` at insert; changed by staff on the Alerts page | `pending_review` |
| `validated_by`, `validated_at` | Who reviewed it, and when | Alerts page → review | NULL (not reviewed yet) |
| `status` | Where the incident stands: `pending` → `potential` (30 min) → `confirmed_missing` (60 min); or `recovered` (item back), or `dismissed` (staff) | Detector, timer or staff | `recovered` |
| `notes` | Staff note added with a status change | Alerts page | NULL |
| `is_removed` | 1 = hidden by Clear alerts (kept, not deleted) | Staff | `0` |
| `verified_by` | Staff member who changed the status | Session | NULL (the detector recovered it) |
| `updated_at` | Last change to the row | Database clock | 2026-12-01 14:41:11 |

**How the detector decides "missing"** (decision values, not stored in the database):
1. **OpenCV:** has the zone changed compared to the baseline photo? If not, the item is present
   and nothing else runs.
2. **MobileNetV2** (only on changed zones): does the zone look more like "item here" or like
   "item gone"? Plus the texture and brightness checks.
3. **Holds:** a hand, a person over the zone, or (from 2 Dec 2026) a lighting change around it
   keeps the zone OCCLUDED. No alert.
4. **Timer:** an empty zone must stay empty for 1 continuous second before the alert is created.

The decision values for every state change (similarity scores, texture, timers) are kept in a
file, not the database: `data/metrics/detection_metrics_v2.csv`. The field-test copy is at
`C:\SPOTIT_Test_Backups\MLH304_2026-12-01\detection_metrics_MLH304.csv`.

**Field-test alerts by meaning:**

| Alerts | What they were |
|---|---|
| #13–#18 | Keyboard removals, 6 of 6 caught (front, middle, back rows, both cameras) |
| #19, #20 | **False alarms**: lights switched off, keyboards untouched (fixed 2 Dec, §8) |
| #21, #22 | Two keyboards removed together (`L_keyboard_1` + `L_keyboard_3`): 2 separate alerts |
| #23–#31 | **OpenCV only** (no MobileNetV2) comparison run: 9 false alarms in about 90 s |
| #32–#45 | Mice: 13 real removals plus 1 mouse pushed out of its box, all caught |

### 3.4 `monitoring_logs` — the system log (Records → System Logs and Audit Log)

Every event the system records, one line each. Written by the detector's events (through
`ingest_detection.php`), the escalation timer and every staff action.

| Column | Meaning | Example |
|---|---|---|
| `log_id` | Line number | `51` (the next line, `52`, is its recovery) |
| `room_id` | Room, if the event belongs to one | `MLH304` |
| `event_type` | What kind of event (list below) | `detection` |
| `event_message` | Human-readable detail | `Detection #13 [inserted]: L_keyboard_2 deviation=-1` |
| `triggered_by` | Who did it: a user id, or 0/NULL for the system (detector, timer) | `0` |
| `logged_at` | When | 2026-12-01 14:40:24 |

**Event types** (`MS_LOG_TYPES` in `services/monitoring/db.php`). The Audit Log shows only the
ones done by a person:

| Group | Event types | Written by |
|---|---|---|
| Detection (system) | `detection`, `item_recovered`, `mass_deviation`, `auto_escalation`, `lighting_changed`, `lighting_restored` | Detector via ingest, escalation timer |
| Alert reviews (person) | `status_update` (Dismiss / Recovered / Confirm missing), `validation_update` (review) | Alerts page |
| Lost & Found (person) | `surrender_recorded`, `claim_submitted`, `claim_verified`, `claim_rejected`, `claim_completed`, `listing_submitted`, `post_moderated`, `records_export` | Surrender Log, Claiming Station, Lost & Found, exports |
| Rooms & cameras (person) | `room_added`, `room_edited`, `room_archived`, `room_enabled`, `room_disabled`, `zones_saved`, `zones_cleared`, `baseline_captured`, `baseline_requested`, `detector_started`, `detector_stopped` | Room Setup, Camera Setup, Room Cameras |
| Accounts (person) | `user_login`, `user_registered`, `email_verified`, `password_reset`, `password_changed`, `account_closed`, `account_admin` | Sign-in, sign-up, User Management |

Field test, from log #51 on: 33 `detection`, 29 `item_recovered`, 2 `zones_saved` (keyboards, then mice),
1 `baseline_captured`, 1 `detector_stopped` and 2 `validation_update` (two alerts reviewed by staff:
these appear in the Audit Log with the admin's name).

### 3.5 `accuracy_trials` — recorded test results (TP / FP / TN / FN)

For Table 3.5 testing: one row per test trial, with what the tester knows to be true and what the
system reported. Accuracy = (TP + TN) / all trials. Shown on Analytics → Test accuracy. **No page
records trials at the moment**, so the table is empty. The field-test results are worked out from
the recordings and the detector's records instead.

| Column | Meaning |
|---|---|
| `trial_id`, `trial_timestamp` | Trial number and time |
| `room_id`, `camera_no`, `roi_label` | Where the trial was done |
| `scenario` | removal, return, occlusion_present, occlusion_removed, nudge, no_change, other |
| `expected_state` / `detected_state` | present or absent: the truth / what the system said |
| `classification` | TP (removal caught), TN (no false alarm), FP (false alarm), FN (missed removal) |
| `response_sec` | Seconds from the action to the verdict |
| `notes` | Free text |

---

## 4. Authentication database (`spotit_auth_db`)

### 4.1 `users` — every account

Written by sign-up (`auth/signup_handler.php`), Microsoft sign-in, User Management and the
Profile page.

| Column | Meaning |
|---|---|
| `id` | Account number. Other databases store this number as `user_id` |
| `full_name`, `email` | Name and @dlsud.edu.ph address |
| `id_number` | University ID (9 digits). **Never shown to other students**; only Dispensing Room staff and the person themself see it |
| `password_hash` | Password, stored only as a bcrypt hash (the password itself is never stored) |
| `role` | `student`, `admin` (`staff` is treated as admin at sign-in) |
| `auth_provider`, `microsoft_id` | Signed up with a password, or with Microsoft |
| `avatar` | Old field; photos now live in `user_profiles.profile_pic` |
| `is_active`, `account_status`, `status_reason`, `status_by`, `status_at` | Account state: active, archived, banned, deleted; why, by which admin, when |
| `email_verified`, `verification_token`, `verification_sent_at`, `email_verified_at` | Email confirmation link |
| `last_login_at` | Last sign-in |
| `last_seen_at` | Last page check-in, every 30 s while a page is open. Drives "Online now" (online = under 90 s) |
| `created_at`, `updated_at` | Created / last changed |

### 4.2 `notifications` — the notification bell

Written by `ms_notify()` and by `ingest_detection.php` / `escalate_detections.php`. Every new
alert creates **one notification per admin**: 19 alerts → 19 notifications during the keyboard
run, with one admin account.

| Column | Meaning | Example |
|---|---|---|
| `notification_id` | Number | `14` |
| `user_id` | Who receives it | `6` (the admin account) |
| `type` | Kind: `potential_lost` (new alert), `confirmed_missing`, `new_claim`, `claim_approved`, `post_comment`, … | `potential_lost` |
| `title`, `body` | Text shown | `New Deviation Detected — L_keyboard_2` / `Item in MLH304 has been reported missing.` |
| `detection_id`, `claim_id`, `room_id` | What it is about; clicking opens that alert or claim | `13`, NULL, `MLH304` |
| `action_url` | Page to open | — |
| `is_read`, `read_at` | Opened yet? | `0` |
| `created_at` | When | 2026-12-01 14:40:24 |

### 4.3 `login_attempts`, `password_resets`, `tour_status`

| Table | Purpose | Columns |
|---|---|---|
| `login_attempts` | Sign-in protection: 3 wrong passwords → 30 s wait, 5 → 5 min lock | `identifier` (email), `attempt_count`, `locked_until`, `last_attempt` |
| `password_resets` | Forgot password: a 6-digit code by email, then a one-time reset token | `email`, `code_hash` (hashed), `reset_token`, `attempts` (max 5), `expires_at`, `used_at`, `requested_ip` |
| `tour_status` | Whether a person finished the first-time guided tour | `user_id`, `role`, `completed`, `completed_at` |

---

## 5. Lost & Found database (`spotit_lf_db`)

| Table | One row per | Main columns |
|---|---|---|
| `recovered_items` | Item held at the Dispensing Room, claimable by its owner | `room_id`, `item_description`, `item_type`, `found_location`, `snapshot_path` (photo), `source` (`cctv_auto` from an alert, or `manual_surrender` from a hand-in), `status` (`recovered` = waiting for owner → `pending_claim` → `claimed`), `detection_id` (the alert it came from, if any), `recovered_by`, `recovered_at` |
| `surrender_logs` | Hand-in recorded on the Surrender Log (the paper slip) | `surrendered_by`, `surrenderer_id` (student number), `source` (student / staff / faculty), `item_description`, `room_id`, `staff_accepted_by`, `recovery_id` (the item it created), `surrendered_at` |
| `claims` | Owner's claim for an item | `recovery_id`, `user_id`, `claimant_name`, `university_id`, `contact`, `item_description` (owner's description), `status` (`pending` → `verified` by staff → `claimed` at hand-over, or `rejected`), `verified_by`, `webcam_snapshot` (photo at hand-over), `submitted_at`, `claimed_at` |

**Registered lab equipment (like the MLH304 keyboards) never becomes a Lost & Found item.** When a
keyboard is recovered, only the alert changes; nothing is written here. Only unregistered items
(things left behind) and hand-ins become claimable. That is why the field test wrote no rows here.

---

## 6. User profile database (`spotit_user_db`)

| Table | Columns |
|---|---|
| `user_profiles` | `user_id`, `name`, `email`, `phone`, `course`, `year_level`, `department`, `role`, `profile_pic` (path in `uploads/avatars/`), `created_at`, `updated_at` |
| `user_settings` | `user_id`, `settings_json`: the person's settings as one JSON object, e.g. `{"privacy_show_status": false}` (hidden from "Online now"), notification switches. Saved from Settings by `auth/save_settings.php`, which accepts only known setting names |

---

## 7. Community database (`spotit_community_db`)

| Table | One row per | Main columns |
|---|---|---|
| `forum_posts` | Social Feed post, or Lost & Found found-item post | `user_id`, `author_name`, `title`, `content`, `category` (`general`, `question`, `lost_item`, `found_item`), `item_location` (room code), `moderation_status` (found-item posts wait for admin approval), `upvotes`, `downvotes`, `score` (calculated), `comment_count`, `image1`/`image2` (photos), `seen_at`, `dropoff_at`, `received_recovery_id` (Lost & Found item created when it was received) |
| `forum_comments` | Comment on a post | `post_id`, `user_id`, `content`, `parent_comment_id` (reply), `is_removed` |
| `forum_votes` | One person's vote on one post or comment | `user_id`, `post_id` or `comment_id`, `vote_type` (1 up, −1 down). One vote per person per post |
| `forum_reports` | A report of a post | `post_id`, `reporter_id`, `reason`, `status` (open / upheld / dismissed), `reviewed_by` |
| `announcements` | Official announcement by an admin | `title`, `content`, `category`, `is_pinned`, `is_published`, `author_id` |
| `announcement_reads` | First time a person opened an announcement | `announcement_id`, `user_id`, `read_at` |
| `listing_handoffs` | Two students arranging a hand-over through a post | `post_id`, `poster_id`, `requester_id`, `status`, both confirmations |

---

## 8. What changed after the field test (2 December 2026)

- **Lights-off false alarms (#19, #20):** switching lights off darkened the desk *around* the
  keyboards as well as the keyboards. A removal never changes the surroundings. The detector now
  holds a zone as OCCLUDED while the desk around it has changed brightness by more than about a
  third (`LIGHT_SHIFT_MAX`). Measured on the field-test frames: lights off 0.56–0.95, the 22 real
  removals at most 0.22, limit 0.30.
- **Lights off, shown to people (Sab's idea):** when most zones of one camera change brightness
  at once (camera-wide shift ≥ 0.25; lights off measured 0.30–0.44, lights on ≤ 0.03, window-side daylight drift ≤ 0.14), that camera
  is "lights off": every zone on it is held, the video says LIGHTS OFF, the Room Cameras tile shows
  a banner that disappears by itself, and System Logs gets `lighting_changed` /
  `lighting_restored` lines. The window-side camera stays bright enough and keeps detecting.
- **Alerts closed too early (#19–#22):** the Room Cameras status poll closed open alerts whenever
  a zone was briefly "covered". Fixed 1 December; afterwards every mouse alert had its recovery
  log line and Snapshot B.

## 9. Where the evidence is

| What | Where |
|---|---|
| All rows above | The five databases on the test laptop (kept as they are for the presentation) |
| Snapshot A and B pictures | `uploads/snapshots/` (opened through the website, admins only) |
| Detector decisions, frame by frame | `C:\SPOTIT_Test_Backups\MLH304_2026-12-01\detection_metrics_MLH304.csv`, `logs\` |
| Every 2 s of what each camera saw | `C:\SPOTIT_Test_Backups\MLH304_2026-12-01\frames\` |
| Screen recordings | `C:\SPOTIT_Test_Backups\MLH304_2026-12-01\recordings\` |
| All alerts and recoveries with times | `C:\SPOTIT_Test_Backups\MLH304_2026-12-01\events.csv` |
