-- ============================================================
-- S.P.O.T.-IT — Which camera a zone / event belongs to
-- File: database/migrations/14_camera_no.sql     (MONITOR db)
--
-- WHY (2026-11-23): a room may have two cameras (migration 13):
--   camera 1 = LEFT side of the room, camera 2 = RIGHT side.
-- Each registered inspection zone has exactly ONE designated camera, and each
-- detection event records the camera that raised it, so both cameras' events
-- sit in the room's one history and can be filtered by side.
--
-- DEFAULT 1 means every existing row, and every single-camera room, reads as
-- camera 1 — nothing about current rooms changes. No data is rewritten.
-- Run after 13_room_second_camera.sql. Safe to re-run.
-- ============================================================

USE `spotit_monitor_db`;

ALTER TABLE `detections`
  ADD COLUMN IF NOT EXISTS `camera_no` tinyint(1) NOT NULL DEFAULT 1
    COMMENT '1 = camera 1 / LEFT, 2 = camera 2 / RIGHT (migration 14)' AFTER `object_zone`;

ALTER TABLE `registered_lab_items`
  ADD COLUMN IF NOT EXISTS `camera_no` tinyint(1) NOT NULL DEFAULT 1
    COMMENT 'Designated camera for this zone: 1 = LEFT, 2 = RIGHT (migration 14)' AFTER `roi_label`;

ALTER TABLE `detections`           ADD INDEX IF NOT EXISTS `idx_camera` (`camera_no`);
ALTER TABLE `registered_lab_items` ADD INDEX IF NOT EXISTS `idx_room_camera` (`room_id`, `camera_no`);
