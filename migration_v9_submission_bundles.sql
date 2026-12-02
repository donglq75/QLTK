-- QLTK migration v9: retain the original multi-page PDF bundle relationship.
-- Run once after migration v8. Back up the database first.
-- Existing records remain valid as standalone drawings; no workflow history is changed.

ALTER TABLE documents
  ADD COLUMN submission_group_key CHAR(36) NULL AFTER document_identity_key,
  ADD COLUMN submission_source_name VARCHAR(255) NOT NULL DEFAULT '' AFTER submission_group_key,
  ADD COLUMN submission_page_no SMALLINT UNSIGNED NULL AFTER submission_source_name,
  ADD COLUMN submission_page_count SMALLINT UNSIGNED NULL AFTER submission_page_no,
  ADD KEY idx_documents_submission_group (submission_group_key, submission_page_no, id);
