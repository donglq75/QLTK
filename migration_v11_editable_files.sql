-- QLTK migration v11: link editable/source files to each immutable drawing version.
-- Run once after migration v10. Back up the database first.
-- Existing PDF versions remain unchanged; editable files are optional and may be multiple per version.

CREATE TABLE document_file_editables (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_file_id BIGINT UNSIGNED NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  original_filename VARCHAR(255) NOT NULL DEFAULT '',
  file_extension VARCHAR(20) NOT NULL DEFAULT '',
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(160) NOT NULL DEFAULT 'application/octet-stream',
  file_sha256 CHAR(64) NOT NULL DEFAULT '',
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  by_tvtk_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  official_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  archive_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  uploaded_by INT UNSIGNED NULL,
  uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_document_file_editables_version (document_file_id, id),
  KEY idx_document_file_editables_item (onedrive_item_id),
  CONSTRAINT fk_document_file_editables_version FOREIGN KEY (document_file_id)
    REFERENCES document_files(id) ON DELETE CASCADE,
  CONSTRAINT fk_document_file_editables_user FOREIGN KEY (uploaded_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
