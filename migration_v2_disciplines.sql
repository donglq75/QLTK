-- QLTK migration v2: danh mục bộ môn và bộ môn được kích hoạt theo dự án
-- Chạy một lần trong phpMyAdmin trên database QLTK đang sử dụng.
-- Không xóa hoặc sửa các bảng WordPress có tiền tố wp_.

CREATE TABLE IF NOT EXISTS disciplines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(140) NOT NULL,
  is_core TINYINT(1) NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 100,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_discipline_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_disciplines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_discipline (project_id, discipline_id),
  KEY idx_project_discipline_discipline (discipline_id),
  CONSTRAINT fk_project_disciplines_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_disciplines_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO disciplines (code,name,is_core,sort_order) VALUES
('ARCH','Kiến trúc',1,10),
('STR','Kết cấu',1,20),
('MEP','Cơ điện',1,30),
('LAND','Cảnh quan',0,40),
('INT','Nội thất',0,50),
('LIGHT','Chiếu sáng',0,60),
('KITCHEN','Bếp – giặt',0,70),
('SIGN','Biển bảng',0,80),
('ART','Artwork',0,90),
('AV','Âm thanh',0,100),
('ELV_IT','IT – điện nhẹ',0,110);

-- Gán ba bộ môn cốt lõi cho các dự án đã được tạo trước khi nâng cấp.
INSERT IGNORE INTO project_disciplines (project_id,discipline_id)
SELECT p.id,d.id FROM projects p CROSS JOIN disciplines d
WHERE d.is_core=1 AND d.active=1;
