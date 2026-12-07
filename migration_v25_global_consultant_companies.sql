-- QLTK migration v25: global consultant companies and company profile files
-- Run once in phpMyAdmin after the existing migrations. Back up the database first.
CREATE TABLE consultant_companies (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_code VARCHAR(60) NOT NULL,
  company_name VARCHAR(190) NOT NULL,
  legal_name VARCHAR(190) NULL,
  tax_code VARCHAR(40) NULL,
  website VARCHAR(190) NULL,
  contact_name VARCHAR(120) NULL,
  contact_email VARCHAR(190) NULL,
  contact_phone VARCHAR(60) NULL,
  address TEXT NULL,
  notes TEXT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  drive_folder_id VARCHAR(190) NULL,
  drive_folder_url TEXT NULL,
  source_project_consultant_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_consultant_company_code (company_code),
  UNIQUE KEY uq_consultant_company_legacy_source (source_project_consultant_id),
  KEY idx_consultant_company_name (company_name),
  KEY idx_consultant_company_active (active, company_name),
  CONSTRAINT fk_consultant_company_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE project_consultants
  ADD COLUMN company_id INT UNSIGNED NULL AFTER project_id,
  ADD KEY idx_project_consultant_company (company_id);

-- Preserve every existing project-specific consultant row and its historical identity.
-- Each legacy row becomes its own initial global company record; administrators can
-- consolidate duplicate legal entities later without changing historic document links.
INSERT INTO consultant_companies(company_code, company_name, source_project_consultant_id, created_by, created_at)
SELECT CONCAT('LEGACY-', id), consultant_name, id, created_by, created_at
FROM project_consultants;

UPDATE project_consultants pc
JOIN consultant_companies cc ON cc.source_project_consultant_id = pc.id
SET pc.company_id = cc.id;

ALTER TABLE project_consultants
  ADD CONSTRAINT fk_project_consultant_company
  FOREIGN KEY (company_id) REFERENCES consultant_companies(id) ON DELETE SET NULL;

CREATE TABLE consultant_company_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  revision_no INT UNSIGNED NOT NULL,
  original_filename VARCHAR(255) NOT NULL,
  stored_filename VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/pdf',
  file_sha256 CHAR(64) NOT NULL DEFAULT '',
  onedrive_item_id VARCHAR(190) NOT NULL,
  onedrive_url TEXT NULL,
  uploaded_by INT UNSIGNED NULL,
  uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_company_profile_revision (company_id, revision_no),
  KEY idx_company_profile_latest (company_id, uploaded_at),
  CONSTRAINT fk_company_profile_company FOREIGN KEY (company_id) REFERENCES consultant_companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_company_profile_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
