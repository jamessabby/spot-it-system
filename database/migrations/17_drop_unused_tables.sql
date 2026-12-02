-- ============================================================
-- S.P.O.T.-IT — Drop four tables nothing uses
-- File: database/migrations/17_drop_unused_tables.sql   (AUTH + COMMUNITY dbs)
--
-- WHY (2026-11-23, cleanup asked for by Sab). Each was checked before removal:
-- empty, no foreign keys, and no code that reads it.
--   spotit_auth_db.microsoft_tokens       never written: Microsoft sign-in
--                                          stores no tokens (it signs the user in
--                                          and discards them).
--   spotit_auth_db.sessions               never written: PHP keeps sessions in
--                                          its own files. logout.php only ran a
--                                          DELETE against it (removed).
--   spotit_auth_db.user_activity          written by get_announcements.php but
--                                          read nowhere (the unread badges use
--                                          announcement_reads, migration 11).
--   spotit_community_db.announcement_views  replaced by announcement_reads.
--
-- Migration 01 still creates user_activity / announcement_views for an old
-- database; this one removes them again. Safe to re-run.
-- ============================================================

USE `spotit_auth_db`;
DROP TABLE IF EXISTS `microsoft_tokens`;
DROP TABLE IF EXISTS `sessions`;
DROP TABLE IF EXISTS `user_activity`;

USE `spotit_community_db`;
DROP TABLE IF EXISTS `announcement_views`;
