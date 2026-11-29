-- Organization-scoped password policy; defaults remain 4 characters and no complexity rules.
CREATE TABLE organization_password_policies (
  organization_id CHAR(36) NOT NULL,
  minimum_length TINYINT UNSIGNED NOT NULL DEFAULT 4,
  require_uppercase TINYINT(1) NOT NULL DEFAULT 0,
  require_lowercase TINYINT(1) NOT NULL DEFAULT 0,
  require_number TINYINT(1) NOT NULL DEFAULT 0,
  require_symbol TINYINT(1) NOT NULL DEFAULT 0,
  updated_by_membership_id CHAR(36) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (organization_id),
  CONSTRAINT chk_password_policy_minimum CHECK (minimum_length BETWEEN 4 AND 128),
  CONSTRAINT fk_password_policy_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT fk_password_policy_actor FOREIGN KEY (updated_by_membership_id, organization_id)
    REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

