-- QLTK migration v7: time-limited director approval recall
-- Run once in phpMyAdmin after migration v6 on the QLTK database.
-- Existing approved versions remain eligible for recall only after GĐB sets a deadline.
ALTER TABLE document_files
  ADD COLUMN recall_period_days INT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN recall_expires_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN recall_deadline_set_by INT UNSIGNED NULL DEFAULT NULL,
  ADD KEY idx_document_files_recall_expiry (recall_expires_at),
  ADD CONSTRAINT fk_document_files_recall_setter FOREIGN KEY (recall_deadline_set_by) REFERENCES users(id) ON DELETE SET NULL;
