-- QLTK migration v26: idempotent document submission requests.
-- Back up the database before running. Execute once before deploying the matching PHP files.
-- Existing historical document versions remain unchanged (NULL request keys).
ALTER TABLE document_files
  ADD COLUMN submission_request_key CHAR(64) NULL AFTER file_sha256,
  ADD UNIQUE KEY uq_document_files_submission_request (submission_request_key);
