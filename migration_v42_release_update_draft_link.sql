-- QLTK migration v42: link package update assessments to the generated draft package.
-- Run once after migration v41. Back up the database first.
-- Existing released package snapshots and public links are not modified.

ALTER TABLE design_release_update_assessments
  ADD COLUMN update_package_id INT UNSIGNED NULL AFTER notes,
  ADD KEY idx_release_update_assessment_update_package (update_package_id);
