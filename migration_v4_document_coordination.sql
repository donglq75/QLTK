-- QLTK migration v4: liên kết phối hợp giữa các bản vẽ theo revision
-- Chạy một lần trong phpMyAdmin trên database QLTK. Không tác động các bảng WordPress.

CREATE TABLE IF NOT EXISTS document_coordination_links (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  source_document_id INT UNSIGNED NOT NULL,
  source_revision VARCHAR(80) NOT NULL DEFAULT '',
  reference_document_id INT UNSIGNED NOT NULL,
  reference_revision VARCHAR(80) NOT NULL DEFAULT '',
  status ENUM('pending','confirmed','not_affected','needs_update') NOT NULL DEFAULT 'pending',
  note TEXT NULL,
  review_note TEXT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_coord_project (project_id),
  KEY idx_coord_source (source_document_id),
  KEY idx_coord_reference (reference_document_id),
  CONSTRAINT fk_coord_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_coord_source FOREIGN KEY (source_document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_coord_reference FOREIGN KEY (reference_document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_coord_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
