-- QLTK migration v14: design release packages and immutable version references
-- Run once after migration v13. Back up the database first.
-- This migration only creates the data foundation; it does not alter existing review/recall rules.

CREATE TABLE design_release_packages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  package_code VARCHAR(100) NOT NULL,
  title VARCHAR(255) NOT NULL,
  purpose VARCHAR(80) NOT NULL,
  purpose_detail VARCHAR(255) NOT NULL DEFAULT '',
  issuing_discipline_id INT UNSIGNED NOT NULL,
  design_stage VARCHAR(100) NOT NULL DEFAULT '',
  scope_description TEXT NULL,
  basis_notes TEXT NULL,
  implementation_status VARCHAR(60) NOT NULL DEFAULT 'not_issued',
  implementation_notes TEXT NULL,
  recipient_type VARCHAR(40) NOT NULL DEFAULT 'internal_discipline',
  recipient_name VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(40) NOT NULL DEFAULT 'draft',
  created_by INT UNSIGNED NOT NULL,
  submitted_by INT UNSIGNED NULL,
  lead_reviewed_by INT UNSIGNED NULL,
  lead_reviewed_at DATETIME NULL,
  lead_decision VARCHAR(20) NOT NULL DEFAULT '',
  lead_comments TEXT NULL,
  director_reviewed_by INT UNSIGNED NULL,
  director_reviewed_at DATETIME NULL,
  director_decision VARCHAR(20) NOT NULL DEFAULT '',
  director_comments TEXT NULL,
  released_by INT UNSIGNED NULL,
  released_at DATETIME NULL,
  release_note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_design_release_project_code (project_id, package_code),
  KEY idx_design_release_project_status (project_id, status, created_at),
  KEY idx_design_release_discipline (issuing_discipline_id, status),
  KEY idx_design_release_created_by (created_by, status),
  CONSTRAINT fk_design_release_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_design_release_discipline FOREIGN KEY (issuing_discipline_id) REFERENCES disciplines(id) ON DELETE RESTRICT,
  CONSTRAINT fk_design_release_created_by FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_design_release_submitted_by FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_design_release_lead_reviewer FOREIGN KEY (lead_reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_design_release_director_reviewer FOREIGN KEY (director_reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_design_release_released_by FOREIGN KEY (released_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE design_release_package_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  document_file_id INT UNSIGNED NOT NULL,
  snapshot_doc_code VARCHAR(100) NOT NULL,
  snapshot_title VARCHAR(255) NOT NULL,
  snapshot_stage VARCHAR(100) NOT NULL DEFAULT '',
  snapshot_discipline VARCHAR(140) NOT NULL DEFAULT '',
  snapshot_revision VARCHAR(80) NOT NULL DEFAULT '',
  snapshot_file_name VARCHAR(255) NOT NULL DEFAULT '',
  snapshot_onedrive_url TEXT NULL,
  item_role VARCHAR(30) NOT NULL DEFAULT 'issued',
  item_note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_design_release_package_file (package_id, document_file_id),
  KEY idx_design_release_item_document (document_id, document_file_id),
  KEY idx_design_release_item_file (document_file_id),
  CONSTRAINT fk_design_release_item_package FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_design_release_item_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_design_release_item_file FOREIGN KEY (document_file_id) REFERENCES document_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE design_release_item_references (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_item_id INT UNSIGNED NOT NULL,
  referenced_document_id INT UNSIGNED NOT NULL,
  referenced_document_file_id INT UNSIGNED NOT NULL,
  snapshot_doc_code VARCHAR(100) NOT NULL,
  snapshot_title VARCHAR(255) NOT NULL,
  snapshot_discipline VARCHAR(140) NOT NULL DEFAULT '',
  snapshot_revision VARCHAR(80) NOT NULL DEFAULT '',
  relationship_note VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_design_release_reference (package_item_id, referenced_document_file_id),
  KEY idx_design_release_reference_file (referenced_document_file_id),
  CONSTRAINT fk_design_release_reference_item FOREIGN KEY (package_item_id) REFERENCES design_release_package_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_design_release_reference_document FOREIGN KEY (referenced_document_id) REFERENCES documents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_design_release_reference_file FOREIGN KEY (referenced_document_file_id) REFERENCES document_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE design_release_recipients (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  recipient_kind VARCHAR(40) NOT NULL DEFAULT 'discipline',
  discipline_id INT UNSIGNED NULL,
  organization_name VARCHAR(255) NOT NULL DEFAULT '',
  recipient_note VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_design_release_recipient_package (package_id),
  KEY idx_design_release_recipient_discipline (discipline_id),
  CONSTRAINT fk_design_release_recipient_package FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_design_release_recipient_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE design_release_package_events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  event_key VARCHAR(60) NOT NULL,
  from_status VARCHAR(40) NOT NULL DEFAULT '',
  to_status VARCHAR(40) NOT NULL DEFAULT '',
  actor_id INT UNSIGNED NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_design_release_events_package (package_id, created_at),
  CONSTRAINT fk_design_release_event_package FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_design_release_event_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
