-- QLTK migration v45: record each discipline's planned duration and scope note
-- for release-package update decisions. Run once after v44; back up first.
ALTER TABLE design_release_package_discipline_progress
  ADD COLUMN expected_days SMALLINT UNSIGNED NULL AFTER decision_at,
  ADD COLUMN decision_notes VARCHAR(2000) NOT NULL DEFAULT '' AFTER expected_days;
