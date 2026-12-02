-- ============================================================
-- S.P.O.T.-IT — Drop the duplicate raw-score columns from detections
-- File: database/migrations/15_drop_raw_scores.sql     (MONITOR db)
--
-- WHY (2026-11-23): `match_score` and `roi_change_pct` are the detector's two
-- raw signals, used only to calculate `confidence_score` (the percentage the
-- dashboard shows). auth/ingest_detection.php has always ALSO saved both inside
-- `confidence_factors` (the JSON breakdown of that calculation), so every
-- detection stored them twice. The columns are dropped; the values stay in
-- confidence_factors, and ms_detection_signals() (auth/service_bootstrap.php)
-- reads them from there for the pages and API that display them.
--
-- KEPT: confidence_score (the percentage), confidence_grade (HIGH/MEDIUM/LOW/
-- NOISE, used by the review workflow), confidence_factors (how the score was
-- reached, for the defense), and `deviation` (a column MySQL calculates from
-- live_count - baseline_count, so it stores nothing extra).
--
-- Rows written before confidence_factors existed get their two values copied
-- into it first, so nothing is lost. Safe to re-run.
-- ============================================================

USE `spotit_monitor_db`;

SET @has_cols := (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'detections'
                     AND COLUMN_NAME = 'match_score');
SET @backfill := IF(@has_cols > 0,
  'UPDATE detections
      SET confidence_factors = JSON_OBJECT(
            ''signals'', JSON_OBJECT(''match_score'', match_score,
                                    ''roi_change_pct'', roi_change_pct,
                                    ''deviation'', live_count - baseline_count),
            ''note'', ''signals copied from the old columns by migration 15'')
    WHERE confidence_factors IS NULL
       OR JSON_EXTRACT(confidence_factors, ''$.signals'') IS NULL',
  'SELECT 1');
PREPARE stmt FROM @backfill;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `detections`
  DROP COLUMN IF EXISTS `match_score`,
  DROP COLUMN IF EXISTS `roi_change_pct`;
