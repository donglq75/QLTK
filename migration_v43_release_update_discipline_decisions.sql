-- QLTK migration v43: per-discipline decision tracking for shared release-package updates.
-- Run once after migration v42. Back up the database first.
-- Existing package snapshots, released files and public links are not modified.

ALTER TABLE design_release_package_discipline_progress
  ADD COLUMN update_decision VARCHAR(20) NULL AFTER status,
  ADD COLUMN decision_by INT UNSIGNED NULL AFTER completed_at,
  ADD COLUMN decision_at DATETIME NULL AFTER decision_by,
  ADD KEY idx_release_package_discipline_update_decision (package_id, update_decision);

-- Backfill the discipline(s) that the previous update-draft flow had already
-- replaced. Other disciplines remain NULL and must explicitly choose a decision.
UPDATE design_release_package_discipline_progress p
JOIN design_release_package_references pr
  ON pr.package_id = p.package_id
 AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%'
JOIN design_release_update_assessments a
  ON a.update_package_id = p.package_id
 AND a.discipline_id = p.discipline_id
 AND a.status = 'needs_update'
SET p.update_decision = 'needs_update',
    p.decision_by = p.completed_by,
    p.decision_at = COALESCE(p.completed_at, NOW())
WHERE p.update_decision IS NULL;
