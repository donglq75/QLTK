-- QLTK migration v46: approval state for update proposals on released packages.
-- Run once after v45. Back up the database first.
ALTER TABLE design_release_packages
  ADD COLUMN update_proposal_status VARCHAR(24) NOT NULL DEFAULT 'none' AFTER release_note,
  ADD COLUMN update_proposal_requested_by INT UNSIGNED NULL AFTER update_proposal_status,
  ADD COLUMN update_proposal_requested_at DATETIME NULL AFTER update_proposal_requested_by,
  ADD COLUMN update_proposal_lead_by INT UNSIGNED NULL AFTER update_proposal_requested_at,
  ADD COLUMN update_proposal_lead_at DATETIME NULL AFTER update_proposal_lead_by,
  ADD COLUMN update_proposal_director_by INT UNSIGNED NULL AFTER update_proposal_lead_at,
  ADD COLUMN update_proposal_director_at DATETIME NULL AFTER update_proposal_director_by,
  ADD KEY idx_release_update_proposal_status (update_proposal_status);
