-- QLTK migration v22: Project Directory theo Ban/Phong va can bo
-- Chay mot lan sau migration v21. Sao luu CSDL truoc khi chay.
-- Du lieu danh ba cu duoc giu va chuyen sang cau truc moi.

CREATE TABLE project_directory_units (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  unit_name VARCHAR(200) NOT NULL,
  unit_kind ENUM('internal','external') NOT NULL DEFAULT 'external',
  sort_order INT NOT NULL DEFAULT 100,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_directory_unit_project_name (project_id, unit_name),
  KEY idx_directory_unit_project_active (project_id, active, sort_order),
  CONSTRAINT fk_directory_unit_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_directory_unit_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_directory_unit_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_directory_members (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  display_name VARCHAR(200) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL DEFAULT '',
  phone VARCHAR(40) NOT NULL DEFAULT '',
  role_title VARCHAR(190) NOT NULL DEFAULT '',
  notes VARCHAR(500) NOT NULL DEFAULT '',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_directory_member_project_user (project_id, user_id),
  UNIQUE KEY uq_directory_member_unit_email (unit_id, email),
  KEY idx_directory_member_project_active (project_id, active, unit_id),
  CONSTRAINT fk_directory_member_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_directory_member_unit FOREIGN KEY (unit_id) REFERENCES project_directory_units(id) ON DELETE CASCADE,
  CONSTRAINT fk_directory_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_directory_member_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_directory_member_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tao cac nhom mac dinh cho moi Project.
INSERT IGNORE INTO project_directory_units(project_id,unit_name,unit_kind,sort_order,active)
SELECT p.id,x.unit_name,x.unit_kind,x.sort_order,1
FROM projects p
JOIN (
  SELECT 'Operator' unit_name,'external' unit_kind,10 sort_order
  UNION ALL SELECT 'Ban QLTK','internal',20
  UNION ALL SELECT 'Ban QLXD','external',30
  UNION ALL SELECT 'Ban KTXD','external',40
) x;

-- Chuyen cac dau moi cu sang danh ba moi, khong xoa bang cu.
INSERT IGNORE INTO project_directory_units(project_id,unit_name,unit_kind,sort_order,active)
SELECT DISTINCT c.project_id,c.party_name,'external',100,1
FROM project_directory_contacts c
WHERE TRIM(c.party_name) <> '';

INSERT IGNORE INTO project_directory_members
(project_id,unit_id,user_id,display_name,email,phone,role_title,notes,active,created_by,updated_by)
SELECT c.project_id,u.id,NULL,c.display_name,c.email,'',c.role_title,c.notes,c.active,c.created_by,c.updated_by
FROM project_directory_contacts c
JOIN project_directory_units u ON u.project_id=c.project_id AND u.unit_name=c.party_name
WHERE c.email <> '';
