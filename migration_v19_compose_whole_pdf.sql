-- QLTK migration v19: retain whether a composed PDF is a whole document or split pages
-- Run once after migration v18. Back up the database first.
ALTER TABLE compose_draft_pages
  ADD COLUMN is_whole_pdf TINYINT(1) NOT NULL DEFAULT 0 AFTER change_note;
