-- QLTK migration v7: project structure, many-to-many MPP links, user assignments and document review foundation
-- Run once after migration v6. Back up the database first.

CREATE TABLE project_stages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  stage_code VARCHAR(60) NOT NULL,
  stage_name VARCHAR(160) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  source_schedule_id INT UNSIGNED NULL,
  source_task_uid VARCHAR(80) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_stage_code (project_id, stage_code),
  KEY idx_project_stages_project (project_id, sort_order),
  CONSTRAINT fk_project_stages_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_user_roles (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NULL,
  role_key ENUM('specialist','project_lead','director') NOT NULL,
  discipline_id INT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_project_user_roles_user (user_id, active),
  KEY idx_project_user_roles_project (project_id, role_key, discipline_id, active),
  CONSTRAINT fk_project_user_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_user_roles_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_user_roles_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_wbs_mappings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_task_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  target_type ENUM('area','building','stage','discipline','unclassified') NOT NULL DEFAULT 'unclassified',
  target_id INT UNSIGNED NULL,
  target_code VARCHAR(80) NOT NULL DEFAULT '',
  target_name VARCHAR(200) NOT NULL DEFAULT '',
  parent_code VARCHAR(80) NOT NULL DEFAULT '',
  mapping_status ENUM('suggested','confirmed','ignored') NOT NULL DEFAULT 'suggested',
  mapping_note VARCHAR(500) NOT NULL DEFAULT '',
  confirmed_by INT UNSIGNED NULL,
  confirmed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_wbs_mapping_task (schedule_task_id),
  KEY idx_wbs_mapping_project (project_id, target_type, mapping_status),
  CONSTRAINT fk_wbs_mapping_task FOREIGN KEY (schedule_task_id) REFERENCES project_schedule_tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_wbs_mapping_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_wbs_mapping_user FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_schedule_task_documents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_task_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  linked_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_task_document (schedule_task_id, document_id),
  KEY idx_task_documents_document (document_id),
  CONSTRAINT fk_task_documents_task FOREIGN KEY (schedule_task_id) REFERENCES project_schedule_tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_task_documents_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_task_documents_user FOREIGN KEY (linked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE document_files
  ADD COLUMN review_status ENUM('legacy_approved','pending_lead','pending_director','approved','rejected_lead','rejected_director') NOT NULL DEFAULT 'legacy_approved',
  ADD COLUMN is_current TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN review_note TEXT NULL,
  ADD COLUMN reviewed_by INT UNSIGNED NULL,
  ADD COLUMN reviewed_at DATETIME NULL,
  ADD COLUMN pending_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  ADD COLUMN official_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  ADD COLUMN archive_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  ADD KEY idx_document_files_review (review_status, uploaded_at),
  ADD KEY idx_document_files_current (document_id, is_current);

-- Preserve the latest already-uploaded file as the current legacy version.
UPDATE document_files f
JOIN (
  SELECT document_id, MAX(id) AS latest_id
  FROM document_files
  GROUP BY document_id
) x ON x.latest_id = f.id
SET f.is_current = 1
WHERE f.review_status = 'legacy_approved';


ALTER TABLE documents
  ADD COLUMN project_area_id INT UNSIGNED NULL,
  ADD COLUMN project_building_id INT UNSIGNED NULL,
  ADD COLUMN project_stage_id INT UNSIGNED NULL,
  ADD COLUMN discipline_id INT UNSIGNED NULL,
  ADD KEY idx_documents_project_area (project_area_id),
  ADD KEY idx_documents_project_building (project_building_id),
  ADD KEY idx_documents_project_stage (project_stage_id),
  ADD KEY idx_documents_discipline (discipline_id),
  ADD CONSTRAINT fk_documents_project_area FOREIGN KEY (project_area_id) REFERENCES project_areas(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_project_building FOREIGN KEY (project_building_id) REFERENCES project_buildings(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_project_stage FOREIGN KEY (project_stage_id) REFERENCES project_stages(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id) ON DELETE SET NULL;

CREATE TABLE document_file_reviews (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_file_id INT UNSIGNED NOT NULL,
  review_stage ENUM('project_lead','director') NOT NULL,
  decision ENUM('approved','rejected') NOT NULL,
  reviewer_id INT UNSIGNED NOT NULL,
  comments TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_file_reviews_file (document_file_id, created_at),
  CONSTRAINT fk_file_reviews_file FOREIGN KEY (document_file_id) REFERENCES document_files(id) ON DELETE CASCADE,
  CONSTRAINT fk_file_reviews_user FOREIGN KEY (reviewer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_file_events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_file_id INT UNSIGNED NOT NULL,
  event_key VARCHAR(60) NOT NULL,
  from_status VARCHAR(40) NOT NULL DEFAULT '',
  to_status VARCHAR(40) NOT NULL DEFAULT '',
  actor_id INT UNSIGNED NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_file_events_file (document_file_id, created_at),
  CONSTRAINT fk_file_events_file FOREIGN KEY (document_file_id) REFERENCES document_files(id) ON DELETE CASCADE,
  CONSTRAINT fk_file_events_user FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_notifications (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  recipient_email VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  delivery_status ENUM('sent','failed','skipped') NOT NULL DEFAULT 'failed',
  error_text VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_notifications_user (user_id, created_at),
  KEY idx_email_notifications_status (delivery_status, created_at),
  CONSTRAINT fk_email_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional normalized links from the document catalog to MPP-derived structure.
ALTER TABLE documents
  ADD COLUMN project_area_id INT UNSIGNED NULL,
  ADD COLUMN project_building_id INT UNSIGNED NULL,
  ADD COLUMN project_stage_id INT UNSIGNED NULL,
  ADD COLUMN discipline_id INT UNSIGNED NULL,
  ADD KEY idx_documents_project_area (project_area_id),
  ADD KEY idx_documents_project_building (project_building_id),
  ADD KEY idx_documents_project_stage (project_stage_id),
  ADD KEY idx_documents_discipline (discipline_id),
  ADD CONSTRAINT fk_documents_project_area FOREIGN KEY (project_area_id) REFERENCES project_areas(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_project_building FOREIGN KEY (project_building_id) REFERENCES project_buildings(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_project_stage FOREIGN KEY (project_stage_id) REFERENCES project_stages(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id) ON DELETE SET NULL;

CREATE TABLE email_notifications (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  recipient_email VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  delivery_status ENUM('sent','failed') NOT NULL DEFAULT 'failed',
  error_text VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_notifications_user (user_id,created_at),
  KEY idx_email_notifications_status (delivery_status,created_at),
  CONSTRAINT fk_email_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
