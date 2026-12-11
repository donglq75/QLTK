-- QLTK migration v8: MPP/WBS submission and director approval workflow
-- Run once after migration v7. Back up the database first.
ALTER TABLE project_schedules
  ADD COLUMN approval_status ENUM('draft','pending_approval','approved','rejected') NOT NULL DEFAULT 'approved',
  ADD COLUMN submitted_by INT UNSIGNED NULL,
  ADD COLUMN submitted_at DATETIME NULL,
  ADD COLUMN approved_by INT UNSIGNED NULL,
  ADD COLUMN approved_at DATETIME NULL,
  ADD COLUMN approval_note TEXT NULL,
  ADD KEY idx_schedule_approval (project_id, approval_status, imported_at),
  ADD CONSTRAINT fk_schedule_submitted_by FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_schedule_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL;
CREATE TABLE IF NOT EXISTS project_schedule_approval_events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT UNSIGNED NOT NULL,
  event_key ENUM('submitted','approved','rejected') NOT NULL,
  actor_id INT UNSIGNED NOT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_schedule_approval_event (schedule_id, created_at),
  CONSTRAINT fk_schedule_approval_event_schedule FOREIGN KEY (schedule_id) REFERENCES project_schedules(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_approval_event_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
