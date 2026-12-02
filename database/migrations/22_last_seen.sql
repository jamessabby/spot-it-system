-- ============================================================
-- S.P.O.T.-IT — Migration 22: "Online now" on the Social Feed
-- Database: spotit_auth_db                 (2026-11-30, safe to re-run)
--
-- users.last_seen_at: the last time a signed-in page of this account checked
-- in (auth/presence.php, every 30 s while a tab is visible). Someone counts as
-- online while it is under 90 s old. People who switch off "Show me in Online
-- now" (Settings > Privacy) are left out of the list.
-- ============================================================
USE `spotit_auth_db`;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `last_seen_at` datetime DEFAULT NULL COMMENT 'Last page check-in; online while under 90 s old' AFTER `last_login_at`,
  ADD INDEX IF NOT EXISTS `idx_last_seen` (`last_seen_at`);
