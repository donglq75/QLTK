-- QLTK migration v13: allow specialists to withdraw submissions before lead review.
-- Run once after migration v12. Back up the database first.
-- This preserves the submitted file and its event history; it only adds a workflow status.

ALTER TABLE document_files
  MODIFY COLUMN review_status ENUM(
    'legacy_approved',
    'pending_lead',
    'pending_director',
    'approved',
    'rejected_lead',
    'rejected_director',
    'withdrawn_specialist'
  ) NOT NULL DEFAULT 'legacy_approved';
