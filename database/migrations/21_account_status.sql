-- ============================================================
-- S.P.O.T.-IT — Migration 21: account status for User Management
-- Database: spotit_auth_db                 (2026-11-27, safe to re-run)
--
-- is_active alone could not tell an archived account from a banned one.
--   active    can sign in
--   archived  cannot sign in; everything kept; an admin can restore it
--             (also what a user's own "Delete account" does)
--   banned    cannot sign in; reason required; an admin can lift it
--   deleted   personal data erased (name, email, ID, password); the row stays
--             because claims, posts and notifications in other service
--             databases point at it, and claims are an audit record (§3c)
-- is_active is kept equal to (account_status = 'active') by the application,
-- so every existing sign-in check keeps working unchanged.
-- ============================================================
USE `spotit_auth_db`;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `account_status` enum('active','archived','banned','deleted') NOT NULL DEFAULT 'active' AFTER `is_active`,
  ADD COLUMN IF NOT EXISTS `status_reason`  varchar(255) DEFAULT NULL COMMENT 'Why it was archived / banned / deleted' AFTER `account_status`,
  ADD COLUMN IF NOT EXISTS `status_by`      int(11)      DEFAULT NULL COMMENT 'Admin user id who changed the status' AFTER `status_reason`,
  ADD COLUMN IF NOT EXISTS `status_at`      datetime     DEFAULT NULL AFTER `status_by`,
  ADD INDEX IF NOT EXISTS `idx_account_status` (`account_status`);

-- Accounts already switched off (a user's own "Delete account") become archived.
UPDATE `users` SET `account_status` = 'archived', `status_reason` = COALESCE(`status_reason`, 'Closed by its owner')
 WHERE `is_active` = 0 AND `account_status` = 'active';
