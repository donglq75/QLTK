-- QLTK migration v12: resumable Compose drafts.
-- Run once after migration v11. Back up the database first.
-- Draft files are stored in a dedicated OneDrive draft folder and are not review/current records.

CREATE TABLE compose_drafts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  client_key CHAR(36) NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  area_id INT UNSIGNED NULL,
  building_id INT UNSIGNED NULL,
  discipline_id INT UNSIGNED NOT NULL,
  stage_id INT UNSIGNED NOT NULL,
  consultant_id INT UNSIGNED NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'draft',
  onedrive_folder_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_compose_drafts_client (user_id,client_key),
  KEY idx_compose_drafts_owner (user_id,status,updated_at),
  KEY idx_compose_drafts_project (project_id,status),
  CONSTRAINT fk_compose_drafts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_compose_drafts_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_compose_drafts_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id),
  CONSTRAINT fk_compose_drafts_stage FOREIGN KEY (stage_id) REFERENCES project_stages(id),
  CONSTRAINT fk_compose_drafts_consultant FOREIGN KEY (consultant_id) REFERENCES project_consultants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE compose_draft_sources (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id INT UNSIGNED NOT NULL,
  source_group_key CHAR(36) NOT NULL,
  source_name VARCHAR(255) NOT NULL DEFAULT '',
  page_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  file_name VARCHAR(255) NOT NULL DEFAULT '',
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  file_sha256 CHAR(64) NOT NULL DEFAULT '',
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_compose_draft_source (draft_id,source_group_key),
  KEY idx_compose_draft_source_item (onedrive_item_id),
  CONSTRAINT fk_compose_draft_sources_draft FOREIGN KEY (draft_id) REFERENCES compose_drafts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE compose_draft_pages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id INT UNSIGNED NOT NULL,
  source_group_key CHAR(36) NOT NULL,
  source_pdf_name VARCHAR(255) NOT NULL DEFAULT '',
  source_page_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  source_page_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  original_page_name VARCHAR(255) NOT NULL DEFAULT '',
  short_title VARCHAR(80) NOT NULL DEFAULT '',
  description TEXT NULL,
  change_note TEXT NULL,
  page_file_name VARCHAR(255) NOT NULL DEFAULT '',
  page_file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  page_file_sha256 CHAR(64) NOT NULL DEFAULT '',
  page_onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  page_onedrive_url TEXT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'draft',
  document_file_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_compose_draft_page (draft_id,source_group_key,source_page_no),
  KEY idx_compose_draft_pages_status (draft_id,status,id),
  CONSTRAINT fk_compose_draft_pages_draft FOREIGN KEY (draft_id) REFERENCES compose_drafts(id) ON DELETE CASCADE,
  CONSTRAINT fk_compose_draft_pages_document_file FOREIGN KEY (document_file_id) REFERENCES document_files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE compose_draft_editables (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_page_id INT UNSIGNED NOT NULL,
  original_filename VARCHAR(255) NOT NULL DEFAULT '',
  file_extension VARCHAR(20) NOT NULL DEFAULT '',
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(160) NOT NULL DEFAULT 'application/octet-stream',
  file_sha256 CHAR(64) NOT NULL DEFAULT '',
  onedrive_item_id VARCHAR(180) NOT NULL DEFAULT '',
  onedrive_url TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_compose_draft_editables_page (draft_page_id,id),
  KEY idx_compose_draft_editables_hash (draft_page_id,file_sha256),
  CONSTRAINT fk_compose_draft_editables_page FOREIGN KEY (draft_page_id) REFERENCES compose_draft_pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
