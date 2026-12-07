-- QLTK migration v21: capture package version and consultant in package-reference snapshots
-- Run once after migration v20. Back up the database first.
ALTER TABLE design_release_package_references
  ADD COLUMN snapshot_package_version VARCHAR(40) NOT NULL DEFAULT 'v1' AFTER snapshot_title,
  ADD COLUMN snapshot_consultant VARCHAR(255) NOT NULL DEFAULT '' AFTER snapshot_package_version;
