-- QLTK migration v44: allow one compose draft to contain updates for multiple existing drawings.
-- Run once after migration v43. Back up the database first.
-- This adds a nullable per-page target; existing single-drawing drafts keep their current behavior.
ALTER TABLE compose_draft_pages
  ADD COLUMN update_document_id INT UNSIGNED NULL AFTER draft_id,
  ADD KEY idx_compose_draft_pages_update_document (update_document_id);
