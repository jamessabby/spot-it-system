-- ============================================================
-- S.P.O.T.-IT — Student-to-student handoffs for Lost & Found listings
-- File: database/migrations/12_listing_handoffs.sql     (COMMUNITY db)
--
-- WHY (2026-11-22): student listings (forum_posts, category found_item |
-- lost_and_found) had no way to be settled. A student who recognised their
-- item in someone's "Found" post could only read it. One row per request:
--   requested -> accepted (poster agrees) -> completed (BOTH confirmed the
--   handover at the Dispensing Room)        or declined / cancelled.
-- Nothing is deleted; a completed handoff archives the listing.
-- Safe to re-run. Independent of migrations 01–11 (needs 10's forum_posts columns
-- only for the listing itself).
-- ============================================================

USE `spotit_community_db`;

CREATE TABLE IF NOT EXISTS `listing_handoffs` (
  `id`                     int(11)      NOT NULL AUTO_INCREMENT,
  `post_id`                int(11)      NOT NULL COMMENT 'forum_posts.post_id (the listing)',
  `poster_id`              int(11)      NOT NULL COMMENT 'listing author, user_id from spotit_auth_db',
  `requester_id`           int(11)      NOT NULL COMMENT 'student who responded, user_id from spotit_auth_db',
  `requester_name`         varchar(200) NOT NULL COMMENT 'Denormalized',
  `poster_name`            varchar(200) NOT NULL COMMENT 'Denormalized',
  `message`                text         NOT NULL COMMENT 'Description proving ownership / where it was found',
  `status`                 enum('requested','accepted','declined','cancelled','completed') NOT NULL DEFAULT 'requested',
  `poster_confirmed_at`    datetime     DEFAULT NULL,
  `requester_confirmed_at` datetime     DEFAULT NULL,
  `created_at`             datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             datetime     DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_post`      (`post_id`),
  KEY `idx_poster`    (`poster_id`),
  KEY `idx_requester` (`requester_id`),
  KEY `idx_status`    (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
