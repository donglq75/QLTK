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

-- Backfill stage/discipline links from already confirmed WBS discipline tasks.
-- Legacy mappings without a stage ancestor remain project-level until explicitly mapped.
INSERT IGNORE INTO project_stage_disciplines
(project_id,stage_id,discipline_id,source_schedule_id,source_task_id,confirmed_by)
SELECT wm.project_id,stage_map.target_id,wm.target_id,st.schedule_id,wm.schedule_task_id,wm.confirmed_by
FROM project_wbs_mappings wm
JOIN project_schedule_tasks st ON st.id=wm.schedule_task_id
JOIN project_schedule_tasks ancestor
  ON ancestor.schedule_id=st.schedule_id
 AND ancestor.sort_order<st.sort_order
 AND ancestor.outline_level<st.outline_level
JOIN project_wbs_mappings stage_map
  ON stage_map.schedule_task_id=ancestor.id
 AND stage_map.project_id=wm.project_id
 AND stage_map.target_type='stage'
 AND stage_map.mapping_status='confirmed'
WHERE wm.target_type='discipline'
  AND wm.mapping_status='confirmed'
  AND wm.target_id IS NOT NULL
  AND ancestor.outline_level=(
    SELECT MAX(a2.outline_level)
    FROM project_schedule_tasks a2
    JOIN project_wbs_mappings m2 ON m2.schedule_task_id=a2.id
    WHERE a2.schedule_id=st.schedule_id
      AND a2.sort_order<st.sort_order
      AND a2.outline_level<st.outline_level
      AND m2.project_id=wm.project_id
      AND m2.target_type='stage'
      AND m2.mapping_status='confirmed'
  );
