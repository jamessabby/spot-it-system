-- ============================================================
-- S.P.O.T.-IT — Per-announcement read receipts
-- File: database/migrations/11_announcement_reads.sql     (COMMUNITY db)
--
-- WHY (2026-11-22): "opening an announcement marks it read" needs to know WHICH
-- announcements a user opened. The old approach (auth db
-- user_activity.last_viewed_announcements) was only written by an endpoint the
-- page never called, so the unread badge never cleared. One row per
-- (user, announcement) the first time they open it; view_count on
-- announcements is incremented at the same moment, so admin view counts are
-- real unique-reader counts.
-- Safe to re-run. Independent of migrations 01–10.
-- ============================================================

USE `spotit_community_db`;

CREATE TABLE IF NOT EXISTS `announcement_reads` (
  `announcement_id` int(11)  NOT NULL,
  `user_id`         int(11)  NOT NULL COMMENT 'user_id from spotit_auth_db',
  `read_at`         datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`announcement_id`, `user_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
