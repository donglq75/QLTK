-- QLTK migration v39: track public-link email delivery separately from the release approval email.
-- Run once after migration v38. Back up the database first.
-- Existing recipient snapshots and email history are preserved.

ALTER TABLE design_release_recipients
  ADD COLUMN public_link_email_status VARCHAR(30) NOT NULL DEFAULT 'not_sent' AFTER email_error,
  ADD COLUMN public_link_email_sent_at DATETIME NULL AFTER public_link_email_status,
  ADD COLUMN public_link_email_error VARCHAR(500) NOT NULL DEFAULT '' AFTER public_link_email_sent_at,
  ADD KEY idx_release_recipient_public_link_email (package_id, public_link_email_status);
