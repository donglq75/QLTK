-- QLTK migration v23: notification preferences per project directory member
-- Run once after migration v22. Preferences are scoped to a project member.
CREATE TABLE IF NOT EXISTS project_notification_preferences (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  event_key VARCHAR(50) NOT NULL,
  channel_key ENUM('in_app','email') NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_notification_member_event_channel (member_id,event_key,channel_key),
  KEY idx_project_notification_project_member (project_id,member_id,enabled),
  KEY idx_project_notification_event_channel (project_id,event_key,channel_key,enabled),
  CONSTRAINT fk_project_notification_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_notification_member FOREIGN KEY (member_id) REFERENCES project_directory_members(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_notification_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_notification_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
