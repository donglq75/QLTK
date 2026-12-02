-- QLTK migration v10: retain original TVTK PDFs separately from split review pages.
-- Run once after migration v9. Back up the database first.

CREATE TABLE document_submission_sources (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  submission_group_key CHAR(36) NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  source_name VARCHAR(255) NOT NULL DEFAULT '',
  file_name VARCHAR(255) NOT NULL DEFAULT '',
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  file_sha256 CHAR(64) NOT NULL DEFAULT '',
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  onedrive_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  uploaded_by INT UNSIGNED NULL,
  uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_submission_source_group (submission_group_key),
  KEY idx_submission_sources_project (project_id, uploaded_at),
  CONSTRAINT fk_submission_sources_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_submission_sources_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
