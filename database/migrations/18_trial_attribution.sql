-- ============================================================
-- S.P.O.T.-IT — Test trials know their room / camera / zone; 1 camera by default
-- File: database/migrations/18_trial_attribution.sql     (MONITOR db)
--
-- WHY (2026-11-23, dual-camera lab testing):
--  1. accuracy_trials recorded only expected/detected/classification, so the
--     50-100 planned lab trials could not be split by room, camera (LEFT/RIGHT),
--     registered zone or test scenario. Added as NULLABLE columns: every
--     existing row (the DESK sandbox trials) stays valid and reads as
--     "sandbox / unattributed". TP / TN / FP / FN are unchanged.
--       room_id       which room the trial was run in (NULL = sandbox)
--       camera_no     1 = LEFT, 2 = RIGHT (NULL = one-camera room / sandbox)
--       roi_label     the registered zone tested (e.g. L_KEYBOARD_01)
--       scenario      what was done: removal, return, occlusion_present,
--                     occlusion_removed, nudge, no_change, other
--       response_sec  seconds from the action to the detector's verdict (optional)
--     An OCCLUDED-only outcome is not forced into TP/TN/FP/FN: the trial is
--     scored on its final present/absent verdict, and the scenario says an
--     occlusion was involved.
--  2. rooms.camera_count defaulted to 2 in the database while the app (Room
--     Setup, ms_room_form_input) defaults to 1. New rows now default to 1.
--     Existing rooms keep their configured value.
--
-- Safe to re-run.
-- ============================================================

USE `spotit_monitor_db`;

ALTER TABLE `accuracy_trials`
  ADD COLUMN IF NOT EXISTS `room_id`      varchar(20)  DEFAULT NULL COMMENT 'Room tested (NULL = DESK sandbox / legacy)' AFTER `trial_timestamp`,
  ADD COLUMN IF NOT EXISTS `camera_no`    tinyint(1)   DEFAULT NULL COMMENT '1 = LEFT, 2 = RIGHT (NULL = single camera / sandbox)' AFTER `room_id`,
  ADD COLUMN IF NOT EXISTS `roi_label`    varchar(150) DEFAULT NULL COMMENT 'Registered zone tested' AFTER `camera_no`,
  ADD COLUMN IF NOT EXISTS `scenario`     varchar(40)  DEFAULT NULL COMMENT 'removal | return | occlusion_present | occlusion_removed | nudge | no_change | other' AFTER `roi_label`,
  ADD COLUMN IF NOT EXISTS `response_sec` decimal(6,2) DEFAULT NULL COMMENT 'Seconds from action to verdict (optional)' AFTER `classification`;

ALTER TABLE `accuracy_trials` ADD INDEX IF NOT EXISTS `idx_trial_room_cam` (`room_id`, `camera_no`);

ALTER TABLE `rooms` MODIFY COLUMN `camera_count` tinyint(4) NOT NULL DEFAULT 1;
