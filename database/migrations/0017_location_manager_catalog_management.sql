-- Grant location managers product and category catalog management.
-- Keep the permission tenant-scoped and preserve all existing role grants.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT r.organization_id, r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.code = 'catalog.manage'
WHERE r.organization_id = '10000000-0000-4000-8000-000000000001'
  AND r.code = 'location_manager'
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
