-- QLTK migration v33: make confirmed MPP/WBS hierarchy the source of project structure.
-- Back up the database first. Run once after migration v32.
-- Existing project/discipline/consultant/document IDs are preserved.

ALTER TABLE project_wbs_mappings
  MODIFY target_type ENUM('area','building','stage','discipline','consultant','unclassified') NOT NULL DEFAULT 'unclassified',
  ADD COLUMN parent_schedule_task_id INT UNSIGNED NULL AFTER project_id,
  ADD KEY idx_wbs_parent_task (parent_schedule_task_id),
  ADD CONSTRAINT fk_wbs_parent_task FOREIGN KEY (parent_schedule_task_id)
    REFERENCES project_schedule_tasks(id) ON DELETE SET NULL;

ALTER TABLE project_areas
  ADD COLUMN source_schedule_id INT UNSIGNED NULL,
  ADD COLUMN source_task_id INT UNSIGNED NULL,
  ADD KEY idx_area_source_task (source_task_id);

ALTER TABLE project_buildings
  ADD COLUMN source_schedule_id INT UNSIGNED NULL,
  ADD COLUMN source_task_id INT UNSIGNED NULL,
  ADD KEY idx_building_source_task (source_task_id);

CREATE TABLE project_stage_disciplines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  stage_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  source_schedule_id INT UNSIGNED NULL,
  source_task_id INT UNSIGNED NULL,
  confirmed_by INT UNSIGNED NULL,
  confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_project_stage_discipline (stage_id,discipline_id),
  KEY idx_psd_project (project_id,active),
  KEY idx_psd_discipline (discipline_id,active),
  CONSTRAINT fk_psd_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_psd_stage FOREIGN KEY (stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
  CONSTRAINT fk_psd_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id),
  CONSTRAINT fk_psd_schedule FOREIGN KEY (source_schedule_id) REFERENCES project_schedules(id) ON DELETE SET NULL,
  CONSTRAINT fk_psd_task FOREIGN KEY (source_task_id) REFERENCES project_schedule_tasks(id) ON DELETE SET NULL,
  CONSTRAINT fk_psd_user FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_consultant_assignments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  project_consultant_id INT UNSIGNED NOT NULL,
  area_id INT UNSIGNED NULL,
  building_id INT UNSIGNED NULL,
  stage_id INT UNSIGNED NULL,
  discipline_id INT UNSIGNED NULL,
  source_schedule_id INT UNSIGNED NULL,
  source_task_id INT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  confirmed_by INT UNSIGNED NULL,
  confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_consultant_scope (project_consultant_id,area_id,building_id,stage_id,discipline_id),
  UNIQUE KEY uq_pca_source_task (source_task_id),
  KEY idx_pca_project (project_id,active),
  KEY idx_pca_scope (stage_id,discipline_id,active),
  CONSTRAINT fk_pca_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pca_consultant FOREIGN KEY (project_consultant_id) REFERENCES project_consultants(id) ON DELETE CASCADE,
  CONSTRAINT fk_pca_area FOREIGN KEY (area_id) REFERENCES project_areas(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_building FOREIGN KEY (building_id) REFERENCES project_buildings(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_stage FOREIGN KEY (stage_id) REFERENCES project_stages(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_schedule FOREIGN KEY (source_schedule_id) REFERENCES project_schedules(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_task FOREIGN KEY (source_task_id) REFERENCES project_schedule_tasks(id) ON DELETE SET NULL,
  CONSTRAINT fk_pca_user FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing discipline mappings are intentionally not auto-associated with a stage here:
-- older records do not retain a reliable WBS parent link. Re-save each discipline WBS
-- mapping in project_structure.php; the closest confirmed stage ancestor will be linked safely.
