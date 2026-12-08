-- QLTK migration v30: persist encrypted public release tokens.
-- Back up the database first. Run once after migration v29.
-- Existing active links created before v30 cannot be reconstructed from SHA-256 hashes.
-- The updated UI can issue a replacement QLTK token while reusing existing OneDrive permissions.

ALTER TABLE design_release_packages
  ADD COLUMN public_token_ciphertext TEXT NULL;
