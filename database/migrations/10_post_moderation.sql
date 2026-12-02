-- ============================================================
-- S.P.O.T.-IT — Post moderation + item listings
-- File: database/migrations/10_post_moderation.sql      (COMMUNITY db)
--
-- WHY (2026-11-22): Lost & Found now has student "item listings" ("I found
-- something" / "I lost something") separate from Social Feed posts. They
-- reuse forum_posts with the categories that already existed for this
-- (found_item, lost_and_found) — no new table, no duplicated rows — but a
-- listing must be reviewed by an admin before other students see it.
--
--   moderation_status  pending → approved | rejected ; approved → archived
--                      DEFAULT 'approved' so every existing post stays visible
--                      and Social Feed posts keep publishing immediately.
--   moderated_by/_at   who decided, when (audit)
--   moderation_note    reason shown to the author on rejection
--   item_location      where the item was found / last seen (listings only)
--
-- Nothing is deleted by moderation: reject and archive only change the status.
-- Safe to re-run (IF NOT EXISTS). Independent of migrations 01–09.
-- ============================================================

USE `spotit_community_db`;

ALTER TABLE `forum_posts`
  ADD COLUMN IF NOT EXISTS `moderation_status` enum('pending','approved','rejected','archived')
      NOT NULL DEFAULT 'approved' AFTER `is_removed`,
  ADD COLUMN IF NOT EXISTS `moderated_by`    int(11)      DEFAULT NULL AFTER `moderation_status`,
  ADD COLUMN IF NOT EXISTS `moderated_at`    datetime     DEFAULT NULL AFTER `moderated_by`,
  ADD COLUMN IF NOT EXISTS `moderation_note` varchar(300) DEFAULT NULL AFTER `moderated_at`,
  ADD COLUMN IF NOT EXISTS `item_location`   varchar(120) DEFAULT NULL AFTER `moderation_note`,
  ADD INDEX  IF NOT EXISTS `idx_moderation` (`moderation_status`);
