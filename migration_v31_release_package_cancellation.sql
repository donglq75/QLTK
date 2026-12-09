-- QLTK migration v31: auditable cancellation proposals for unreleased design release packages.
-- Back up the database first. Run once after migration v30.
-- Released packages remain immutable and cannot be cancelled.

CREATE TABLE design_release_package_cancellations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  reason TEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_comment TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_release_cancel_package_status (package_id, status, id),
  KEY idx_release_cancel_requester (requested_by, created_at),
  KEY idx_release_cancel_reviewer (reviewed_by, reviewed_at),
  CONSTRAINT fk_release_cancel_package
    FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
