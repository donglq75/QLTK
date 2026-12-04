-- QLTK migration v15: released-package references with immutable package snapshots
-- Run once after migration v14. Back up the database first.
CREATE TABLE design_release_package_references (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  referenced_package_id INT UNSIGNED NOT NULL,
  snapshot_package_code VARCHAR(100) NOT NULL,
  snapshot_title VARCHAR(255) NOT NULL,
  snapshot_purpose VARCHAR(80) NOT NULL DEFAULT '',
  snapshot_discipline VARCHAR(140) NOT NULL DEFAULT '',
  snapshot_design_stage VARCHAR(100) NOT NULL DEFAULT '',
  snapshot_scope TEXT NULL,
  snapshot_basis_notes TEXT NULL,
  snapshot_released_at DATETIME NULL,
  snapshot_items_json LONGTEXT NULL,
  relationship_note VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_design_release_package_reference (package_id, referenced_package_id),
  KEY idx_design_release_package_ref_source (referenced_package_id),
  CONSTRAINT fk_design_release_package_ref_owner FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_design_release_package_ref_source FOREIGN KEY (referenced_package_id) REFERENCES design_release_packages(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
