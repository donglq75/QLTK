-- QLTK migration v5: Project schedule and OneDrive folder structure
-- Run once in phpMyAdmin on the QLTK database.

ALTER TABLE projects
  ADD COLUMN onedrive_folder_url TEXT NULL;

ALTER TABLE documents
  ADD COLUMN onedrive_folder_url TEXT NULL;

CREATE TABLE IF NOT EXISTS project_schedules (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  source_filename VARCHAR(255) NOT NULL,
  source_title VARCHAR(255) NOT NULL DEFAULT '',
  source_hash CHAR(40) NOT NULL,
  source_start DATETIME NULL,
  source_finish DATETIME NULL,
  task_count INT UNSIGNED NOT NULL DEFAULT 0,
  link_count INT UNSIGNED NOT NULL DEFAULT 0,
  imported_by INT UNSIGNED NOT NULL,
  imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_schedule_project (project_id, imported_at),
  CONSTRAINT fk_schedule_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_user FOREIGN KEY (imported_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_schedule_tasks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  external_uid VARCHAR(40) NOT NULL,
  outline_number VARCHAR(80) NOT NULL DEFAULT '',
  outline_level INT UNSIGNED NOT NULL DEFAULT 0,
  task_name VARCHAR(500) NOT NULL,
  is_summary TINYINT(1) NOT NULL DEFAULT 0,
  start_at DATETIME NULL,
  finish_at DATETIME NULL,
  duration_text VARCHAR(80) NOT NULL DEFAULT '',
  percent_complete DECIMAL(5,2) NOT NULL DEFAULT 0,
  document_id INT UNSIGNED NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_schedule_task_uid (schedule_id, external_uid),
  KEY idx_schedule_task_order (schedule_id, sort_order),
  KEY idx_schedule_task_document (document_id),
  CONSTRAINT fk_schedule_task_schedule FOREIGN KEY (schedule_id) REFERENCES project_schedules(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_task_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_schedule_links (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  predecessor_uid VARCHAR(40) NOT NULL,
  successor_uid VARCHAR(40) NOT NULL,
  link_type VARCHAR(8) NOT NULL DEFAULT 'FS',
  lag_value BIGINT NOT NULL DEFAULT 0,
  KEY idx_schedule_link_predecessor (schedule_id, predecessor_uid),
  KEY idx_schedule_link_successor (schedule_id, successor_uid),
  CONSTRAINT fk_schedule_link_schedule FOREIGN KEY (schedule_id) REFERENCES project_schedules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
