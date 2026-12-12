-- QLTK migration v38: link external release recipients to Project Directory.
-- Run once after migration v37. Requires migration v22 (Project Directory units/members).
-- Back up the database first. Existing recipient rows remain readable and are not deleted.

ALTER TABLE design_release_recipients
  ADD COLUMN directory_unit_id INT UNSIGNED NULL AFTER discipline_id,
  ADD COLUMN directory_member_id INT UNSIGNED NULL AFTER directory_unit_id,
  ADD COLUMN snapshot_unit_name VARCHAR(200) NOT NULL DEFAULT '' AFTER organization_name,
  ADD COLUMN snapshot_contact_name VARCHAR(200) NOT NULL DEFAULT '',
  ADD COLUMN snapshot_email VARCHAR(190) NOT NULL DEFAULT '',
  ADD COLUMN snapshot_phone VARCHAR(40) NOT NULL DEFAULT '',
  ADD COLUMN snapshot_role_title VARCHAR(190) NOT NULL DEFAULT '',
  ADD COLUMN email_status VARCHAR(30) NOT NULL DEFAULT 'not_sent',
  ADD COLUMN email_sent_at DATETIME NULL,
  ADD COLUMN email_error VARCHAR(500) NOT NULL DEFAULT '',
  ADD KEY idx_release_recipient_directory_unit (directory_unit_id),
  ADD KEY idx_release_recipient_directory_member (directory_member_id),
  ADD KEY idx_release_recipient_email_status (package_id, email_status),
  ADD CONSTRAINT fk_release_recipient_directory_unit
    FOREIGN KEY (directory_unit_id) REFERENCES project_directory_units(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_release_recipient_directory_member
    FOREIGN KEY (directory_member_id) REFERENCES project_directory_members(id) ON DELETE SET NULL;
