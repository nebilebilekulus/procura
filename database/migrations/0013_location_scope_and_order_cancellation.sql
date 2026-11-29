-- Explicit location scope and permission-based purchase-order cancellation.
ALTER TABLE memberships
  ADD COLUMN location_access_scope VARCHAR(20) NOT NULL DEFAULT 'assigned'
  AFTER status;

UPDATE memberships m
INNER JOIN membership_roles mr ON mr.membership_id = m.id AND mr.organization_id = m.organization_id
INNER JOIN roles r ON r.id = mr.role_id AND r.organization_id = mr.organization_id
SET m.location_access_scope = 'all'
WHERE r.code = 'procurement';

INSERT INTO permissions (id, code, description)
VALUES (UUID(), 'purchase_order.cancel_any', 'Cancel draft and sent purchase orders')
ON DUPLICATE KEY UPDATE description = VALUES(description);

INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT r.organization_id, r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.code = 'purchase_order.cancel_any'
WHERE r.code IN ('procurement', 'finance', 'org_admin')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
