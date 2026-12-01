-- QLTK migration v8: upload composer, draft workspace, source-file links and automatic version sequence
-- Back up the database before running. Run once after migration v7.

ALTER TABLE document_files
  ADD COLUMN version_number INT UNSIGNED NOT NULL DEFAULT 0 AFTER revision,
  ADD COLUMN short_description TEXT NULL AFTER file_name,
  ADD COLUMN change_summary TEXT NULL AFTER short_description,
  ADD COLUMN generated_file_name VARCHAR(255) NOT NULL DEFAULT '' AFTER file_name,
  ADD KEY idx_document_files_version (document_id, version_number);

-- Draft metadata is stored separately: a draft is not an official document version.
CREATE TABLE document_upload_drafts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  project_area_id INT UNSIGNED NULL,
  project_building_id INT UNSIGNED NULL,
  project_stage_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  consultant VARCHAR(190) NOT NULL DEFAULT '',
  status ENUM('draft','submitted','cancelled') NOT NULL DEFAULT 'draft',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  submitted_at DATETIME NULL,
  KEY idx_upload_drafts_user (user_id,status,updated_at),
  KEY idx_upload_drafts_project (project_id,status),
  CONSTRAINT fk_upload_drafts_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_upload_drafts_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_upload_drafts_area FOREIGN KEY (project_area_id) REFERENCES project_areas(id) ON DELETE SET NULL,
  CONSTRAINT fk_upload_drafts_building FOREIGN KEY (project_building_id) REFERENCES project_buildings(id) ON DELETE SET NULL,
  CONSTRAINT fk_upload_drafts_stage FOREIGN KEY (project_stage_id) REFERENCES project_stages(id),
  CONSTRAINT fk_upload_drafts_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_upload_draft_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id BIGINT UNSIGNED NOT NULL,
  target_document_id INT UNSIGNED NULL,
  short_title VARCHAR(255) NOT NULL,
  description TEXT NULL,
  change_summary TEXT NULL,
  original_file_name VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/pdf',
  onedrive_item_id VARCHAR(180) NOT NULL,
  onedrive_url TEXT NULL,
  status ENUM('draft','submitted','removed') NOT NULL DEFAULT 'draft',
  created_document_file_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_draft_items_draft (draft_id,status,id),
  KEY idx_draft_items_target (target_document_id),
  CONSTRAINT fk_draft_items_draft FOREIGN KEY (draft_id) REFERENCES document_upload_drafts(id) ON DELETE CASCADE,
  CONSTRAINT fk_draft_items_document FOREIGN KEY (target_document_id) REFERENCES documents(id) ON DELETE SET NULL,
  CONSTRAINT fk_draft_items_file FOREIGN KEY (created_document_file_id) REFERENCES document_files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A source asset is stored once; links point to the exact asset version used by a PDF version.
CREATE TABLE document_source_assets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
  onedrive_item_id VARCHAR(180) NOT NULL,
  onedrive_url TEXT NULL,
  uploaded_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_source_assets_project (project_id,created_at),
  CONSTRAINT fk_source_assets_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_source_assets_user FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_file_source_links (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  document_file_id INT UNSIGNED NOT NULL,
  source_asset_id BIGINT UNSIGNED NOT NULL,
  linked_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_document_file_source (document_file_id,source_asset_id),
  KEY idx_source_links_asset (source_asset_id),
  CONSTRAINT fk_source_links_file FOREIGN KEY (document_file_id) REFERENCES document_files(id) ON DELETE CASCADE,
  CONSTRAINT fk_source_links_asset FOREIGN KEY (source_asset_id) REFERENCES document_source_assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_source_links_user FOREIGN KEY (linked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_upload_draft_item_sources (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_item_id BIGINT UNSIGNED NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
  onedrive_item_id VARCHAR(180) NOT NULL,
  onedrive_url TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_draft_item_sources_item (draft_item_id),
  CONSTRAINT fk_draft_item_sources_item FOREIGN KEY (draft_item_id) REFERENCES document_upload_draft_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
