-- QLTK migration v8: upload composition metadata and monotonic drawing versions
-- Run once after migration v7. Back up the database first.
-- Drafts and editable-source linking are added in a later Phase 2 migration.

CREATE TABLE project_consultants (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  consultant_code VARCHAR(60) NOT NULL,
  consultant_name VARCHAR(190) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_consultant_code (project_id, consultant_code),
  KEY idx_project_consultants_active (project_id, active, consultant_name),
  CONSTRAINT fk_project_consultants_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_consultants_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE documents
  ADD COLUMN project_consultant_id INT UNSIGNED NULL AFTER discipline_id,
  ADD COLUMN document_identity_key CHAR(64) NOT NULL DEFAULT '' AFTER doc_code,
  ADD COLUMN short_title VARCHAR(180) NOT NULL DEFAULT '' AFTER title,
  ADD COLUMN description TEXT NULL AFTER short_title,
  ADD COLUMN last_sequence_no INT UNSIGNED NOT NULL DEFAULT 0 AFTER current_revision,
  ADD KEY idx_documents_identity (project_id, document_identity_key),
  ADD KEY idx_documents_consultant (project_consultant_id),
  ADD CONSTRAINT fk_documents_project_consultant FOREIGN KEY (project_consultant_id) REFERENCES project_consultants(id) ON DELETE SET NULL;

ALTER TABLE document_files
  ADD COLUMN sequence_no INT UNSIGNED NOT NULL DEFAULT 0 AFTER revision,
  ADD COLUMN original_filename VARCHAR(255) NOT NULL DEFAULT '' AFTER file_name,
  ADD COLUMN short_title VARCHAR(180) NOT NULL DEFAULT '' AFTER original_filename,
  ADD COLUMN description TEXT NULL AFTER short_title,
  ADD COLUMN change_note TEXT NULL AFTER description,
  ADD COLUMN file_sha256 CHAR(64) NOT NULL DEFAULT '' AFTER mime_type,
  ADD COLUMN submitted_at DATETIME NULL AFTER uploaded_at,
  ADD KEY idx_document_files_sequence (document_id, sequence_no),
  ADD KEY idx_document_files_sha256 (file_sha256);

-- Give legacy catalog records a stable, non-colliding identity before enforcing uniqueness.
UPDATE documents SET document_identity_key = SHA2(CONCAT('legacy-document-', id), 256)
WHERE document_identity_key = '';

ALTER TABLE documents
  ADD UNIQUE KEY uq_documents_identity (project_id, document_identity_key);

-- Continue new automatic versions after all existing file records for each drawing.
UPDATE documents d
SET d.last_sequence_no = (
  SELECT COUNT(*)
  FROM document_files f
  WHERE f.document_id = d.id
);

-- Existing records retain their historical revision labels and are not renamed.


-- QLTK migration v9: retain the original multi-page PDF bundle relationship.
-- Run once after v8. Existing records remain valid as standalone drawings.
ALTER TABLE documents
  ADD COLUMN submission_group_key CHAR(36) NULL AFTER document_identity_key,
  ADD COLUMN submission_source_name VARCHAR(255) NOT NULL DEFAULT '' AFTER submission_group_key,
  ADD COLUMN submission_page_no SMALLINT UNSIGNED NULL AFTER submission_source_name,
  ADD COLUMN submission_page_count SMALLINT UNSIGNED NULL AFTER submission_page_no,
  ADD KEY idx_documents_submission_group (submission_group_key, submission_page_no, id);
