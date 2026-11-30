-- QLTK migration v6: document file versions
-- Run once in phpMyAdmin after migration v5 on the QLTK database.

CREATE TABLE IF NOT EXISTS document_files (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  revision VARCHAR(80) NOT NULL DEFAULT '',
  file_name VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(160) NOT NULL DEFAULT 'application/octet-stream',
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  uploaded_by INT UNSIGNED NOT NULL,
  uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_document_files_document (document_id, uploaded_at),
  KEY idx_document_files_drive_item (onedrive_item_id),
  CONSTRAINT fk_document_files_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_document_files_user FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
