-- Shared-hosting manual bundle for database/migrations/0017_location_manager_catalog_management.sql
-- Before running, confirm this migration is absent from schema_migrations.
-- Run only against the dedicated PROCURA database, one migration file at a time.
-- If any statement fails, STOP and inspect the schema; do not rerun blindly.
-- Grant catalog management to every existing location-manager role.
-- The permission is global; role grants remain organization-scoped.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT r.organization_id, r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.code = 'catalog.manage'
WHERE r.code = 'location_manager'
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- RECORD MIGRATION ONLY AFTER THE STATEMENT ABOVE SUCCEEDED.
INSERT INTO schema_migrations (migration, checksum, applied_at)
VALUES ('0017_location_manager_catalog_management.sql', '658e688f262625c6d5b2fb2c1fd82da1e1224d20713edee032055f06df68db6e', UTC_TIMESTAMP());
