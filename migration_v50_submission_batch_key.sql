-- QLTK migration v50: persist the compose-draft batch on every submitted drawing.
-- Run once after migration v49. Back up the database before running.
-- Existing submissions remain valid and are intentionally left ungrouped (NULL).

ALTER TABLE document_files
  ADD COLUMN submission_batch_key CHAR(36) NULL AFTER submission_request_key,
  ADD KEY idx_document_files_submission_batch (submission_batch_key, review_status, uploaded_at);
