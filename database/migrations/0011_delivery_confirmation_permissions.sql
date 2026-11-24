-- Explicit permission for delivery-note communication and stock-entry confirmation.
INSERT INTO permissions (id, code, description) VALUES
('40000000-0000-4000-8000-000000000019', 'delivery.confirm', 'Confirm delivery-note communication and stock-entry status')
ON DUPLICATE KEY UPDATE description = VALUES(description);

-- Receiving is a location-scoped operational task. Staff, location managers,
-- procurement and organization administrators receive only the explicit
-- receiving/confirmation permissions; no financial permissions are implied.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT r.organization_id, r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.code IN ('delivery.receive', 'delivery.confirm')
WHERE r.code IN ('employee', 'location_manager', 'procurement', 'org_admin')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
