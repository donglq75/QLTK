-- QLTK migration v17: audit log for direct MPP schedule changes
-- Run once in phpMyAdmin on the QLTK database before deploying the updated schedule.php.

CREATE TABLE IF NOT EXISTS project_schedule_change_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  schedule_id INT UNSIGNED NOT NULL,
  source_schedule_id INT UNSIGNED NOT NULL,
  task_uid VARCHAR(40) NOT NULL,
  task_name VARCHAR(500) NOT NULL,
  changed_by INT UNSIGNED NOT NULL,
  changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  change_reason TEXT NOT NULL,
  before_json MEDIUMTEXT NOT NULL,
  after_json MEDIUMTEXT NOT NULL,
  KEY idx_schedule_change_project_time (project_id, changed_at),
  KEY idx_schedule_change_task (project_id, task_uid, changed_at),
  KEY idx_schedule_change_version (schedule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
