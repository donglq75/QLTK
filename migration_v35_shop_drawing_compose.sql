-- QLTK migration v35: allow Compose Drafts for construction-package Shop Drawing.
-- Run once after migration v34. Back up the database first.
-- Existing design drafts retain their stage and consultant requirements.

ALTER TABLE compose_drafts
  DROP FOREIGN KEY fk_compose_drafts_stage,
  DROP FOREIGN KEY fk_compose_drafts_consultant;

ALTER TABLE compose_drafts
  MODIFY stage_id INT UNSIGNED NULL,
  MODIFY consultant_id INT UNSIGNED NULL,
  ADD COLUMN scope_type ENUM('design','construction') NOT NULL DEFAULT 'design' AFTER project_id,
  ADD COLUMN contract_package_id INT UNSIGNED NULL AFTER consultant_id,
  ADD COLUMN contractor_id INT UNSIGNED NULL AFTER contract_package_id,
  ADD KEY idx_compose_drafts_package (contract_package_id),
  ADD KEY idx_compose_drafts_contractor (contractor_id);

ALTER TABLE compose_drafts
  ADD CONSTRAINT fk_compose_drafts_package FOREIGN KEY (contract_package_id) REFERENCES project_contract_packages(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_compose_drafts_contractor FOREIGN KEY (contractor_id) REFERENCES project_contractors(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_compose_drafts_stage FOREIGN KEY (stage_id) REFERENCES project_stages(id),
  ADD CONSTRAINT fk_compose_drafts_consultant FOREIGN KEY (consultant_id) REFERENCES project_consultants(id);
