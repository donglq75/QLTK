-- QLTK migration v43: per-discipline decision tracking for shared release-package updates.
-- Run once after migration v42. Back up the database first.
-- Existing package snapshots, released files and public links are not modified.

ALTER TABLE design_release_package_discipline_progress
  ADD COLUMN update_decision VARCHAR(20) NULL AFTER status,
  ADD COLUMN decision_by INT UNSIGNED NULL AFTER completed_at,
  ADD COLUMN decision_at DATETIME NULL AFTER decision_by,
  ADD KEY idx_release_package_discipline_update_decision (package_id, update_decision);
