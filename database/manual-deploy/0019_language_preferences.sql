-- Shared-hosting manual bundle for database/migrations/0019_language_preferences.sql
-- Before running, confirm this migration is absent from schema_migrations.
-- Run only against the dedicated PROCURA database, one migration file at a time.
-- If any statement fails, STOP and inspect the schema; do not rerun blindly.
-- Persist user language preference and organization default language.
-- NULL means inherit from the next locale priority level.
ALTER TABLE users
  ADD COLUMN language_preference VARCHAR(10) NULL AFTER full_name;

ALTER TABLE organizations
  ADD COLUMN default_language VARCHAR(10) NULL AFTER timezone;

-- RECORD MIGRATION ONLY AFTER ALL DDL ABOVE SUCCEEDED.
INSERT INTO schema_migrations (migration, checksum, applied_at)
VALUES ('0019_language_preferences.sql', '8fa95ab598a74dda06d04759a305018582206571a9001bc1d15f0ac987734a00', UTC_TIMESTAMP());
