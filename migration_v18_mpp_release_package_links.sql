-- QLTK migration v18: link MPP tasks to design release packages
-- Run once after migration v17. Back up the database first.
-- Existing legacy links from MPP tasks to individual documents are preserved
-- for history; the MPP screen will use package-level links from this migration.

CREATE TABLE project_schedule_task_packages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_task_id INT UNSIGNED NOT NULL,
  package_id INT UNSIGNED NOT NULL,
  linked_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_schedule_task_package (schedule_task_id, package_id),
  KEY idx_schedule_task_packages_package (package_id),
  CONSTRAINT fk_schedule_task_packages_task
    FOREIGN KEY (schedule_task_id) REFERENCES project_schedule_tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_task_packages_package
    FOREIGN KEY (package_id) REFERENCES design_release_packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_task_packages_user
    FOREIGN KEY (linked_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
