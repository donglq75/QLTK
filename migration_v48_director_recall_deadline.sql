-- QLTK migration v48: time-limited director approval recall.
-- Run once after the database's currently installed migration v47.
-- Back up the database first. Each DDL operation checks for an existing object,
-- so this migration can safely skip columns/index/FK already created manually.
-- It does not modify existing approval records; historical approved files remain
-- without an expiry until GĐB explicitly configures one in document_review.php.

SET @qltk_db := DATABASE();

SET @qltk_sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA=@qltk_db AND TABLE_NAME='document_files'
     AND COLUMN_NAME='recall_period_days') = 0,
  'ALTER TABLE document_files ADD COLUMN recall_period_days INT UNSIGNED NULL DEFAULT NULL',
  'SELECT ''SKIP: document_files.recall_period_days already exists'''
);
PREPARE qltk_stmt FROM @qltk_sql; EXECUTE qltk_stmt; DEALLOCATE PREPARE qltk_stmt;

SET @qltk_sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA=@qltk_db AND TABLE_NAME='document_files'
     AND COLUMN_NAME='recall_expires_at') = 0,
  'ALTER TABLE document_files ADD COLUMN recall_expires_at DATETIME NULL DEFAULT NULL',
  'SELECT ''SKIP: document_files.recall_expires_at already exists'''
);
PREPARE qltk_stmt FROM @qltk_sql; EXECUTE qltk_stmt; DEALLOCATE PREPARE qltk_stmt;

SET @qltk_sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA=@qltk_db AND TABLE_NAME='document_files'
     AND COLUMN_NAME='recall_deadline_set_by') = 0,
  'ALTER TABLE document_files ADD COLUMN recall_deadline_set_by INT UNSIGNED NULL DEFAULT NULL',
  'SELECT ''SKIP: document_files.recall_deadline_set_by already exists'''
);
PREPARE qltk_stmt FROM @qltk_sql; EXECUTE qltk_stmt; DEALLOCATE PREPARE qltk_stmt;

SET @qltk_sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA=@qltk_db AND TABLE_NAME='document_files'
     AND INDEX_NAME='idx_document_files_recall_expiry') = 0,
  'ALTER TABLE document_files ADD KEY idx_document_files_recall_expiry (recall_expires_at)',
  'SELECT ''SKIP: idx_document_files_recall_expiry already exists'''
);
PREPARE qltk_stmt FROM @qltk_sql; EXECUTE qltk_stmt; DEALLOCATE PREPARE qltk_stmt;

SET @qltk_sql := IF(
  (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA=@qltk_db AND TABLE_NAME='document_files'
     AND CONSTRAINT_NAME='fk_document_files_recall_setter'
     AND CONSTRAINT_TYPE='FOREIGN KEY') = 0,
  'ALTER TABLE document_files ADD CONSTRAINT fk_document_files_recall_setter FOREIGN KEY (recall_deadline_set_by) REFERENCES users(id) ON DELETE SET NULL',
  'SELECT ''SKIP: fk_document_files_recall_setter already exists'''
);
PREPARE qltk_stmt FROM @qltk_sql; EXECUTE qltk_stmt; DEALLOCATE PREPARE qltk_stmt;
