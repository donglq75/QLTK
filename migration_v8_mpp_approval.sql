-- QLTK migration v8: MPP/WBS governance and canonical project masters
-- Run once after migration v7. Back up the database first.

ALTER TABLE project_schedules
  ADD COLUMN approval_status ENUM('draft','pending_approval','approved','rejected') NOT NULL DEFAULT 'approved',
  ADD COLUMN submitted_by INT UNSIGNED NULL,
  ADD COLUMN submitted_at DATETIME NULL,
  ADD COLUMN approved_by INT UNSIGNED NULL,
  ADD COLUMN approved_at DATETIME NULL,
  ADD COLUMN approval_note TEXT NULL,
  ADD KEY idx_schedule_approval (project_id, approval_status, imported_at),
  ADD CONSTRAINT fk_schedule_submitted_by FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_schedule_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE project_wbs_mappings
  MODIFY target_type ENUM('area','building','stage','discipline','consultant','contractor','unclassified') NOT NULL DEFAULT 'unclassified';

CREATE TABLE IF NOT EXISTS project_consultants (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(190) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  source_schedule_id INT UNSIGNED NULL,
  source_task_uid VARCHAR(80) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_consultant_code (project_id,code),
  KEY idx_project_consultants_project (project_id),
  CONSTRAINT fk_project_consultants_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_contractors (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(190) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  source_schedule_id INT UNSIGNED NULL,
  source_task_uid VARCHAR(80) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_contractor_code (project_id,code),
  KEY idx_project_contractors_project (project_id),
  CONSTRAINT fk_project_contractors_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_schedule_approval_events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  event_key ENUM('submitted','approved','rejected') NOT NULL,
  actor_id INT UNSIGNED NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_schedule_approval_event (schedule_id, created_at),
  CONSTRAINT fk_schedule_approval_event_schedule FOREIGN KEY (schedule_id) REFERENCES project_schedules(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_approval_event_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
