-- QLTK migration v3: project structure and configurable document-code components
CREATE TABLE IF NOT EXISTS project_areas (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(190) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_area_code (project_id, code),
  KEY idx_area_project (project_id),
  CONSTRAINT fk_area_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_buildings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  area_id INT UNSIGNED NULL,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(190) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_building_code (project_id, code),
  KEY idx_building_project (project_id),
  KEY idx_building_area (area_id),
  CONSTRAINT fk_building_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_building_area FOREIGN KEY (area_id) REFERENCES project_areas(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_code_components (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  component_key VARCHAR(80) NOT NULL,
  label VARCHAR(120) NOT NULL,
  source_type VARCHAR(40) NOT NULL DEFAULT 'manual',
  sort_order INT NOT NULL DEFAULT 0,
  separator_after VARCHAR(10) NOT NULL DEFAULT '_',
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  required TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_component (project_id, component_key),
  KEY idx_component_project (project_id),
  CONSTRAINT fk_component_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO project_code_components
(project_id, component_key, label, source_type, sort_order, separator_after, enabled, required)
SELECT p.id, c.component_key, c.label, c.source_type, c.sort_order, '_', c.enabled, c.required
FROM projects p
CROSS JOIN (
  SELECT 'project' component_key, 'Mã dự án' label, 'project_code' source_type, 10 sort_order, 1 enabled, 1 required
  UNION ALL SELECT 'area','Khu vực','area_code',20,0,0
  UNION ALL SELECT 'building','Công trình','building_code',30,0,0
  UNION ALL SELECT 'discipline','Bộ môn','discipline_code',40,1,1
  UNION ALL SELECT 'stage','Giai đoạn','stage_text',50,1,1
  UNION ALL SELECT 'title','Tên bản vẽ','title_text',60,1,1
  UNION ALL SELECT 'revision','Phiên bản','revision_text',70,1,0
) c;
