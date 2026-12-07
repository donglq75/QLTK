-- QLTK migration v20: common release package identity fields
-- Run once after migration v19. Back up the database first.
-- Existing packages receive the default package version v1; consultant remains NULL
-- until an administrator updates legacy records where needed.

ALTER TABLE design_release_packages
  ADD COLUMN project_consultant_id INT UNSIGNED NULL AFTER project_stage_id,
  ADD COLUMN package_version VARCHAR(40) NOT NULL DEFAULT 'v1' AFTER project_consultant_id,
  ADD KEY idx_design_release_consultant (project_consultant_id);
