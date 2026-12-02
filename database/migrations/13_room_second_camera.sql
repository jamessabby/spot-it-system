-- ============================================================
-- S.P.O.T.-IT — Second camera per room
-- File: database/migrations/13_room_second_camera.sql     (MONITOR db)
--
-- WHY (2026-11-23): Room Setup's camera count is now 1 or 2, and a room set to
-- 2 stores the second Tapo's address and RTSP account. Same shape as the
-- existing camera_ip / camera_user / camera_pass (migration 05).
--
-- The detector still reads camera 1 only (auth/get_room_camera.php); these
-- columns hold camera 2 for the upcoming two-camera work. The one-camera-
-- per-enabled-room rule (ms_camera_ip_conflict) checks BOTH columns.
--
-- Run after 05_room_camera_columns.sql. Safe to re-run.
-- ============================================================

USE `spotit_monitor_db`;

ALTER TABLE `rooms`
  ADD COLUMN IF NOT EXISTS `camera2_ip`   varchar(45)  DEFAULT NULL COMMENT 'Second Tapo local IP (camera_count = 2)' AFTER `camera_pass`,
  ADD COLUMN IF NOT EXISTS `camera2_user` varchar(100) DEFAULT NULL COMMENT 'Second camera RTSP account username'  AFTER `camera2_ip`,
  ADD COLUMN IF NOT EXISTS `camera2_pass` varchar(100) DEFAULT NULL COMMENT 'Second camera RTSP account password'  AFTER `camera2_user`;

ALTER TABLE `rooms`
  ADD INDEX IF NOT EXISTS `idx_camera2_ip` (`camera2_ip`);
