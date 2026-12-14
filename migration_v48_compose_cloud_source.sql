-- OneDrive cloud-file provenance for Compose Draft pages.
-- Run once before deploying the matching application code.
CREATE TABLE IF NOT EXISTS compose_cloud_source_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id INT UNSIGNED NOT NULL,
  draft_page_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  provider VARCHAR(32) NOT NULL DEFAULT 'onedrive',
  source_item_id VARCHAR(512) NOT NULL,
  source_name VARCHAR(255) NOT NULL,
  source_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  source_modified_at DATETIME NULL,
  selected_at DATETIME NOT NULL,
  copied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_compose_cloud_source_page (draft_page_id),
  KEY idx_compose_cloud_source_draft (draft_id),
  KEY idx_compose_cloud_source_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
