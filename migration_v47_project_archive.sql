-- QLTK v47: lưu trữ Project mà không xóa dữ liệu nghiệp vụ.
-- Chạy một lần trên database QLTK hiện tại.
ALTER TABLE projects
  ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER status,
  ADD COLUMN archived_by INT UNSIGNED NULL DEFAULT NULL AFTER archived_at,
  ADD KEY idx_projects_archived_at (archived_at),
  ADD CONSTRAINT fk_projects_archived_by FOREIGN KEY (archived_by) REFERENCES users(id) ON DELETE SET NULL;
