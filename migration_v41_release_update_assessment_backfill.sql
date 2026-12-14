-- QLTK migration v41: backfill and normalize released-package drawing update assessments.
-- Run once after migration v40. Back up the database first.
-- This migration preserves all existing assessment rows and package snapshots.

-- Create a pending assessment for every released package item whose document now has
-- a newer approved CURRENT version. The package item itself remains pinned to its
-- originally released document_file_id and snapshot fields.
INSERT IGNORE INTO design_release_update_assessments
  (project_id, package_id, package_item_id, old_document_file_id,
   new_document_file_id, discipline_id, status)
SELECT
  rp.project_id,
  rp.id,
  i.id,
  i.document_file_id,
  current_file.id,
  COALESCE(d.discipline_id, rp.issuing_discipline_id),
  'pending'
FROM design_release_package_items i
JOIN design_release_packages rp
  ON rp.id = i.package_id AND rp.status = 'released'
JOIN documents d
  ON d.id = i.document_id
JOIN document_files old_file
  ON old_file.id = i.document_file_id
JOIN document_files current_file
  ON current_file.document_id = i.document_id
 AND current_file.is_current = 1
 AND current_file.review_status IN ('approved','legacy_approved')
WHERE current_file.id <> old_file.id
  AND current_file.sequence_no > old_file.sequence_no;

-- If an assessment points to an intermediate version and a later approved CURRENT
-- version already exists, retain the row as history only. It must not be actionable.
UPDATE design_release_update_assessments a
JOIN document_files assessed_file
  ON assessed_file.id = a.new_document_file_id
JOIN document_files current_file
  ON current_file.document_id = assessed_file.document_id
 AND current_file.is_current = 1
 AND current_file.review_status IN ('approved','legacy_approved')
SET a.notes = CONCAT(
      IF(TRIM(COALESCE(a.notes,'')) = '', '', CONCAT(TRIM(a.notes), '\\n')),
      'Phiên bản trung gian; đã có phiên bản CURRENT mới hơn. Trạng thái đánh giá trước đó: ',
      a.status, '. Chỉ lưu vết, không phát hành.'
    ),
    a.status = 'superseded',
    a.decision_at = COALESCE(a.decision_at, NOW())
WHERE a.status IN ('pending','needs_update','not_needed')
  AND current_file.sequence_no > assessed_file.sequence_no;
