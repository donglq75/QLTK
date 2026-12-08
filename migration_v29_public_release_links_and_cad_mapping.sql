-- QLTK migration v29: public release links and PDF/CAD snapshot mapping.
-- Back up the database first. Run once after migration v28.
-- Existing editable files uploaded with a PDF are copied into the release snapshot.

ALTER TABLE design_release_packages
  ADD COLUMN public_token_hash CHAR(64) NULL,
  ADD COLUMN public_link_created_at DATETIME NULL,
  ADD COLUMN public_link_revoked_at DATETIME NULL,
  ADD UNIQUE KEY uq_design_release_public_token (public_token_hash);

CREATE TABLE IF NOT EXISTS design_release_package_item_files (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_item_id INT UNSIGNED NOT NULL,
  document_file_id INT UNSIGNED NOT NULL,
  source_editable_id BIGINT UNSIGNED NULL,
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_permission_id VARCHAR(180) NOT NULL DEFAULT '',
  public_share_url TEXT NULL,
  file_role VARCHAR(20) NOT NULL DEFAULT 'other',
  snapshot_file_name VARCHAR(255) NOT NULL DEFAULT '',
  snapshot_onedrive_url TEXT NULL,
  snapshot_revision VARCHAR(80) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_release_item_file_source (package_item_id, document_file_id, source_editable_id),
  KEY idx_release_item_files_item (package_item_id),
  KEY idx_release_item_files_drive_item (onedrive_item_id),
  CONSTRAINT fk_release_item_files_item FOREIGN KEY (package_item_id)
    REFERENCES design_release_package_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_release_item_files_document_file FOREIGN KEY (document_file_id)
    REFERENCES document_files(id) ON DELETE RESTRICT,
  CONSTRAINT fk_release_item_files_editable FOREIGN KEY (source_editable_id)
    REFERENCES document_file_editables(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Primary PDF/source file for each existing package item.
INSERT IGNORE INTO design_release_package_item_files
  (package_item_id, document_file_id, source_editable_id, onedrive_item_id, file_role,
   snapshot_file_name, snapshot_onedrive_url, snapshot_revision)
SELECT i.id, i.document_file_id, NULL, COALESCE(df.onedrive_item_id,''),
  CASE
    WHEN LOWER(SUBSTRING_INDEX(i.snapshot_file_name,'.',-1)) IN ('dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs') THEN 'cad'
    WHEN LOWER(SUBSTRING_INDEX(i.snapshot_file_name,'.',-1))='pdf' THEN 'pdf'
    ELSE 'other'
  END,
  i.snapshot_file_name, i.snapshot_onedrive_url, i.snapshot_revision
FROM design_release_package_items i
JOIN document_files df ON df.id=i.document_file_id;

-- CAD/BIM/editable files already attached to each immutable PDF version.
INSERT IGNORE INTO design_release_package_item_files
  (package_item_id, document_file_id, source_editable_id, onedrive_item_id, file_role,
   snapshot_file_name, snapshot_onedrive_url, snapshot_revision)
SELECT i.id, i.document_file_id, e.id, COALESCE(e.onedrive_item_id,''),
  CASE
    WHEN LOWER(e.file_extension) IN ('dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs') THEN 'cad'
    ELSE 'other'
  END,
  e.file_name, e.onedrive_url, i.snapshot_revision
FROM design_release_package_items i
JOIN document_file_editables e ON e.document_file_id=i.document_file_id;
