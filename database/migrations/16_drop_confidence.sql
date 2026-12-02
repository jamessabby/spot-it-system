-- ============================================================
-- S.P.O.T.-IT — Remove the per-detection confidence score
-- File: database/migrations/16_drop_confidence.sql     (MONITOR db)
--
-- WHY (2026-11-23, Sab's decision): every detection carried a 0-100
-- "confidence" (confidence_score), its band (confidence_grade: HIGH/MEDIUM/
-- LOW/NOISE) and the JSON working behind it (confidence_factors). It was a
-- weighted heuristic, not a measured probability, and the detector's own
-- states (present / missing / occluded) already say what happened.
--
-- How well the system works is now measured by TESTING instead: each test is
-- one row in accuracy_trials (TP / TN / FP / FN), and accuracy = correct / all
-- (e.g. 67 correct out of 100 trials = 67%). Shown in Desk Sandbox and Analytics.
--
-- KEPT: validation_status / validated_by / validated_at — a person's review of
-- a detection (Verified / False Alarm / Needs Review). Not a score.
--
-- Run after 15_drop_raw_scores.sql. Safe to re-run.
-- ============================================================

USE `spotit_monitor_db`;

ALTER TABLE `detections`
  DROP INDEX IF EXISTS `idx_confidence`,
  DROP INDEX IF EXISTS `idx_confidence_grade`;

ALTER TABLE `detections`
  DROP COLUMN IF EXISTS `confidence_score`,
  DROP COLUMN IF EXISTS `confidence_grade`,
  DROP COLUMN IF EXISTS `confidence_factors`;
