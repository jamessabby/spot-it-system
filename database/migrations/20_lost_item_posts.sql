-- ============================================================
-- S.P.O.T.-IT — Migration 20: "Lost item" posts on the Social Feed
-- Database: spotit_community_db            (2026-11-27, safe to re-run)
--
-- A student who lost something posts it on the Social Feed as a "Lost item"
-- (category lost_item). The post may name the last room they left it in, kept
-- in the existing item_location column ('UNKNOWN' = "I don't remember"), so it
-- can be listed on that room's Alerts page beside the CCTV events.
-- Feed posts publish at once (no review), like general posts and questions.
-- Only the list of allowed categories changes; no data is touched.
-- ============================================================
USE `spotit_community_db`;

ALTER TABLE `forum_posts`
  MODIFY COLUMN `category` enum('lost_and_found','found_item','general','question','detection_thread','lost_item')
    NOT NULL DEFAULT 'general';
