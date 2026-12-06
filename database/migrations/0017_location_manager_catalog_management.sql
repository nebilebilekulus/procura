-- Grant catalog management to every existing location-manager role.
-- The permission is global; role grants remain organization-scoped.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT r.organization_id, r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.code = 'catalog.manage'
WHERE r.code = 'location_manager'
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
