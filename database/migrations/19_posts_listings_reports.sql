-- ============================================================
-- S.P.O.T.-IT — Migration 19: Lost & Found listing details + Social Feed reports
-- Database: spotit_community_db            (2026-11-24, safe to re-run)
--
-- Lost & Found listings (forum_posts, category found_item) now carry what a
-- finder actually reports: the room (item_location, e.g. MLH305) and its floor
-- (derived from the room code), when the item was seen, when the finder will
-- bring it to the Dispensing Room, and 1–2 photos. Admin posts made for a
-- housekeeper's find can say the item is already at the Dispensing Room.
--
-- Social Feed posts can be reported by other users; admins review the reports
-- and either take the post down (forum_posts.is_removed = 1, reason kept in
-- moderation_note) or dismiss them. Nothing is deleted.
--
-- upvote_milestone records the last "your post reached N upvotes" notification
-- sent, so each milestone is announced once even if votes go up and down.
-- received_recovery_id links a listing to the spotit_lf_db.recovered_items row
-- created when staff receive the item at the Dispensing Room.
-- ============================================================
USE `spotit_community_db`;

ALTER TABLE `forum_posts`
  ADD COLUMN IF NOT EXISTS `item_floor`   varchar(60)  DEFAULT NULL COMMENT 'Floor label derived from the room code, e.g. 3rd Floor · MLH' AFTER `item_location`,
  ADD COLUMN IF NOT EXISTS `seen_at`      datetime     DEFAULT NULL COMMENT 'When the finder saw the item' AFTER `item_floor`,
  ADD COLUMN IF NOT EXISTS `dropoff_at`   datetime     DEFAULT NULL COMMENT 'When the finder will bring it to the Dispensing Room' AFTER `seen_at`,
  ADD COLUMN IF NOT EXISTS `at_dispensing` tinyint(1)  NOT NULL DEFAULT 0 COMMENT '1 = item already at the Dispensing Room (admin/housekeeper post)' AFTER `dropoff_at`,
  ADD COLUMN IF NOT EXISTS `image1`       varchar(200) DEFAULT NULL COMMENT 'File name in uploads/listings/' AFTER `at_dispensing`,
  ADD COLUMN IF NOT EXISTS `image2`       varchar(200) DEFAULT NULL COMMENT 'File name in uploads/listings/' AFTER `image1`,
  ADD COLUMN IF NOT EXISTS `received_recovery_id` int(11) DEFAULT NULL COMMENT 'spotit_lf_db.recovered_items row created on receipt' AFTER `image2`,
  ADD COLUMN IF NOT EXISTS `upvote_milestone` int(11) NOT NULL DEFAULT 0 COMMENT 'Last upvote milestone notified' AFTER `comment_count`;

CREATE TABLE IF NOT EXISTS `forum_reports` (
  `report_id`     int(11)      NOT NULL AUTO_INCREMENT,
  `post_id`       int(11)      NOT NULL,
  `reporter_id`   int(11)      NOT NULL COMMENT 'user_id from spotit_auth_db',
  `reporter_name` varchar(200) NOT NULL COMMENT 'Denormalized',
  `reason`        varchar(40)  NOT NULL COMMENT 'spam | harassment | false_info | inappropriate | other',
  `details`       varchar(500) DEFAULT NULL,
  `status`        enum('open','upheld','dismissed') NOT NULL DEFAULT 'open',
  `reviewed_by`   int(11)      DEFAULT NULL,
  `reviewed_at`   datetime     DEFAULT NULL,
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`report_id`),
  UNIQUE KEY `uq_post_reporter` (`post_id`, `reporter_id`),
  KEY `idx_status` (`status`),
  KEY `idx_post`   (`post_id`),
  CONSTRAINT `fk_report_post` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`post_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
