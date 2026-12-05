-- QLTK migration v18: separate field progress reported in imported MPP from actual progress updates.
-- Run once in phpMyAdmin on the QLTK database before deploying the updated schedule.php.
-- Existing percent_complete values remain unchanged as imported MPP data.

ALTER TABLE project_schedule_tasks
  ADD COLUMN actual_percent_complete DECIMAL(5,2) NULL DEFAULT NULL AFTER percent_complete,
  ADD COLUMN actual_progress_at DATE NULL DEFAULT NULL AFTER actual_percent_complete;
