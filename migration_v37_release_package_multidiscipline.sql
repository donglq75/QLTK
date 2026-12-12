-- QLTK migration v37: allow one release package to include multiple design disciplines.
-- Run once after migration v36. Back up the database first.
-- Existing packages are backfilled with their legacy issuing discipline, preserving behavior.

CREATE TABLE design_release_package_disciplines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  package_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_release_package_discipline (package_id, discipline_id),
  KEY idx_release_package_disc_discipline (discipline_id, package_id),
  CONSTRAINT fk_rpd_package FOREIGN KEY (package_id)
    REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_rpd_discipline FOREIGN KEY (discipline_id)
    REFERENCES disciplines(id) ON DELETE RESTRICT,
  CONSTRAINT fk_rpd_created_by FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO design_release_package_disciplines (package_id, discipline_id, created_by)
SELECT id, issuing_discipline_id, created_by
FROM design_release_packages;
