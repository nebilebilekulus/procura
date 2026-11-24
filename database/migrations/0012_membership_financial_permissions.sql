-- Individual, organization-scoped financial privileges.
-- The grant table stores current grants; every grant/revoke is also recorded in audit_logs.
INSERT INTO permissions (id, code, name, description)
VALUES
(UUID(), 'financial.view', 'Financial review', 'View organization goods and financial review'),
(UUID(), 'financial.invoice.manage', 'Manage supplier invoices', 'Create and edit supplier invoices and delivery matching'),
(UUID(), 'financial.posting.manage', 'Manage invoice postings', 'Create and manage invoice posting attempts'),
(UUID(), 'financial.payment.manage', 'Manage supplier payments', 'Record and manage supplier invoice payments')
ON DUPLICATE KEY UPDATE
 name = VALUES(name), description = VALUES(description);

CREATE TABLE membership_permissions (
    organization_id CHAR(36) NOT NULL,
    membership_id CHAR(36) NOT NULL,
    permission_id CHAR(36) NOT NULL,
    granted_by_membership_id CHAR(36) NOT NULL,
    granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, membership_id, permission_id),
    KEY idx_membership_permissions_permission (permission_id),
    CONSTRAINT fk_membership_permissions_membership
      FOREIGN KEY (organization_id, membership_id)
      REFERENCES memberships (organization_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_membership_permissions_permission
      FOREIGN KEY (permission_id) REFERENCES permissions (id),
    CONSTRAINT fk_membership_permissions_granted_by
      FOREIGN KEY (organization_id, granted_by_membership_id)
      REFERENCES memberships (organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
