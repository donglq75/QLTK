-- QLTK migration v40: track completion of each discipline in a multi-discipline release package.
-- Run once after migration v39. Back up the database first.
-- Existing packages already submitted for approval or released are marked complete for history;
-- draft/returned packages require each participating discipline to confirm completion.

CREATE TABLE design_release_package_discipline_progress (
  package_id INT UNSIGNED NOT NULL,
  discipline_id INT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  completed_by INT UNSIGNED NULL,
  completed_at DATETIME NULL,
  PRIMARY KEY (package_id, discipline_id),
  KEY idx_release_package_discipline_progress_status (package_id, status),
  CONSTRAINT fk_rpdp_package FOREIGN KEY (package_id)
    REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_rpdp_discipline FOREIGN KEY (discipline_id)
    REFERENCES disciplines(id) ON DELETE RESTRICT,
  CONSTRAINT fk_rpdp_completed_by FOREIGN KEY (completed_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO design_release_package_discipline_progress
  (package_id, discipline_id, status, completed_by, completed_at)
SELECT
  pd.package_id,
  pd.discipline_id,
  CASE WHEN rp.status IN ('draft','returned_to_specialist') THEN 'pending' ELSE 'completed' END,
  NULL,
  NULL
FROM design_release_package_disciplines pd
JOIN design_release_packages rp ON rp.id = pd.package_id;
