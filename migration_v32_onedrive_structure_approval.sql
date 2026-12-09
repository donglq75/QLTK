-- QLTK migration v32: auditable CN -> GĐB -> System Admin OneDrive structure workflow.
-- Back up the database first. Run once after migration v31.
CREATE TABLE onedrive_structure_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  reason TEXT NOT NULL,
  structure_snapshot LONGTEXT NOT NULL,
  snapshot_sha256 CHAR(64) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'pending_director',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_comment TEXT NULL,
  executed_by INT UNSIGNED NULL,
  executed_at DATETIME NULL,
  execution_note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_odsr_project_status (project_id,status,created_at),
  KEY idx_odsr_status_created (status,created_at),
  KEY idx_odsr_requester (requested_by,created_at),
  CONSTRAINT fk_odsr_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_odsr_requester FOREIGN KEY (requested_by) REFERENCES users(id),
  CONSTRAINT fk_odsr_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id),
  CONSTRAINT fk_odsr_executor FOREIGN KEY (executed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
