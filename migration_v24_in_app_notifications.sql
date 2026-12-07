-- QLTK migration v24: in-app notification inbox
-- Run once after migration v23. Does not alter workflow or email delivery.
CREATE TABLE IF NOT EXISTS project_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  event_key VARCHAR(50) NOT NULL,
  title VARCHAR(220) NOT NULL,
  body TEXT NOT NULL,
  target_url VARCHAR(500) NOT NULL,
  source_type VARCHAR(40) NOT NULL DEFAULT '',
  source_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at DATETIME NULL,
  KEY idx_project_notifications_inbox (user_id, read_at, created_at, id),
  KEY idx_project_notifications_project (project_id, created_at),
  KEY idx_project_notifications_source (source_type, source_id),
  CONSTRAINT fk_project_notifications_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
