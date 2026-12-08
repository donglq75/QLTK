-- QLTK migration v29: public package links and PDF/CAD file mapping.
-- Back up the database before running. Run once after migration v28.
ALTER TABLE design_release_packages
  ADD COLUMN public_token_hash CHAR(64) NULL,
  ADD COLUMN public_link_created_at DATETIME NULL,
  ADD COLUMN public_link_revoked_at DATETIME NULL,
  ADD UNIQUE KEY uq_design_release_public_token (public_token_hash);

CREATE TABLE IF NOT EXISTS design_release_package_item_files (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_item_id INT UNSIGNED NOT NULL,
  document_file_id INT UNSIGNED NULL,
  file_role VARCHAR(20) NOT NULL DEFAULT 'other',
  snapshot_file_name VARCHAR(255) NOT NULL DEFAULT '',
  snapshot_onedrive_url TEXT NULL,
  snapshot_revision VARCHAR(80) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_release_item_source_file (package_item_id, document_file_id),
  KEY idx_release_item_files_item (package_item_id),
  CONSTRAINT fk_release_item_files_item FOREIGN KEY (package_item_id)
    REFERENCES design_release_package_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_release_item_files_source FOREIGN KEY (document_file_id)
    REFERENCES document_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve every existing package's primary file as its first downloadable file.
INSERT IGNORE INTO design_release_package_item_files
  (package_item_id, document_file_id, file_role, snapshot_file_name, snapshot_onedrive_url, snapshot_revision)
SELECT i.id, i.document_file_id,
  CASE
    WHEN LOWER(SUBSTRING_INDEX(i.snapshot_file_name,'.',-1)) IN ('dwg','dxf','dgn','rvt','rfa','ifc','skp','pln') THEN 'cad'
    WHEN LOWER(SUBSTRING_INDEX(i.snapshot_file_name,'.',-1))='pdf' THEN 'pdf'
    ELSE 'other'
  END,
  i.snapshot_file_name, i.snapshot_onedrive_url, i.snapshot_revision
FROM design_release_package_items i;
