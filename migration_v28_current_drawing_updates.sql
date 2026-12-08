-- QLTK v28: CV current-drawing updates and released-package impact assessment.
-- Run once in phpMyAdmin before deploying the matching PHP files.

ALTER TABLE compose_drafts
  ADD COLUMN update_document_id INT NULL AFTER consultant_id,
  ADD KEY idx_compose_drafts_update_document (update_document_id);

CREATE TABLE design_release_update_assessments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id INT NOT NULL,
  package_id INT NOT NULL,
  package_item_id BIGINT UNSIGNED NOT NULL,
  old_document_file_id INT NOT NULL,
  new_document_file_id INT NOT NULL,
  discipline_id INT NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'pending',
  decision_by INT NULL,
  decision_at DATETIME NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_release_update_assessment (package_item_id,new_document_file_id),
  KEY idx_release_update_assessment_project (project_id,status,discipline_id),
  KEY idx_release_update_assessment_package (package_id),
  KEY idx_release_update_assessment_old_file (old_document_file_id),
  KEY idx_release_update_assessment_new_file (new_document_file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
