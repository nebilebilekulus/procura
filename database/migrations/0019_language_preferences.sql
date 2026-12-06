-- Persist user language preference and organization default language.
-- NULL means inherit from the next locale priority level.
ALTER TABLE users
  ADD COLUMN language_preference VARCHAR(10) NULL AFTER full_name;

ALTER TABLE organizations
  ADD COLUMN default_language VARCHAR(10) NULL AFTER timezone;
