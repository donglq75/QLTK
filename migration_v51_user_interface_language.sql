-- QLTK migration v51: persist each user's interface language preference.
-- Run once after migration v50. Back up the database first.
ALTER TABLE users
  ADD COLUMN ui_language ENUM('vi','en','zh') NOT NULL DEFAULT 'vi' AFTER avatar_path;
