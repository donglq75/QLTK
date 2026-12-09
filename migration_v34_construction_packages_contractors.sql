-- QLTK migration v34: MPP/WBS construction packages and contractors.
-- Run once after migration v33. Back up the database first.
-- Existing design stages and discipline records are preserved.

ALTER TABLE project_wbs_mappings
  MODIFY target_type ENUM('area','building','stage','discipline','consultant','contract_package','contractor','unclassified') NOT NULL DEFAULT 'unclassified';

CREATE TABLE contractor_companies (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  contractor_code VARCHAR(60) NOT NULL,
  contractor_name VARCHAR(190) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_contractor_company_code (contractor_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_contractors (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  contractor_company_id INT UNSIGNED NULL,
  contractor_code VARCHAR(60) NOT NULL,
  contractor_name VARCHAR(190) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_contractor_code (project_id,contractor_code),
  KEY idx_project_contractor_company (contractor_company_id),
  CONSTRAINT fk_project_contractor_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_contractor_company FOREIGN KEY (contractor_company_id) REFERENCES contractor_companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_contractor_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_contract_packages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  package_code VARCHAR(80) NOT NULL,
  package_name VARCHAR(190) NOT NULL,
  area_id INT UNSIGNED NULL,
  building_id INT UNSIGNED NULL,
  contractor_id INT UNSIGNED NULL,
  source_schedule_id INT UNSIGNED NULL,
  source_task_id INT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_contract_package_code (project_id,package_code),
  UNIQUE KEY uq_project_package_source_task (source_task_id),
  KEY idx_project_package_active (project_id,active),
  KEY idx_project_package_contractor (contractor_id,active),
  CONSTRAINT fk_project_package_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_package_area FOREIGN KEY (area_id) REFERENCES project_areas(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_package_building FOREIGN KEY (building_id) REFERENCES project_buildings(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_package_contractor FOREIGN KEY (contractor_id) REFERENCES project_contractors(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_package_schedule FOREIGN KEY (source_schedule_id) REFERENCES project_schedules(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_package_task FOREIGN KEY (source_task_id) REFERENCES project_schedule_tasks(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_package_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_package_disciplines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  package_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  source_schedule_id INT UNSIGNED NULL,
  source_task_id INT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  confirmed_by INT UNSIGNED NULL,
  confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_package_discipline (package_id,discipline_id),
  KEY idx_package_disc_project (project_id,active),
  CONSTRAINT fk_package_disc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_package_disc_package FOREIGN KEY (package_id) REFERENCES project_contract_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_package_disc_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id),
  CONSTRAINT fk_package_disc_schedule FOREIGN KEY (source_schedule_id) REFERENCES project_schedules(id) ON DELETE SET NULL,
  CONSTRAINT fk_package_disc_task FOREIGN KEY (source_task_id) REFERENCES project_schedule_tasks(id) ON DELETE SET NULL,
  CONSTRAINT fk_package_disc_user FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE documents
  ADD COLUMN project_contract_package_id INT UNSIGNED NULL,
  ADD COLUMN project_contractor_id INT UNSIGNED NULL,
  ADD KEY idx_documents_contract_package (project_contract_package_id),
  ADD KEY idx_documents_contractor (project_contractor_id),
  ADD CONSTRAINT fk_documents_contract_package FOREIGN KEY (project_contract_package_id) REFERENCES project_contract_packages(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_documents_contractor FOREIGN KEY (project_contractor_id) REFERENCES project_contractors(id) ON DELETE SET NULL;
