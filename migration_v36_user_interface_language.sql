-- QLTK migration v36: persist each user's interface language.
-- Run once after migration v35. Back up the database first.
ALTER TABLE users
  ADD COLUMN ui_language ENUM('vi','en','zh') NOT NULL DEFAULT 'vi' AFTER avatar_path;
