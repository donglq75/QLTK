-- QLTK migration v27: per-user receipt tracking for internal coordination packages.
-- Run once before deploying the updated dashboard.php and released_products.php.
-- A recipient specialist's first open is acknowledged independently for each user.
CREATE TABLE IF NOT EXISTS design_release_recipient_reads (
  package_id BIGINT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  first_opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (package_id, user_id),
  KEY idx_release_recipient_reads_user (user_id, first_opened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
