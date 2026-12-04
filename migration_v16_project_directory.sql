-- QLTK migration v16: per-project distribution directory
-- Run once after migration v15. Back up the database first.
-- Contacts are deactivated rather than deleted so directory changes remain traceable.

CREATE TABLE project_directory_contacts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  party_name VARCHAR(200) NOT NULL,
  contact_type ENUM('shared_mailbox','authorized_person','additional_cc') NOT NULL,
  display_name VARCHAR(200) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL,
  role_title VARCHAR(190) NOT NULL DEFAULT '',
  receive_default TINYINT(1) NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  notes VARCHAR(500) NOT NULL DEFAULT '',
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_directory_email_type (project_id, email, contact_type),
  KEY idx_project_directory_project_active (project_id, active, contact_type),
  KEY idx_project_directory_party (project_id, party_name),
  CONSTRAINT fk_project_directory_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_directory_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_directory_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_directory_events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  contact_id INT UNSIGNED NULL,
  event_key VARCHAR(40) NOT NULL,
  actor_id INT UNSIGNED NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_project_directory_events_project (project_id, created_at),
  KEY idx_project_directory_events_contact (contact_id, created_at),
  CONSTRAINT fk_project_directory_event_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_directory_event_contact FOREIGN KEY (contact_id) REFERENCES project_directory_contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_directory_event_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
