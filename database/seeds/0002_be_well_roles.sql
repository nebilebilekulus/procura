-- Initial Be Well role and permission catalog.
-- Role-to-permission mapping is a pilot baseline and must be reviewed with business owners.
INSERT INTO permissions (id, code, description) VALUES
('40000000-0000-4000-8000-000000000001', 'dashboard.view', 'View the organization dashboard'),
('40000000-0000-4000-8000-000000000002', 'requisition.create', 'Create requisitions for an assigned location'),
('40000000-0000-4000-8000-000000000003', 'requisition.view_own', 'View requisitions created by the current user'),
('40000000-0000-4000-8000-000000000004', 'requisition.view_location', 'View requisitions for accessible locations'),
('40000000-0000-4000-8000-000000000005', 'requisition.manage_location', 'Manage requisitions for accessible locations'),
('40000000-0000-4000-8000-000000000006', 'catalog.view', 'View product catalog'),
('40000000-0000-4000-8000-000000000007', 'catalog.manage', 'Manage product catalog'),
('40000000-0000-4000-8000-000000000008', 'supplier.view', 'View suppliers'),
('40000000-0000-4000-8000-000000000009', 'supplier.manage', 'Manage suppliers and product mappings'),
('40000000-0000-4000-8000-000000000010', 'purchase_order.view', 'View purchase orders'),
('40000000-0000-4000-8000-000000000011', 'purchase_order.manage', 'Create and manage purchase orders'),
('40000000-0000-4000-8000-000000000012', 'delivery.receive', 'Record deliveries and received quantities'),
('40000000-0000-4000-8000-000000000013', 'reports.view', 'View operational reports'),
('40000000-0000-4000-8000-000000000014', 'users.manage', 'Manage organization users and memberships'),
('40000000-0000-4000-8000-000000000015', 'roles.manage', 'Manage organization roles and permissions'),
('40000000-0000-4000-8000-000000000016', 'audit.view', 'View organization audit history'),
('40000000-0000-4000-8000-000000000017', 'organization.manage', 'Manage organization settings'),
('40000000-0000-4000-8000-000000000018', 'requisition.quantity_override', 'Approve additional requisition quantities')
ON DUPLICATE KEY UPDATE description = VALUES(description);

INSERT INTO roles (id, organization_id, code, name, is_system, created_at) VALUES
('41000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001', 'employee', 'Zaposleni', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000001', 'location_manager', 'Menadžer lokacije', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000003', '10000000-0000-4000-8000-000000000001', 'procurement', 'Nabavka', 1, UTC_TIMESTAMP()),
('41000000-0000-4000-8000-000000000004', '10000000-0000-4000-8000-000000000001', 'org_admin', 'Administrator organizacije', 1, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE name = VALUES(name), is_system = VALUES(is_system);

-- Employee
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000001', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.create', 'requisition.view_own', 'catalog.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Location manager
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000002', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.create', 'requisition.view_own', 'requisition.view_location',
                 'requisition.manage_location', 'catalog.view', 'catalog.manage', 'supplier.view', 'reports.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Procurement
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000003', p.id
FROM permissions p
WHERE p.code IN ('dashboard.view', 'requisition.view_location', 'requisition.manage_location',
                 'catalog.view', 'catalog.manage', 'supplier.view', 'supplier.manage',
                 'purchase_order.view', 'purchase_order.manage', 'delivery.receive', 'reports.view', 'audit.view')
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);

-- Organization admin receives all current permissions.
INSERT INTO role_permissions (organization_id, role_id, permission_id)
SELECT '10000000-0000-4000-8000-000000000001', '41000000-0000-4000-8000-000000000004', p.id
FROM permissions p
ON DUPLICATE KEY UPDATE permission_id = VALUES(permission_id);
