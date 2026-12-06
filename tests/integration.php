<?php
declare(strict_types=1);

use Procura\Audit\AuditLogger;
use Procura\Admin\AdminService;
use Procura\Auth\AuthService;
use Procura\Auth\Authorization;
use Procura\Core\Config;
use Procura\Core\Database;
use Procura\Catalog\CatalogService;
use Procura\Catalog\CatalogImportService;
use Procura\Catalog\ProductSearchService;
use Procura\Catalog\ProductMediaService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Procura\Suppliers\SupplierService;
use Procura\Requisitions\RequisitionService;
use Procura\Requisitions\DuplicateDemandException;
use Procura\Purchasing\PurchaseOrderService;
use Procura\Receiving\DeliveryService;

require dirname(__DIR__) . '/app/bootstrap.php';

/**
 * Integration checks for authentication, tenant boundaries and audit writes.
 *
 * Fixtures are written to a disposable test database. Service methods own
 * their transactions, so the test must not wrap them in a second transaction.
 * The database-name guard prevents accidental execution against pilot data.
 */
$databaseName = Config::get('DB_DATABASE', '');
if (!is_string($databaseName) || !str_ends_with($databaseName, '_test')) {
    fwrite(STDERR, "Refusing integration tests: DB_DATABASE must end with _test.\n");
    exit(2);
}

try {
    $db = Database::connection();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot connect to integration test database: ' . $exception->getMessage() . PHP_EOL);
    exit(2);
}
$checks = [];

$assert = static function (string $name, bool $passed) use (&$checks): void {
    $checks[$name] = $passed;
};

$assert('product_search_normalizes_latin_diacritics', ProductSearchService::normalize('ČOKOLADA ŠEĆER ŽITO') === 'cokolada secer zito');
$assert('product_search_normalizes_serbian_cyrillic', ProductSearchService::normalize('ЏЕМ ЉУТИ НЊ') === 'dzem ljuti nnj');
$assert('product_search_normalizes_spacing_and_punctuation', ProductSearchService::normalize('  Coca   Cola-2L  ') === 'coca cola 2l');

$assert('supplier_legal_registry_schema', (function () use ($db): bool {
    $columns = $db->query('SHOW COLUMNS FROM suppliers')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['pib', 'registration_number', 'jbkjs', 'vat_registered', 'is_customer', 'is_supplier'] as $column) {
        if (!in_array($column, $columns, true)) {
            return false;
        }
    }
    return true;
})());

$supplierMatcher = new \Procura\Suppliers\SupplierImportMatcher();
$supplierPreview = $supplierMatcher->preview([
    ['Naziv' => 'METRO', 'PIB' => '100000001', 'Dobavljač' => 'Da'],
    ['Naziv' => 'Existing by name', 'PIB' => '', 'Dobavljač' => 'Da'],
    ['Naziv' => 'Lokal', 'PIB' => '000000000', 'Dobavljač' => 'Da'],
    ['Naziv' => 'Not a supplier', 'PIB' => '100000002', 'Dobavljač' => 'Ne'],
], [
    ['id' => 'supplier-pib-match', 'name' => 'Metro Cash & Carry', 'pib' => '100000001', 'registration_number' => null],
    ['id' => 'supplier-name-candidate', 'name' => 'Existing by name', 'pib' => null, 'registration_number' => null],
]);
$assert('supplier_import_matches_by_pib_first', $supplierPreview[0]['status'] === 'matched'
    && $supplierPreview[0]['match_method'] === 'pib'
    && $supplierPreview[0]['match_supplier_id'] === 'supplier-pib-match');
$assert('supplier_import_name_match_requires_manual_review', $supplierPreview[1]['status'] === 'manual_review'
    && $supplierPreview[1]['match_method'] === 'exact_name_candidate');
$assert('supplier_import_zero_pib_requires_manual_review', $supplierPreview[2]['status'] === 'manual_review');
$assert('supplier_import_zero_padded_pib_requires_manual_review', $supplierPreview[2]['reason'] === 'PIB is zero; do not import as a regular legal supplier.');
$assert('supplier_import_excludes_non_supplier_rows', $supplierPreview[3]['status'] === 'excluded');
$assert('supplier_import_uses_excel_row_numbers', $supplierPreview[0]['row'] === 2 && $supplierPreview[3]['row'] === 5);
$registrationPreview = $supplierMatcher->preview([
    ['Naziv' => 'Matched by MB', 'PIB' => '', 'Matični broj' => '12345678', 'Dobavljač' => 'Da'],
], [
    ['id' => 'supplier-mb-match', 'name' => 'Existing entity', 'pib' => null, 'registration_number' => '12345678'],
]);
$assert('supplier_import_matches_by_registration_number', $registrationPreview[0]['status'] === 'matched'
    && $registrationPreview[0]['match_method'] === 'registration_number'
    && $registrationPreview[0]['match_supplier_id'] === 'supplier-mb-match');
$conflictPreview = $supplierMatcher->preview([
    ['Naziv' => 'Conflicting identity', 'PIB' => '100000001', 'Matični broj' => '12345678', 'Dobavljač' => 'Da'],
], [
    ['id' => 'supplier-pib', 'name' => 'First entity', 'pib' => '100000001', 'registration_number' => null],
    ['id' => 'supplier-mb', 'name' => 'Second entity', 'pib' => null, 'registration_number' => '12345678'],
]);
$assert('supplier_import_rejects_conflicting_legal_identifiers', $conflictPreview[0]['status'] === 'manual_review');
$duplicateSourcePreview = $supplierMatcher->preview([
    ['Naziv' => 'Duplicate A', 'PIB' => '100000001', 'Dobavljač' => 'Da'],
    ['Naziv' => 'Duplicate B', 'PIB' => '100000001', 'Dobavljač' => 'Da'],
], []);
$assert('supplier_import_detects_duplicate_source_identifiers', $duplicateSourcePreview[0]['status'] === 'manual_review'
    && $duplicateSourcePreview[1]['status'] === 'manual_review');
$invalidIdentifierPreview = $supplierMatcher->preview([
    ['Naziv' => 'Bad PIB', 'PIB' => '1234', 'Dobavljač' => 'Da'],
], []);
$assert('supplier_import_rejects_malformed_legal_identifier', $invalidIdentifierPreview[0]['status'] === 'manual_review');
$scriptMatchPreview = $supplierMatcher->preview([
    ['Naziv' => 'Џонини', 'PIB' => '', 'Dobavljač' => 'Da'],
], [
    ['id' => 'supplier-cyrillic-name', 'name' => 'Džonini', 'pib' => null, 'registration_number' => null],
]);
$assert('supplier_import_normalizes_serbian_cyrillic_names', $scriptMatchPreview[0]['status'] === 'manual_review'
    && $scriptMatchPreview[0]['match_method'] === 'exact_name_candidate');



$outOfScopeSchemaTables = [
    'supplier_invoices',
    'supplier_invoice_deliveries',
    'supplier_invoice_items',
    'supplier_invoice_item_deliveries',
    'supplier_invoice_postings',
    'supplier_invoice_payments',
    'integration_connections',
    'integration_entity_mappings',
    'integration_sync_runs',
];
foreach ($outOfScopeSchemaTables as $tableName) {
    $tableCheck = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :table_name'
    );
    $tableCheck->execute(['table_name' => $tableName]);
    $assert('schema_excludes_out_of_scope_table_' . $tableName, (int) $tableCheck->fetchColumn() === 0);
}
$deliveryColumns = $db->query('SHOW COLUMNS FROM deliveries')->fetchAll(PDO::FETCH_COLUMN);
$assert(
    'delivery_stock_entry_confirmation_schema',
    in_array('stock_entry_status', $deliveryColumns, true)
    && in_array('stock_entered_at', $deliveryColumns, true)
    && in_array('stock_entered_by_membership_id', $deliveryColumns, true)
);
$assert(
    'delivery_confirmation_communication_schema',
    in_array('communication_notified', $deliveryColumns, true)
    && in_array('confirmed_by_membership_id', $deliveryColumns, true)
    && in_array('confirmed_at', $deliveryColumns, true)
);
$assert(
    'delivery_idempotency_schema',
    in_array('idempotency_key', $deliveryColumns, true)
    && in_array('request_fingerprint', $deliveryColumns, true)
);

$uuid = static function (): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
};

$now = date('Y-m-d H:i:s');
$organizationA = $uuid();
$organizationB = $uuid();
$userId = $uuid();
$membershipA = $uuid();
$membershipB = $uuid();
$locationA = $uuid();
$locationB = $uuid();
$locationC = $uuid();
$roleA = $uuid();
$roleB = $uuid();
$permissionId = $uuid();
$email = 'integration-' . bin2hex(random_bytes(6)) . '@procura.test';
$password = 'Test-only-' . bin2hex(random_bytes(12));
$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$permissionCode = 'integration.test.' . bin2hex(random_bytes(5));

try {
    // One user belongs to two organizations to exercise tenant boundaries.
    $insertOrganization = $db->prepare(
        'INSERT INTO organizations (id, name, slug, status, timezone, created_at, updated_at)
         VALUES (:id, :name, :slug, \'active\', \'Europe/Belgrade\', :created_at, :updated_at)'
    );
    foreach ([
        [$organizationA, 'PROCURA Test A', 'procura-test-a-' . bin2hex(random_bytes(3))],
        [$organizationB, 'PROCURA Test B', 'procura-test-b-' . bin2hex(random_bytes(3))],
    ] as [$id, $name, $slug]) {
        $insertOrganization->execute([
            'id' => $id,
            'name' => $name,
            'slug' => $slug,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $db->prepare(
        'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at, updated_at)
         VALUES (:id, :email, :password_hash, :full_name, 1, :created_at, :updated_at)'
    )->execute([
        'id' => $userId,
        'email' => $email,
        'password_hash' => $passwordHash,
        'full_name' => 'PROCURA Integration Test',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insertMembership = $db->prepare(
        'INSERT INTO memberships (id, organization_id, user_id, status, created_at, updated_at)
         VALUES (:id, :organization_id, :user_id, \'active\', :created_at, :updated_at)'
    );
    foreach ([[$membershipA, $organizationA], [$membershipB, $organizationB]] as [$membershipId, $organizationId]) {
        $insertMembership->execute([
            'id' => $membershipId,
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $insertLocation = $db->prepare(
        'INSERT INTO locations (id, organization_id, code, name, is_active, created_at, updated_at)
         VALUES (:id, :organization_id, :code, :name, 1, :created_at, :updated_at)'
    );
    foreach ([
        [$locationA, $organizationA, 'TEST-A', 'Test Location A'],
        [$locationB, $organizationB, 'TEST-B', 'Test Location B'],
        [$locationC, $organizationA, 'TEST-C', 'Test Location C'],
    ] as [$locationId, $organizationId, $code, $name]) {
        $insertLocation->execute([
            'id' => $locationId,
            'organization_id' => $organizationId,
            'code' => $code,
            'name' => $name,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $insertRole = $db->prepare(
        'INSERT INTO roles (id, organization_id, code, name, is_system, created_at)
         VALUES (:id, :organization_id, :code, :name, 0, :created_at)'
    );
    $insertRole->execute([
        'id' => $roleA, 'organization_id' => $organizationA,
        'code' => 'integration_a', 'name' => 'Integration A', 'created_at' => $now,
    ]);
    $insertRole->execute([
        'id' => $roleB, 'organization_id' => $organizationB,
        'code' => 'integration_b', 'name' => 'Integration B', 'created_at' => $now,
    ]);

    $db->prepare(
        'INSERT INTO permissions (id, code, description)
         VALUES (:id, :code, :description)'
    )->execute([
        'id' => $permissionId,
        'code' => $permissionCode,
        'description' => 'Temporary integration-test permission',
    ]);

    $insertRolePermission = $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         VALUES (:organization_id, :role_id, :permission_id)'
    );
    $insertRolePermission->execute([
        'organization_id' => $organizationA,
        'role_id' => $roleA,
        'permission_id' => $permissionId,
    ]);

    $usersManageQuery = $db->prepare('SELECT id FROM permissions WHERE code = :code LIMIT 1');
    $usersManageQuery->execute(['code' => 'users.manage']);
    $usersManagePermissionId = $usersManageQuery->fetchColumn();
    if ($usersManagePermissionId === false) {
        throw new RuntimeException('Missing users.manage permission seed.');
    }
    $insertRolePermission->execute([
        'organization_id' => $organizationA,
        'role_id' => $roleA,
        'permission_id' => $usersManagePermissionId,
    ]);
    $insertRolePermission->execute([
        'organization_id' => $organizationB,
        'role_id' => $roleB,
        'permission_id' => $permissionId,
    ]);

    // This fixture uses a custom role, so grant the exact permission required
    // by the delivery-confirmation integration scenario.
    $deliveryConfirmPermission = $db->prepare(
        'SELECT id FROM permissions WHERE code = :code LIMIT 1'
    );
    $deliveryConfirmPermission->execute(['code' => 'delivery.confirm']);
    $deliveryConfirmPermissionId = $deliveryConfirmPermission->fetchColumn();
    if ($deliveryConfirmPermissionId === false) {
        throw new RuntimeException('Missing delivery.confirm permission seed.');
    }
    $insertRolePermission->execute([
        'organization_id' => $organizationA,
        'role_id' => $roleA,
        'permission_id' => $deliveryConfirmPermissionId,
    ]);

    $insertMembershipRole = $db->prepare(
        'INSERT INTO membership_roles (organization_id, membership_id, role_id)
         VALUES (:organization_id, :membership_id, :role_id)'
    );
    $insertMembershipRole->execute([
        'organization_id' => $organizationA,
        'membership_id' => $membershipA,
        'role_id' => $roleA,
    ]);
    $insertMembershipRole->execute([
        'organization_id' => $organizationB,
        'membership_id' => $membershipB,
        'role_id' => $roleB,
    ]);

    $insertLocationAccess = $db->prepare(
        'INSERT INTO membership_location_access (organization_id, membership_id, location_id)
         VALUES (:organization_id, :membership_id, :location_id)'
    );
    $insertLocationAccess->execute([
        'organization_id' => $organizationA,
        'membership_id' => $membershipA,
        'location_id' => $locationA,
    ]);
    $assert('assigned_location_scope_allows_only_assigned_location',
        Authorization::canAccessLocation($membershipA, $organizationA, $locationA)
        && !Authorization::canAccessLocation($membershipA, $organizationA, $locationC));
    $db->prepare('UPDATE memberships SET location_access_scope = \'all\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $assert('organization_wide_location_scope_allows_other_active_location',
        Authorization::canAccessLocation($membershipA, $organizationA, $locationC));
    $db->prepare('UPDATE memberships SET location_access_scope = \'assigned\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $insertLocationAccess->execute([
        'organization_id' => $organizationB,
        'membership_id' => $membershipB,
        'location_id' => $locationB,
    ]);

    $adminService = new AdminService();
    $newMemberEmail = 'new-member-' . bin2hex(random_bytes(5)) . '@procura.test';
    $newMemberId = $adminService->createMembership(
        $membershipA, $organizationA, $newMemberEmail, 'Novi Član',
        'Initial-Password-Only-For-Test-2026', 'integration_a', [$locationA]
    );
    $newMemberRow = $db->prepare(
        'SELECT m.status, u.is_active, u.email
         FROM memberships m INNER JOIN users u ON u.id = m.user_id
         WHERE m.id = :membership_id AND m.organization_id = :organization_id'
    );
    $newMemberRow->execute(['membership_id' => $newMemberId, 'organization_id' => $organizationA]);
    $newMemberData = $newMemberRow->fetch();
    $assert('admin_creates_organization_membership', $newMemberData && $newMemberData['email'] === $newMemberEmail);
    $assert('admin_assigns_active_membership_and_location', $newMemberData && $newMemberData['status'] === 'active'
        && count($adminService->listUsers($membershipA, $organizationA)) >= 1);

    // Individual financial privileges are assigned by an organization admin
    // and remain isolated to the target membership and organization.
    $db->prepare('UPDATE roles SET code = \'org_admin\' WHERE id = :role_id AND organization_id = :organization_id')
        ->execute(['role_id' => $roleA, 'organization_id' => $organizationA]);
    $adminService->setMembershipPermissions(
        $membershipA, $organizationA, $newMemberId, ['financial.view']
    );
    $assert(
        'individual_financial_permission_grants_access_in_own_organization',
        Authorization::allows($newMemberId, $organizationA, 'financial.view')
    );
    $assert(
        'individual_financial_permission_is_tenant_scoped',
        !Authorization::allows($newMemberId, $organizationB, 'financial.view')
    );
    $individualGrants = $adminService->listMembershipPermissions(
        $membershipA, $organizationA, $newMemberId
    );
    $assert(
        'individual_financial_permission_records_granting_admin',
        count($individualGrants) === 1
        && $individualGrants[0]['code'] === 'financial.view'
        && $individualGrants[0]['granted_by_membership_id'] === $membershipA
    );
    $adminService->setMembershipPermissions($membershipA, $organizationA, $newMemberId, []);
    $assert(
        'individual_financial_permission_revocation_removes_access',
        !Authorization::allows($newMemberId, $organizationA, 'financial.view')
    );

    $auditGrant = $db->prepare(
        'SELECT before_data, after_data, actor_membership_id
         FROM audit_logs
         WHERE organization_id = :organization_id
           AND actor_membership_id = :actor_membership_id
           AND action = \'admin.membership_permissions.updated\'
           AND entity_id = :entity_id
         ORDER BY created_at DESC
         LIMIT 2'
    );
    $auditGrant->execute([
        'organization_id' => $organizationA,
        'actor_membership_id' => $membershipA,
        'entity_id' => $newMemberId,
    ]);
    $grantAuditRows = $auditGrant->fetchAll(PDO::FETCH_ASSOC);
    $grantAndRevokeAudited = count($grantAuditRows) === 2;
    $sawGrant = false;
    $sawRevoke = false;
    foreach ($grantAuditRows as $auditRow) {
        $beforeSnapshot = json_decode((string) $auditRow['before_data'], true);
        $afterSnapshot = json_decode((string) $auditRow['after_data'], true);
        $grantAndRevokeAudited = $grantAndRevokeAudited
            && $auditRow['actor_membership_id'] === $membershipA;
        if (($beforeSnapshot['permissions'] ?? null) === []
            && ($afterSnapshot['permissions'] ?? null) === ['financial.view']) {
            $sawGrant = true;
        }
        if (($beforeSnapshot['permissions'] ?? null) === ['financial.view']
            && ($afterSnapshot['permissions'] ?? null) === []) {
            $sawRevoke = true;
        }
    }
    $assert(
        'individual_financial_permission_grant_and_revoke_are_audited',
        $grantAndRevokeAudited && $sawGrant && $sawRevoke
    );
    $db->prepare('UPDATE roles SET code = \'integration_a\' WHERE id = :role_id AND organization_id = :organization_id')
        ->execute(['role_id' => $roleA, 'organization_id' => $organizationA]);

    $adminService->updateMembership($membershipA, $organizationA, $newMemberId, 'integration_a', [$locationA], false);
    $newMemberRow->execute(['membership_id' => $newMemberId, 'organization_id' => $organizationA]);
    $inactiveMemberData = $newMemberRow->fetch();
    $assert('admin_deactivates_membership_not_global_user', $inactiveMemberData
        && $inactiveMemberData['status'] === 'inactive' && (int) $inactiveMemberData['is_active'] === 1);
    $adminService->updateMembership($membershipA, $organizationA, $newMemberId, 'integration_a', [$locationA], true);
    $newMemberRow->execute(['membership_id' => $newMemberId, 'organization_id' => $organizationA]);
    $assert('admin_reactivates_organization_membership', $newMemberRow->fetch()['status'] === 'active');

    try {
        $adminService->createMembership(
            $membershipA, $organizationB, 'cross-tenant-admin-' . bin2hex(random_bytes(4)) . '@procura.test',
            'Cross Tenant', 'Initial-Password-Only-For-Test-2026', 'integration_b', [$locationB]
        );
        $adminTenantDenied = false;
    } catch (RuntimeException $exception) {
        $adminTenantDenied = true;
    }
    $assert('admin_denies_cross_tenant_membership_creation', $adminTenantDenied);

    $auth = new AuthService();
    $authenticated = $auth->authenticate($email, $password);
    $assert('login_accepts_valid_credentials', $authenticated !== null);
    $assert('login_rejects_invalid_password', $auth->authenticate($email, 'wrong-password') === null);
    $assert(
        'login_returns_only_active_memberships',
        $authenticated !== null && count($authenticated['memberships']) === 2
    );

    // Exercise the real HTTP login, organization selection, persisted language
    // preference, session and localized AJAX response against these fixtures.
    require __DIR__ . '/i18n_http_e2e.php';

    $assert(
        'permission_allowed_in_own_organization',
        Authorization::allows($membershipA, $organizationA, $permissionCode)
    );
    $assert(
        'permission_denied_for_wrong_organization_context',
        !Authorization::allows($membershipA, $organizationB, $permissionCode)
    );
    $assert(
        'location_allowed_for_assigned_location',
        Authorization::canAccessLocation($membershipA, $organizationA, $locationA)
    );
    $assert(
        'location_denied_for_other_organization_location',
        !Authorization::canAccessLocation($membershipA, $organizationA, $locationB)
    );

    // Model the location-manager role in this isolated tenant and assert its catalog grant.
    $managerRoleId = $uuid();
    $db->prepare(
        'INSERT INTO roles (id, organization_id, code, name, is_system, created_at)
         VALUES (:id, :org, \'location_manager\', \'Location manager test\', 1, UTC_TIMESTAMP())'
    )->execute(['id' => $managerRoleId, 'org' => $organizationA]);
    $managerCatalogPermissionId = $db->prepare(
        'SELECT id FROM permissions WHERE code = \'catalog.manage\''
    );
    $managerCatalogPermissionId->execute();
    $managerCatalogPermissionId = $managerCatalogPermissionId->fetchColumn();
    if ($managerCatalogPermissionId === false) {
        throw new RuntimeException('Missing catalog.manage permission seed.');
    }
    $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         VALUES (:org, :role, :permission)'
    )->execute([
        'org' => $organizationA,
        'role' => $managerRoleId,
        'permission' => $managerCatalogPermissionId,
    ]);
    $managerCatalogPermission = $db->prepare(
        'SELECT COUNT(*) FROM role_permissions rp
         INNER JOIN roles r ON r.id = rp.role_id AND r.organization_id = rp.organization_id
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE r.organization_id = :organization_id
           AND r.code = \'location_manager\' AND p.code = \'catalog.manage\''
    );
    $managerCatalogPermission->execute(['organization_id' => $organizationA]);
    $assert('location_manager_role_has_catalog_manage_permission', (int) $managerCatalogPermission->fetchColumn() === 1);
    $db->prepare(
        'INSERT INTO membership_roles (organization_id, membership_id, role_id)
         VALUES (:org, :membership, :role)'
    )->execute(['org' => $organizationA, 'membership' => $newMemberId, 'role' => $managerRoleId]);
    $managerHasEffectiveCatalogPermission = Authorization::allows($newMemberId, $organizationA, 'catalog.manage');
    $managerCannotManageSupplierRegistry = !Authorization::allows($newMemberId, $organizationA, 'supplier.manage');
    $managerCatalogService = new \Procura\Catalog\CatalogService();
    $managerTestCategoryId = $managerCatalogService->createCategory(
        $newMemberId, $organizationA, 'Manager-created integration category'
    );
    $managerSupplierMutationDenied = false;
    try {
        (new \Procura\Suppliers\SupplierService())->createSupplier(
            $newMemberId, $organizationA, 'Must not be created by location manager'
        );
    } catch (RuntimeException) {
        $managerSupplierMutationDenied = true;
    }
    $assert(
        'location_manager_effective_catalog_access_is_allowed_but_supplier_admin_is_denied',
        $managerHasEffectiveCatalogPermission && $managerCannotManageSupplierRegistry
        && $managerTestCategoryId !== '' && $managerSupplierMutationDenied
    );

    // Catalog and supplier services enforce tenant scope and audit writes.
    foreach (['catalog.view', 'catalog.manage', 'supplier.view', 'supplier.manage'] as $code) {
        // Permission codes are global and may already exist from the pilot seed.
        $findPermission = $db->prepare('SELECT id FROM permissions WHERE code = :code');
        $findPermission->execute(['code' => $code]);
        $id = $findPermission->fetchColumn();
        if ($id === false) {
            $id = $uuid();
            $db->prepare(
                'INSERT INTO permissions (id, code, description) VALUES (:id, :code, :description)'
            )->execute(['id' => $id, 'code' => $code, 'description' => 'Integration permission']);
        }

        $db->prepare(
            'INSERT INTO role_permissions (organization_id, role_id, permission_id)
             VALUES (:organization_id, :role_id, :permission_id)'
        )->execute([
            'organization_id' => $organizationA,
            'role_id' => $roleA,
            'permission_id' => $id,
        ]);
    }

    $unitId = $uuid();
    $db->prepare(
        'INSERT INTO units_of_measure (id, code, name, symbol) VALUES (:id, :code, :name, :symbol)'
    )->execute(['id' => $unitId, 'code' => 'IT-' . bin2hex(random_bytes(3)), 'name' => 'Test unit', 'symbol' => 'tu']);

    $catalog = new CatalogService();
    $suppliers = new SupplierService();

    $categoryId = $catalog->createCategory($membershipA, $organizationA, 'Test kategorija');
    $catalog->updateCategory($membershipA, $organizationA, $categoryId, 'Test kategorija izmenjena');
    $updatedCategory = array_values(array_filter(
        $catalog->listCategories($membershipA, $organizationA),
        static fn (array $row): bool => $row['id'] === $categoryId
    ))[0] ?? null;
    $assert(
        'catalog_category_update_persists',
        $updatedCategory !== null && $updatedCategory['name'] === 'Test kategorija izmenjena'
    );

    // Exercise the controlled XLSX import lifecycle against the disposable MariaDB database.
    $importService = new CatalogImportService();
    $workbook = new Spreadsheet();
    $sheet = $workbook->getActiveSheet();
    $sheet->setTitle('ARTIKLI');
    $headers = [
        'ID artikla', 'Naziv artikla (latinica)', 'Kategorija',
        'Dobavljač iz izvora', 'Jedinica mere', 'Aktivan', 'Napomena za proveru',
    ];
    foreach ($headers as $column => $header) {
        $sheet->setCellValue(Coordinate::stringFromColumnIndex($column + 1) . '1', $header);
    }
    $importSku = 'IMP-' . bin2hex(random_bytes(4));
    $importName = 'Uvozni test proizvod ' . bin2hex(random_bytes(3));
    $importValues = [$importSku, $importName, 'Test kategorija izmenjena', '', 'Test unit', 'Da', 'Kontrolni XLSX uvoz'];
    foreach ($importValues as $column => $value) {
        $sheet->setCellValue(Coordinate::stringFromColumnIndex($column + 1) . '2', $value);
    }
    $temporaryBase = tempnam(sys_get_temp_dir(), 'procura-import-');
    $workbookPath = $temporaryBase . '.xlsx';
    unlink($temporaryBase);
    (new Xlsx($workbook))->save($workbookPath);
    $workbook->disconnectWorksheets();

    $importBatchId = $importService->stageXlsx(
        $membershipA, $organizationA, $workbookPath, 'integration-catalog.xlsx'
    );
    unlink($workbookPath);
    $stagedBatch = $importService->getBatch($membershipA, $organizationA, $importBatchId);
    $assert(
        'catalog_import_stages_xlsx_without_creating_products',
        $stagedBatch['status'] === 'validated'
        && (int) $stagedBatch['total_rows'] === 1
        && count($stagedBatch['rows']) === 1
        && $stagedBatch['rows'][0]['applied_product_id'] === null
    );

    $approvalBlocked = false;
    try {
        $importService->approveBatch($membershipA, $organizationA, $importBatchId, 1);
    } catch (InvalidArgumentException) {
        $approvalBlocked = true;
    }
    $assert('catalog_import_requires_explicit_row_mapping_before_approval', $approvalBlocked);

    $importService->resolveRow(
        $membershipA, $organizationA, $importBatchId, 2,
        $categoryId, $unitId, 'not_applicable', null, 1, true
    );
    $mappedBatch = $importService->getBatch($membershipA, $organizationA, $importBatchId);
    $assert(
        'catalog_import_row_mapping_increments_batch_version',
        (int) $mappedBatch['version'] === 2
        && (int) $mappedBatch['rows'][0]['mapping_confirmed'] === 1
    );

    $staleApprovalRejected = false;
    try {
        $importService->approveBatch($membershipA, $organizationA, $importBatchId, 1);
    } catch (InvalidArgumentException) {
        $staleApprovalRejected = true;
    }
    $assert('catalog_import_rejects_stale_approval_version', $staleApprovalRejected);

    $importService->approveBatch($membershipA, $organizationA, $importBatchId, 2);
    $assert(
        'catalog_import_approves_exact_current_version',
        $importService->getBatch($membershipA, $organizationA, $importBatchId)['status'] === 'approved'
    );
    $appliedCount = $importService->applyBatch($membershipA, $organizationA, $importBatchId);
    $appliedBatch = $importService->getBatch($membershipA, $organizationA, $importBatchId);
    $importedProduct = $db->prepare(
        'SELECT id, category_id, base_unit_id, is_active FROM products
         WHERE organization_id = :org AND sku = :sku'
    );
    $importedProduct->execute(['org' => $organizationA, 'sku' => $importSku]);
    $imported = $importedProduct->fetch();
    $assert(
        'catalog_import_applies_product_and_links_source_row',
        $appliedCount === 1
        && $appliedBatch['status'] === 'applied'
        && $imported !== false
        && $imported['category_id'] === $categoryId
        && $imported['base_unit_id'] === $unitId
        && (int) $imported['is_active'] === 1
        && $appliedBatch['rows'][0]['applied_product_id'] === $imported['id']
    );

    $reapplyRejected = false;
    try {
        $importService->applyBatch($membershipA, $organizationA, $importBatchId);
    } catch (InvalidArgumentException) {
        $reapplyRejected = true;
    }
    $assert('catalog_import_cannot_be_applied_twice', $reapplyRejected);
    $preservedWorkbook = PROCURA_ROOT . '/storage/imports/' . $organizationA . '/' . $importBatchId . '.xlsx';
    if (is_file($preservedWorkbook)) { unlink($preservedWorkbook); }

    // A conflict introduced after approval must roll back every product in the batch.
    $rollbackWorkbook = new Spreadsheet();
    $rollbackSheet = $rollbackWorkbook->getActiveSheet();
    $rollbackSheet->setTitle('ARTIKLI');
    foreach ($headers as $column => $header) {
        $rollbackSheet->setCellValue(Coordinate::stringFromColumnIndex($column + 1) . '1', $header);
    }
    $rollbackSkuOne = 'RB1-' . bin2hex(random_bytes(4));
    $rollbackSkuTwo = 'RB2-' . bin2hex(random_bytes(4));
    $rollbackNameOne = 'Rollback prvi proizvod ' . bin2hex(random_bytes(3));
    $rollbackNameTwo = 'Rollback drugi proizvod ' . bin2hex(random_bytes(3));
    foreach ([
        [$rollbackSkuOne, $rollbackNameOne, 'Test kategorija izmenjena', '', 'Test unit', 'Da', 'Rollback test 1'],
        [$rollbackSkuTwo, $rollbackNameTwo, 'Test kategorija izmenjena', '', 'Test unit', 'Da', 'Rollback test 2'],
    ] as $rowIndex => $values) {
        foreach ($values as $column => $value) {
            $rollbackSheet->setCellValue(
                Coordinate::stringFromColumnIndex($column + 1) . (string) ($rowIndex + 2),
                $value
            );
        }
    }
    $rollbackTemporaryBase = tempnam(sys_get_temp_dir(), 'procura-rollback-');
    $rollbackWorkbookPath = $rollbackTemporaryBase . '.xlsx';
    unlink($rollbackTemporaryBase);
    (new Xlsx($rollbackWorkbook))->save($rollbackWorkbookPath);
    $rollbackWorkbook->disconnectWorksheets();
    $rollbackBatchId = $importService->stageXlsx(
        $membershipA, $organizationA, $rollbackWorkbookPath, 'integration-rollback.xlsx'
    );
    unlink($rollbackWorkbookPath);
    foreach ([2, 3] as $sourceRow) {
        $importService->resolveRow(
            $membershipA, $organizationA, $rollbackBatchId, $sourceRow,
            $categoryId, $unitId, 'not_applicable', null, 1, true
        );
    }
    $importService->approveBatch($membershipA, $organizationA, $rollbackBatchId, 3);
    $rollbackConflictProductId = $catalog->createProduct(
        $membershipA, $organizationA, 'Konflikt nakon odobrenja', $unitId, $categoryId, $rollbackSkuTwo
    );

    $atomicApplyRejected = false;
    try {
        $importService->applyBatch($membershipA, $organizationA, $rollbackBatchId);
    } catch (InvalidArgumentException) {
        $atomicApplyRejected = true;
    }
    $rollbackFirstProduct = $db->prepare(
        'SELECT COUNT(*) FROM products WHERE organization_id = :org AND sku = :sku'
    );
    $rollbackFirstProduct->execute(['org' => $organizationA, 'sku' => $rollbackSkuOne]);
    $rollbackBatchAfterFailure = $importService->getBatch(
        $membershipA, $organizationA, $rollbackBatchId
    );
    $assert(
        'catalog_import_rolls_back_all_rows_when_late_conflict_occurs',
        $atomicApplyRejected
        && (int) $rollbackFirstProduct->fetchColumn() === 0
        && $rollbackBatchAfterFailure['status'] === 'approved'
        && $rollbackBatchAfterFailure['rows'][0]['applied_product_id'] === null
        && $rollbackBatchAfterFailure['rows'][1]['applied_product_id'] === null
    );
    $rollbackPreservedWorkbook = PROCURA_ROOT . '/storage/imports/' . $organizationA . '/' . $rollbackBatchId . '.xlsx';
    if (is_file($rollbackPreservedWorkbook)) { unlink($rollbackPreservedWorkbook); }

    $emptyCategoryId = $catalog->createCategory($membershipA, $organizationA, 'Kategorija za deaktivaciju');
    $catalog->deactivateCategory($membershipA, $organizationA, $emptyCategoryId);
    $inactiveCategory = array_values(array_filter(
        $catalog->listCategories($membershipA, $organizationA),
        static fn (array $row): bool => $row['id'] === $emptyCategoryId
    ))[0] ?? null;
    $assert(
        'catalog_empty_category_can_be_deactivated',
        $inactiveCategory !== null && (int) $inactiveCategory['is_active'] === 0
    );

    $productId = $catalog->createProduct(
        $membershipA, $organizationA, 'Test proizvod', $unitId, $categoryId, 'SKU-' . bin2hex(random_bytes(3))
    );

    // Product media metadata: URL allowlist, persistence, audit and tenant authorization.
    $media = new ProductMediaService();
    $assert(
        'product_media_allows_no_image_and_no_external_url',
        $media->validateInput(null, null) === null
        && $media->validateInput(['error' => UPLOAD_ERR_NO_FILE], '') === null
    );
    $prevalidatedInvalidUrlRejected = false;
    try {
        $media->validateInput(null, 'javascript:alert(1)');
    } catch (InvalidArgumentException) {
        $prevalidatedInvalidUrlRejected = true;
    }
    $assert('product_media_prevalidation_rejects_invalid_optional_url', $prevalidatedInvalidUrlRejected);
    $media->update($membershipA, $organizationA, $productId, null, false, 'https://example.com/product');
    $mediaRow = $db->prepare(
        'SELECT image_path, external_url FROM products WHERE id = :id AND organization_id = :org'
    );
    $mediaRow->execute(['id' => $productId, 'org' => $organizationA]);
    $mediaData = $mediaRow->fetch();
    $assert(
        'product_media_accepts_and_persists_https_reference',
        $mediaData !== false && $mediaData['image_path'] === null
        && $mediaData['external_url'] === 'https://example.com/product'
    );
    $invalidMediaUrlRejected = false;
    try {
        $media->update($membershipA, $organizationA, $productId, null, false, 'javascript:alert(1)');
    } catch (InvalidArgumentException) {
        $invalidMediaUrlRejected = true;
    }
    $mediaRow->execute(['id' => $productId, 'org' => $organizationA]);
    $mediaAfterInvalidUrl = $mediaRow->fetch();
    $assert(
        'product_media_rejects_non_http_url_without_mutation',
        $invalidMediaUrlRejected && $mediaAfterInvalidUrl['external_url'] === 'https://example.com/product'
    );
    $assert(
        'product_media_without_image_returns_no_path',
        $media->authorizedImagePath($membershipA, $organizationA, $productId) === null
    );

    // A configured image directory inside the public document root must be rejected.
    $configValues = new ReflectionProperty(Config::class, 'values');
    $configValues->setAccessible(true);
    $originalConfig = $configValues->getValue();
    $unsafeDirectory = PROCURA_ROOT . '/public/.procura-test-product-images';
    $configValues->setValue(null, array_merge($originalConfig, [
        'PRODUCT_IMAGE_STORAGE_PATH' => $unsafeDirectory,
    ]));
    $db->prepare(
        'UPDATE products SET image_path = :image_path WHERE id = :id AND organization_id = :org'
    )->execute(['image_path' => 'unsafe-test.jpg', 'id' => $productId, 'org' => $organizationA]);
    $unsafeStorageRejected = false;
    try {
        $media->authorizedImagePath($membershipA, $organizationA, $productId);
    } catch (RuntimeException $exception) {
        $unsafeStorageRejected = str_contains($exception->getMessage(), 'izvan javnog direktorijuma');
    } finally {
        $db->prepare(
            'UPDATE products SET image_path = NULL WHERE id = :id AND organization_id = :org'
        )->execute(['id' => $productId, 'org' => $organizationA]);
        $configValues->setValue(null, $originalConfig);
        if (is_dir($unsafeDirectory)) {
            rmdir($unsafeDirectory);
        }
    }
    $assert('product_media_rejects_storage_inside_public_document_root', $unsafeStorageRejected);
    $crossTenantImageDenied = false;
    try {
        $media->authorizedImagePath($membershipB, $organizationB, $productId);
    } catch (RuntimeException) {
        $crossTenantImageDenied = true;
    }
    $assert('product_media_image_access_requires_catalog_permission_and_tenant_scope', $crossTenantImageDenied);
    $mediaAudit = $db->prepare(
        'SELECT COUNT(*) FROM audit_logs
         WHERE organization_id = :org AND actor_membership_id = :member
           AND entity_id = :product AND action = \'catalog.product.media_updated\''
    );
    $mediaAudit->execute(['org' => $organizationA, 'member' => $membershipA, 'product' => $productId]);
    $assert('product_media_metadata_change_is_audited', (int) $mediaAudit->fetchColumn() === 1);

    // Exercise real multipart uploads through PHP's HTTP SAPI so is_uploaded_file()
    // and move_uploaded_file() are tested rather than simulated from CLI.
    $httpMediaCommand = 'PROCURA_TEST_OTHER_MEMBERSHIP=' . escapeshellarg($membershipB)
        . ' PROCURA_TEST_OTHER_ORGANIZATION=' . escapeshellarg($organizationB)
        . ' bash ' . escapeshellarg(__DIR__ . '/product_media_http.sh')
        . ' ' . escapeshellarg($membershipA)
        . ' ' . escapeshellarg($organizationA)
        . ' ' . escapeshellarg($productId)
        . ' ' . escapeshellarg($userId);
    $httpMediaPipes = [];
    $httpMediaProcess = proc_open(
        $httpMediaCommand,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $httpMediaPipes,
        PROCURA_ROOT
    );
    if (is_resource($httpMediaProcess)) {
        fclose($httpMediaPipes[0]);
        $httpMediaOutput = stream_get_contents($httpMediaPipes[1]) . stream_get_contents($httpMediaPipes[2]);
        fclose($httpMediaPipes[1]);
        fclose($httpMediaPipes[2]);
        $httpMediaExit = proc_close($httpMediaProcess);
        fwrite(STDOUT, $httpMediaOutput);
        $assert('product_media_http_multipart_lifecycle_checks', $httpMediaExit === 0);
    } else {
        $assert('product_media_http_multipart_lifecycle_checks', false);
    }

    $supplierId = $suppliers->createSupplier(
        $membershipA, $organizationA, 'Test dobavljač', 'SUP-' . bin2hex(random_bytes(3))
    );

    foreach (['requisition.create', 'requisition.view_own', 'requisition.view_location', 'requisition.manage_location', 'purchase_order.manage', 'delivery.receive'] as $code) {
        $findPermission = $db->prepare('SELECT id FROM permissions WHERE code = :code');
        $findPermission->execute(['code' => $code]);
        $permission = $findPermission->fetchColumn();
        if ($permission === false) {
            $permission = $uuid();
            $db->prepare('INSERT INTO permissions (id, code, description) VALUES (:id, :code, :description)')
                ->execute(['id' => $permission, 'code' => $code, 'description' => 'Requisition integration permission']);
        }
        $db->prepare(
            'INSERT INTO role_permissions (organization_id, role_id, permission_id)
             VALUES (:org, :role, :permission)'
        )->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $permission]);
    }

    $approverUserId = $uuid();
    $approverMembershipId = $uuid();
    $approverEmail = 'approver-' . bin2hex(random_bytes(5)) . '@procura.test';
    $db->prepare(
        'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at, updated_at)
         VALUES (:id, :email, :hash, :name, 1, :created, :updated)'
    )->execute([
        'id' => $approverUserId, 'email' => $approverEmail,
        'hash' => password_hash('Approver-test-' . bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
        'name' => 'PROCURA Approver Test', 'created' => $now, 'updated' => $now,
    ]);
    $db->prepare(
        'INSERT INTO memberships (id, organization_id, user_id, status, created_at, updated_at)
         VALUES (:id, :org, :user, \'active\', :created, :updated)'
    )->execute([
        'id' => $approverMembershipId, 'org' => $organizationA,
        'user' => $approverUserId, 'created' => $now, 'updated' => $now,
    ]);
    $db->prepare(
        'INSERT INTO membership_roles (organization_id, membership_id, role_id)
         VALUES (:org, :member, :role)'
    )->execute(['org' => $organizationA, 'member' => $approverMembershipId, 'role' => $roleA]);
    $db->prepare(
        'INSERT INTO membership_location_access (organization_id, membership_id, location_id)
         VALUES (:org, :member, :location)'
    )->execute(['org' => $organizationA, 'member' => $approverMembershipId, 'location' => $locationA]);

    $overridePermission = $db->prepare('SELECT id FROM permissions WHERE code = \'requisition.quantity_override\'');
    $overridePermission->execute();
    $overridePermissionId = $overridePermission->fetchColumn();
    if ($overridePermissionId === false) {
        $overridePermissionId = $uuid();
        $db->prepare('INSERT INTO permissions (id, code, description) VALUES (:id, \'requisition.quantity_override\', :description)')
            ->execute(['id' => $overridePermissionId, 'description' => 'Approve additional requisition quantities']);
    }
    $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         VALUES (:org, :role, :permission)'
    )->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $overridePermissionId]);

    $requisitions = new RequisitionService();
    $createdRequisition = $requisitions->create(
        $membershipA, $organizationA, $locationA,
        [['product_id' => $productId, 'quantity' => '2.5', 'unit_id' => $unitId, 'selected_supplier_id' => $supplierId]],
        'Test zahtev'
    );
    $assert(
        'requisition_create_persists_header_and_line',
        $createdRequisition['requisition_id'] !== ''
        && count($createdRequisition['item_ids']) === 1
        && count($requisitions->listVisible($membershipA, $organizationA)) === 1
    );

    // The visible requisition list must honor both explicit assignments and
    // the organization-wide location scope used by Procurement memberships.
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationC, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $db->prepare('UPDATE memberships SET location_access_scope = \'all\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $allScopeVisible = count($requisitions->listVisible($membershipA, $organizationA)) === 1;
    $db->prepare('UPDATE memberships SET location_access_scope = \'assigned\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $assignedScopeHidden = count($requisitions->listVisible($membershipA, $organizationA)) === 0;
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationA, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $assert(
        'requisition_list_honors_all_and_assigned_location_scopes',
        $allScopeVisible && $assignedScopeHidden
    );

    $duplicateDetails = null;
    try {
        $requisitions->create(
            $membershipA, $organizationA, $locationA,
            [['product_id' => $productId, 'quantity' => '1', 'unit_id' => $unitId]]
        );
    } catch (DuplicateDemandException $exception) {
        $duplicateDetails = $exception->existingDemand();
    }
    $assert(
        'requisition_duplicate_ignores_supplier_and_returns_existing_demand',
        $duplicateDetails !== null
        && $duplicateDetails['request_number'] === $createdRequisition['request_number']
        && (string) $duplicateDetails['requested_quantity'] === '2.5000'
        && $duplicateDetails['selected_supplier_id'] === $supplierId
    );

    // A second PHP process must wait on the same organization/location/product
    // demand key and reject creation after the first transaction commits.
    $raceProductId = $catalog->createProduct(
        $membershipA, $organizationA, 'Concurrent duplicate requisition product',
        $unitId, $categoryId, 'REQ-RACE-' . bin2hex(random_bytes(4))
    );
    $db->beginTransaction();
    $db->prepare(
        'INSERT IGNORE INTO requisition_demand_locks (organization_id, location_id, product_id, created_at)
         VALUES (:org, :location, :product, UTC_TIMESTAMP())'
    )->execute(['org' => $organizationA, 'location' => $locationA, 'product' => $raceProductId]);
    $db->prepare(
        'SELECT product_id FROM requisition_demand_locks
         WHERE organization_id = :org AND location_id = :location AND product_id = :product FOR UPDATE'
    )->execute(['org' => $organizationA, 'location' => $locationA, 'product' => $raceProductId]);
    $raceReady = tempnam(sys_get_temp_dir(), 'procura-requisition-race-');
    if ($raceReady === false) { throw new RuntimeException('Cannot create requisition race signal.'); }
    unlink($raceReady);
    $raceCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/requisition_concurrency_worker.php') . ' '
        . implode(' ', array_map('escapeshellarg', [
            $membershipA, $organizationA, $locationA, $raceProductId, $unitId, '1', $raceReady,
        ]));
    $racePipes = [];
    $raceProcess = proc_open($raceCommand, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $racePipes, PROCURA_ROOT);
    $raceBlocked = false;
    if (is_resource($raceProcess)) {
        fclose($racePipes[0]);
        $raceDeadline = microtime(true) + 10;
        while (!is_file($raceReady) && microtime(true) < $raceDeadline) { usleep(20000); }
        if (is_file($raceReady)) {
            $raceWorkerId = (int) file_get_contents($raceReady);
            $raceProcessQuery = $db->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = :id');
            $raceDeadline = microtime(true) + 10;
            while (microtime(true) < $raceDeadline) {
                $raceProcessQuery->execute(['id' => $raceWorkerId]);
                if (str_contains((string) ($raceProcessQuery->fetchColumn() ?: ''), 'INSERT IGNORE INTO requisition_demand_locks')) {
                    $raceBlocked = true;
                    break;
                }
                usleep(20000);
            }
        }
        if ($raceBlocked) {
            $raceReqId = $uuid();
            $raceItemId = $uuid();
            $raceRequestNumber = 'REQ-RACE-' . strtoupper(bin2hex(random_bytes(4)));
            $db->prepare(
                'INSERT INTO requisitions
                 (id, organization_id, location_id, requested_by_membership_id, request_number, requested_at, note, created_at, updated_at)
                 VALUES (:id, :org, :location, :member, :number, UTC_TIMESTAMP(), :note, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([
                'id' => $raceReqId, 'org' => $organizationA, 'location' => $locationA,
                'member' => $membershipA, 'number' => $raceRequestNumber, 'note' => 'Concurrent requisition winner',
            ]);
            $db->prepare(
                'INSERT INTO requisition_items
                 (id, organization_id, requisition_id, product_id, requested_quantity, unit_id, status, created_at, updated_at)
                 VALUES (:id, :org, :req, :product, 1.0000, :unit, \'requested\', UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([
                'id' => $raceItemId, 'org' => $organizationA, 'req' => $raceReqId,
                'product' => $raceProductId, 'unit' => $unitId,
            ]);
            $db->commit();
        } else {
            proc_terminate($raceProcess);
            if ($db->inTransaction()) { $db->rollBack(); }
        }
        $raceOutput = stream_get_contents($racePipes[1]);
        $raceError = stream_get_contents($racePipes[2]);
        fclose($racePipes[1]); fclose($racePipes[2]);
        $raceExit = proc_close($raceProcess);
    } else {
        if ($db->inTransaction()) { $db->rollBack(); }
        $raceOutput = ''; $raceError = 'proc_open failed'; $raceExit = 2;
    }
    if (is_file($raceReady)) { unlink($raceReady); }
    $raceCount = $db->prepare(
        'SELECT COUNT(*) FROM requisition_items ri
         INNER JOIN requisitions r ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
         WHERE ri.organization_id = :org AND r.location_id = :location
           AND ri.product_id = :product AND ri.status IN (\'requested\', \'ordered_pending_delivery\', \'on_hold\')'
    );
    $raceCount->execute(['org' => $organizationA, 'location' => $locationA, 'product' => $raceProductId]);
    $assert('requisition_concurrent_duplicate_creation_is_serialized',
        $raceBlocked && $raceExit === 0 && trim($raceOutput) === 'REJECTED_DUPLICATE'
        && trim($raceError) === '' && (int) $raceCount->fetchColumn() === 1
    );
    // Keep the concurrency fixture isolated from later workflow and catalog counts.
    $db->prepare('DELETE FROM requisition_items WHERE requisition_id = :id AND organization_id = :org')
        ->execute(['id' => $raceReqId, 'org' => $organizationA]);
    $db->prepare('DELETE FROM requisitions WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $raceReqId, 'org' => $organizationA]);
    $db->prepare('DELETE FROM requisition_demand_locks WHERE organization_id = :org AND location_id = :location AND product_id = :product')
        ->execute(['org' => $organizationA, 'location' => $locationA, 'product' => $raceProductId]);
    $catalog->deactivateProduct($membershipA, $organizationA, $raceProductId);

    $deadlockProbe = new PDOException('Synthetic InnoDB deadlock', 1213);
    $deadlockProbe->errorInfo = ['40001', 1213, 'Deadlock found'];
    $timeoutProbe = new PDOException('Synthetic lock timeout', 1205);
    $timeoutProbe->errorInfo = ['HY000', 1205, 'Lock wait timeout'];
    $assert('database_deadlock_and_lock_timeout_errors_are_retryable',
        Database::isRetryableTransactionError($deadlockProbe)
        && Database::isRetryableTransactionError($timeoutProbe)
        && !Database::isRetryableTransactionError(new RuntimeException('Business validation failure'))
    );

    $adjustmentId = $requisitions->requestAdditionalQuantity(
        $membershipA, $organizationA, $createdRequisition['item_ids'][0], '1.25',
        'Povećana potrošnja u lokalu'
    );
    $selfApprovalRejected = false;
    try {
        $requisitions->approveAdditionalQuantity($membershipA, $organizationA, $adjustmentId);
    } catch (RuntimeException) {
        $selfApprovalRejected = true;
    }
    $requisitions->approveAdditionalQuantity($approverMembershipId, $organizationA, $adjustmentId);
    $quantityAfterApproval = $db->prepare(
        'SELECT requested_quantity FROM requisition_items WHERE id = :id AND organization_id = :org'
    );
    $quantityAfterApproval->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $adjustmentRecord = $db->prepare(
        'SELECT status, previous_quantity, increment_quantity, resulting_quantity,
                requested_by_membership_id, approved_by_membership_id
         FROM requisition_quantity_adjustments WHERE id = :id AND organization_id = :org'
    );
    $adjustmentRecord->execute(['id' => $adjustmentId, 'org' => $organizationA]);
    $adjustment = $adjustmentRecord->fetch(PDO::FETCH_ASSOC);
    $assert(
        'requisition_quantity_increase_requires_separate_approval_and_is_audited',
        $selfApprovalRejected
        && (string) $quantityAfterApproval->fetchColumn() === '3.7500'
        && $adjustment['status'] === 'approved'
        && (string) $adjustment['previous_quantity'] === '2.5000'
        && (string) $adjustment['increment_quantity'] === '1.2500'
        && (string) $adjustment['resulting_quantity'] === '3.7500'
        && $adjustment['requested_by_membership_id'] === $membershipA
        && $adjustment['approved_by_membership_id'] === $approverMembershipId
    );

    $rejectedAdjustmentId = $requisitions->requestAdditionalQuantity(
        $membershipA, $organizationA, $createdRequisition['item_ids'][0], '0.5',
        'Provera odbijanja zahteva'
    );
    $requisitions->rejectAdditionalQuantity(
        $approverMembershipId, $organizationA, $rejectedAdjustmentId, 'Nije potvrđena potreba'
    );
    $rejectedAdjustment = $db->prepare(
        'SELECT status, approved_by_membership_id FROM requisition_quantity_adjustments WHERE id = :id'
    );
    $rejectedAdjustment->execute(['id' => $rejectedAdjustmentId]);
    $rejectedRow = $rejectedAdjustment->fetch(PDO::FETCH_ASSOC);
    $quantityAfterRejection = $quantityAfterApproval;
    $quantityAfterRejection->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $assert(
        'requisition_quantity_increase_can_be_rejected_without_changing_demand',
        $rejectedRow['status'] === 'rejected'
        && $rejectedRow['approved_by_membership_id'] === $approverMembershipId
        && (string) $quantityAfterRejection->fetchColumn() === '3.7500'
    );

    $invalidHoldRejected = false;
    try {
        $requisitions->placeOnHold($membershipA, $organizationA, $createdRequisition['item_ids'][0], '', '');
    } catch (InvalidArgumentException) {
        $invalidHoldRejected = true;
    }
    $requisitions->placeOnHold(
        $membershipA, $organizationA, $createdRequisition['item_ids'][0], 'awaiting_confirmation', 'Čeka se potvrda lokacije'
    );
    $onHold = $requisitions->listVisible($membershipA, $organizationA);
    $holdWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $holdWorklistLine = array_values(array_filter(
        $holdWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_exposes_current_hold_reason',
        $holdWorklistLine !== null
        && $holdWorklistLine['status'] === 'on_hold'
        && $holdWorklistLine['hold_note'] === 'Čeka se potvrda lokacije'
    );
    $requisitions->releaseHold($membershipA, $organizationA, $createdRequisition['item_ids'][0]);
    $released = $requisitions->listVisible($membershipA, $organizationA);
    $assert(
        'requisition_hold_requires_reason_and_release_preserves_history',
        $invalidHoldRejected
        && $onHold[0]['status'] === 'on_hold'
        && $onHold[0]['hold_reason_code'] === 'awaiting_confirmation'
        && $released[0]['status'] === 'requested'
    );
    $procurementWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $worklistLine = array_values(array_filter(
        $procurementWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_exposes_remaining_unallocated_demand',
        $worklistLine !== null
        && (string) $worklistLine['requested_quantity'] === '3.7500'
        && (string) $worklistLine['ordered_quantity'] === '0.0000'
        && (string) $worklistLine['remaining_quantity'] === '3.7500'
    );
    $purchaseOrders = new PurchaseOrderService();
    $draftOrder = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $productId,
            'quantity' => '3.75',
            'unit_id' => $unitId,
            'unit_price' => '125.50',
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0],
                'quantity' => '3.75',
            ]],
        ]],
        'Test porudžbenica'
    );

    // A draft allocation reserves the full quantity before goods arrive.
    $overAllocationRejected = false;
    try {
        $purchaseOrders->createDraft(
            $membershipA, $organizationA, $supplierId,
            [[
                'product_id' => $productId, 'quantity' => '0.01', 'unit_id' => $unitId,
                'allocations' => [[
                    'requisition_item_id' => $createdRequisition['item_ids'][0], 'quantity' => '0.01',
                ]],
            ]],
            'Must exceed remaining demand'
        );
    } catch (InvalidArgumentException) {
        $overAllocationRejected = true;
    }
    $assert('purchase_order_draft_reservation_prevents_overallocation_before_receipt', $overAllocationRejected);

    // markOrdered must enforce its permission in the service, not only in the HTTP route.
    $removeManageForMarkOrdered = $db->prepare(
        'DELETE rp FROM role_permissions rp
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.organization_id = :org AND rp.role_id = :role AND p.code = \'purchase_order.manage\''
    );
    $removeManageForMarkOrdered->execute(['org' => $organizationA, 'role' => $roleA]);
    $markOrderedDeniedWithoutPermission = false;
    try {
        $purchaseOrders->markOrdered($membershipA, $organizationA, $draftOrder['purchase_order_id']);
    } catch (RuntimeException) {
        $markOrderedDeniedWithoutPermission = true;
    }
    $restoreManageForMarkOrdered = $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         SELECT :org, :role, id FROM permissions WHERE code = \'purchase_order.manage\''
    );
    $restoreManageForMarkOrdered->execute(['org' => $organizationA, 'role' => $roleA]);
    $assert('purchase_order_mark_ordered_requires_manage_permission_at_service_layer', $markOrderedDeniedWithoutPermission);

    $removeManageForCreator = $db->prepare(
        'DELETE rp FROM role_permissions rp
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.organization_id = :org AND rp.role_id = :role AND p.code = \'purchase_order.manage\''
    );
    $removeManageForCreator->execute(['org' => $organizationA, 'role' => $roleA]);
    $cancelledDraftAllowed = $purchaseOrders->canCancel(
        $membershipA, $organizationA, $draftOrder['purchase_order_id']
    );
    $purchaseOrders->cancel($membershipA, $organizationA, $draftOrder['purchase_order_id']);
    $restoreManageForCreator = $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         SELECT :org, :role, id FROM permissions WHERE code = \'purchase_order.manage\''
    );
    $restoreManageForCreator->execute(['org' => $organizationA, 'role' => $roleA]);
    $cancelledDraftStatus = $db->prepare(
        'SELECT status FROM purchase_orders WHERE id = :id AND organization_id = :org'
    );
    $cancelledDraftStatus->execute(['id' => $draftOrder['purchase_order_id'], 'org' => $organizationA]);
    $cancelAudit = $db->prepare(
        'SELECT action, actor_membership_id, before_data, after_data
         FROM audit_logs
         WHERE organization_id = :org AND entity_type = \'purchase_order\'
           AND entity_id = :entity AND action = \'purchase_order.cancelled\'
         ORDER BY created_at DESC LIMIT 1'
    );
    $cancelAudit->execute(['org' => $organizationA, 'entity' => $draftOrder['purchase_order_id']]);
    $cancelAuditRow = $cancelAudit->fetch(PDO::FETCH_ASSOC);
    $releasedDraftAllocation = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $releasedDraftLine = array_values(array_filter(
        $releasedDraftAllocation,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'purchase_order_draft_cancellation_releases_allocation_and_is_audited',
        $cancelledDraftAllowed
        && $cancelledDraftStatus->fetchColumn() === 'cancelled'
        && $cancelAuditRow !== false
        && $cancelAuditRow['actor_membership_id'] === $membershipA
        && json_decode((string) $cancelAuditRow['before_data'], true)['status'] === 'draft'
        && json_decode((string) $cancelAuditRow['after_data'], true)['status'] === 'cancelled'
        && $releasedDraftLine !== null
        && (string) $releasedDraftLine['draft_quantity'] === '0.0000'
        && (string) $releasedDraftLine['remaining_quantity'] === '3.7500'
    );

    $draftOrder = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $productId,
            'quantity' => '3.75',
            'unit_id' => $unitId,
            'unit_price' => '125.50',
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0],
                'quantity' => '3.75',
            ]],
        ]],
        'Test porudžbenica nakon otkazivanja nacrta'
    );

    // The UI capability check must enforce the same location boundary as cancel().
    $db->prepare('UPDATE memberships SET location_access_scope = \'assigned\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationC, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $outOfScopeDraftCanCancel = $purchaseOrders->canCancel(
        $membershipA, $organizationA, $draftOrder['purchase_order_id']
    );
    try {
        $purchaseOrders->cancel($membershipA, $organizationA, $draftOrder['purchase_order_id']);
        $outOfScopeDraftCancelRejected = false;
    } catch (RuntimeException) {
        $outOfScopeDraftCancelRejected = true;
    }
    $draftOrderStatus = $db->prepare(
        'SELECT status FROM purchase_orders WHERE id = :id AND organization_id = :org'
    );
    $draftOrderStatus->execute(['id' => $draftOrder['purchase_order_id'], 'org' => $organizationA]);
    $outOfScopeDraftStatus = $draftOrderStatus->fetchColumn();
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationA, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $db->prepare('UPDATE memberships SET location_access_scope = \'all\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $assert(
        'draft_creator_can_cancel_requires_access_to_every_allocated_location',
        !$outOfScopeDraftCanCancel && $outOfScopeDraftCancelRejected && $outOfScopeDraftStatus === 'draft'
    );

    $worklistAfterDraft = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $draftWorklistLine = array_values(array_filter(
        $worklistAfterDraft,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_distinguishes_draft_allocation_from_sent_order',
        $draftWorklistLine !== null
        && (string) $draftWorklistLine['draft_quantity'] === '3.7500'
        && (string) $draftWorklistLine['ordered_quantity'] === '0.0000'
    );
    $demandBeforeOrder = $db->prepare(
        'SELECT status FROM requisition_items WHERE id = :id AND organization_id = :org'
    );
    $demandBeforeOrder->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $statusBeforeOrder = $demandBeforeOrder->fetchColumn();
    $purchaseOrders->markOrdered($membershipA, $organizationA, $draftOrder['purchase_order_id']);
    $demandBeforeOrder->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $statusAfterOrder = $demandBeforeOrder->fetchColumn();
    $poStatusQuery = $db->prepare(
        'SELECT status FROM purchase_orders WHERE id = :id AND organization_id = :org'
    );
    $poStatusQuery->execute(['id' => $draftOrder['purchase_order_id'], 'org' => $organizationA]);
    $assert(
        'purchase_order_draft_allocation_advances_demand_only_when_ordered',
        $statusBeforeOrder === 'requested'
        && $statusAfterOrder === 'ordered_pending_delivery'
        && $poStatusQuery->fetchColumn() === 'ordered'
        && count($draftOrder['item_ids']) === 1
    );
    // A Finance-equivalent member can cancel a sent order across assigned-location scope.
    // The requisition is temporarily moved to another active location in the same tenant.
    $cancelPermissionQuery = $db->prepare('SELECT id FROM permissions WHERE code = \'purchase_order.cancel_any\' LIMIT 1');
    $cancelPermissionQuery->execute();
    $cancelPermissionId = $cancelPermissionQuery->fetchColumn();
    if ($cancelPermissionId === false) {
        throw new RuntimeException('Missing purchase_order.cancel_any permission seed.');
    }
    $insertRolePermission->execute([
        'organization_id' => $organizationA,
        'role_id' => $roleA,
        'permission_id' => $cancelPermissionId,
    ]);
    $db->prepare('UPDATE roles SET code = \'finance\' WHERE id = :role AND organization_id = :org')
        ->execute(['role' => $roleA, 'org' => $organizationA]);
    $db->prepare('UPDATE memberships SET location_access_scope = \'assigned\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationC, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $privilegedCrossLocationCanCancel = $purchaseOrders->canCancel(
        $membershipA, $organizationA, $draftOrder['purchase_order_id']
    );
    $purchaseOrders->cancel($membershipA, $organizationA, $draftOrder['purchase_order_id']);
    $poStatusQuery->execute(['id' => $draftOrder['purchase_order_id'], 'org' => $organizationA]);
    $privilegedCrossLocationCancelled = $poStatusQuery->fetchColumn() === 'cancelled';
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationA, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $db->prepare('UPDATE memberships SET location_access_scope = \'all\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $assert(
        'finance_can_cancel_sent_order_outside_assigned_location_scope',
        $privilegedCrossLocationCanCancel && $privilegedCrossLocationCancelled
    );
    $db->prepare('DELETE FROM role_permissions WHERE organization_id = :org AND role_id = :role AND permission_id = :permission')
        ->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $cancelPermissionId]);
    $db->prepare('UPDATE roles SET code = \'integration_a\' WHERE id = :role AND organization_id = :org')
        ->execute(['role' => $roleA, 'org' => $organizationA]);
    // Recreate the sent order so the following receiving checks remain independent.
    $draftOrder = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $productId, 'quantity' => '3.75', 'unit_id' => $unitId,
            'unit_price' => '125.50',
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0], 'quantity' => '3.75',
            ]],
        ]],
        'Test porudžbenica nakon provere otkazivanja van scope-a'
    );
    $purchaseOrders->markOrdered($membershipA, $organizationA, $draftOrder['purchase_order_id']);

    $worklistAfterOrder = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $orderedWorklistLine = array_values(array_filter(
        $worklistAfterOrder,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_distinguishes_sent_order_from_draft',
        $orderedWorklistLine !== null
        && (string) $orderedWorklistLine['draft_quantity'] === '0.0000'
        && (string) $orderedWorklistLine['ordered_quantity'] === '3.7500'
    );

    $deliveries = new DeliveryService();
    // Direct receive calls must enforce the same destination-location boundary
    // as listReceivable(), not merely access to the physical receiving location.
    $db->prepare('UPDATE memberships SET location_access_scope = \'assigned\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationC, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $hiddenCrossLocationReceivable = $deliveries->listReceivable($membershipA, $organizationA) === [];
    $directCrossLocationReceiveDenied = false;
    try {
        $deliveries->receive(
            $membershipA, $organizationA, $draftOrder['purchase_order_id'], $locationA,
            [[
                'purchase_order_item_id' => $draftOrder['item_ids'][0],
                'received_quantity' => '0.1',
                'unit_id' => $unitId,
                'allocations' => [['requisition_item_id' => $createdRequisition['item_ids'][0], 'quantity' => '0.1']],
            ]],
            'OUT-OF-SCOPE-RECEIPT', null, null, bin2hex(random_bytes(32))
        );
    } catch (RuntimeException) {
        $directCrossLocationReceiveDenied = true;
    }
    $db->prepare('UPDATE requisitions SET location_id = :location WHERE id = :id AND organization_id = :org')
        ->execute(['location' => $locationA, 'id' => $createdRequisition['requisition_id'], 'org' => $organizationA]);
    $db->prepare('UPDATE memberships SET location_access_scope = \'all\' WHERE id = :id AND organization_id = :org')
        ->execute(['id' => $membershipA, 'org' => $organizationA]);
    $assert('delivery_receive_enforces_destination_location_access',
        $hiddenCrossLocationReceivable && $directCrossLocationReceiveDenied
    );
    $receivableOrders = $deliveries->listReceivable($membershipA, $organizationA);
    $receivableLine = $receivableOrders[0]['items'][0] ?? null;
    $assert(
        'receiving_worklist_exposes_outstanding_order_and_demand_allocations',
        count($receivableOrders) === 1
        && $receivableLine !== null
        && (string) $receivableLine['remaining_quantity'] === '3.7500'
        && (string) $receivableLine['allocations'][0]['remaining_quantity'] === '3.7500'
    );
    $poItemId = $draftOrder['item_ids'][0];
    $firstDeliveryKey = bin2hex(random_bytes(32));
    $firstDelivery = $deliveries->receive(
        $membershipA, $organizationA, $draftOrder['purchase_order_id'], $locationA,
        [[
            'purchase_order_item_id' => $poItemId,
            'received_quantity' => '1.25',
            'unit_id' => $unitId,
            'discrepancy_note' => 'Delimična isporuka',
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0],
                'quantity' => '1.25',
            ]],
        ]],
        'OT-001', null, null, $firstDeliveryKey
    );
    $replayedDelivery = $deliveries->receive(
        $membershipA, $organizationA, $draftOrder['purchase_order_id'], $locationA,
        [[
            'purchase_order_item_id' => $poItemId,
            'received_quantity' => '1.25',
            'unit_id' => $unitId,
            'discrepancy_note' => 'Delimična isporuka',
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0],
                'quantity' => '1.25',
            ]],
        ]],
        'OT-001', null, null, $firstDeliveryKey
    );
    $changedReplayRejected = false;
    try {
        $deliveries->receive(
            $membershipA, $organizationA, $draftOrder['purchase_order_id'], $locationA,
            [[
                'purchase_order_item_id' => $poItemId,
                'received_quantity' => '1.24',
                'unit_id' => $unitId,
                'allocations' => [[
                    'requisition_item_id' => $createdRequisition['item_ids'][0],
                    'quantity' => '1.24',
                ]],
            ]],
            'OT-001', null, null, $firstDeliveryKey
        );
    } catch (InvalidArgumentException) {
        $changedReplayRejected = true;
    }
    $idempotentDeliveryCount = $db->prepare(
        'SELECT COUNT(*) FROM deliveries
         WHERE organization_id = :org AND purchase_order_id = :po
           AND received_by_membership_id = :member AND idempotency_key = :key'
    );
    $idempotentDeliveryCount->execute([
        'org' => $organizationA, 'po' => $draftOrder['purchase_order_id'],
        'member' => $membershipA, 'key' => $firstDeliveryKey,
    ]);
    $assert('delivery_receive_is_idempotent_and_rejects_changed_payload',
        $replayedDelivery['idempotent_replay'] === true
        && $replayedDelivery['delivery_id'] === $firstDelivery['delivery_id']
        && $changedReplayRejected
        && (int) $idempotentDeliveryCount->fetchColumn() === 1
    );

    $demandBeforeFinalDelivery = $db->prepare(
        'SELECT status FROM requisition_items WHERE id = :id AND organization_id = :org'
    );
    $demandBeforeFinalDelivery->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $statusAfterPartial = $demandBeforeFinalDelivery->fetchColumn();
    $assert(
        'partial_delivery_keeps_requisition_open_and_po_partially_received',
        $statusAfterPartial === 'ordered_pending_delivery'
        && $firstDelivery['purchase_order_status'] === 'partially_received'
    );
    $worklistAfterPartial = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $partialWorklistLine = array_values(array_filter(
        $worklistAfterPartial,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_exposes_partial_receipt_quantities',
        $partialWorklistLine !== null
        && (string) $partialWorklistLine['ordered_quantity'] === '3.7500'
        && (string) $partialWorklistLine['received_quantity'] === '1.2500'
    );

    $secondDelivery = $deliveries->receive(
        $membershipA, $organizationA, $draftOrder['purchase_order_id'], $locationA,
        [[
            'purchase_order_item_id' => $poItemId,
            'received_quantity' => '2.5',
            'unit_id' => $unitId,
            'allocations' => [[
                'requisition_item_id' => $createdRequisition['item_ids'][0],
                'quantity' => '2.5',
            ]],
        ]],
        'OT-002', null, null, bin2hex(random_bytes(32))
    );
    $demandBeforeFinalDelivery->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);
    $statusAfterFull = $demandBeforeFinalDelivery->fetchColumn();
    $poStatusQuery->execute(['id' => $draftOrder['purchase_order_id'], 'org' => $organizationA]);
    $assert(
        'full_delivery_closes_requisition_and_purchase_order',
        $statusAfterFull === 'delivered'
        && $secondDelivery['purchase_order_status'] === 'received'
        && $poStatusQuery->fetchColumn() === 'received'
    );
    $completedWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $completedWorklistLine = array_values(array_filter(
        $completedWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'procurement_worklist_retains_fully_received_demand',
        $completedWorklistLine !== null
        && $completedWorklistLine['status'] === 'delivered'
        && (string) $completedWorklistLine['received_quantity'] === '3.7500'
    );

    // A single purchase-order line can aggregate demand from several locations,
    // while one demand line can be split across multiple purchase orders.
    $splitDemandA = $requisitions->create(
        $membershipA, $organizationA, $locationA,
        [['product_id' => $productId, 'quantity' => '2', 'unit_id' => $unitId]],
        'Split allocation fixture A'
    );
    $splitDemandC = $requisitions->create(
        $membershipA, $organizationA, $locationC,
        [['product_id' => $productId, 'quantity' => '3', 'unit_id' => $unitId]],
        'Split allocation fixture C'
    );
    $splitPoOne = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $productId, 'quantity' => '1.25', 'unit_id' => $unitId,
            'allocations' => [[
                'requisition_item_id' => $splitDemandA['item_ids'][0], 'quantity' => '1.25',
            ]],
        ]],
        'Split demand first order'
    );
    $splitPoTwo = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $productId, 'quantity' => '3.75', 'unit_id' => $unitId,
            'allocations' => [
                ['requisition_item_id' => $splitDemandA['item_ids'][0], 'quantity' => '0.75'],
                ['requisition_item_id' => $splitDemandC['item_ids'][0], 'quantity' => '3'],
            ],
        ]],
        'Combined demand second order'
    );
    $splitWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $splitLineA = array_values(array_filter(
        $splitWorklist, static fn (array $row): bool => $row['item_id'] === $splitDemandA['item_ids'][0]
    ))[0] ?? null;
    $splitLineC = array_values(array_filter(
        $splitWorklist, static fn (array $row): bool => $row['item_id'] === $splitDemandC['item_ids'][0]
    ))[0] ?? null;
    $assert(
        'purchase_order_allocations_support_split_demand_and_multi_demand_lines',
        $splitLineA !== null && $splitLineC !== null
        && (string) $splitLineA['draft_quantity'] === '2.0000'
        && (string) $splitLineA['remaining_quantity'] === '0.0000'
        && (string) $splitLineC['draft_quantity'] === '3.0000'
        && (string) $splitLineC['remaining_quantity'] === '0.0000'
    );
    $splitOverAllocationRejected = false;
    try {
        $purchaseOrders->createDraft(
            $membershipA, $organizationA, $supplierId,
            [[
                'product_id' => $productId, 'quantity' => '0.01', 'unit_id' => $unitId,
                'allocations' => [[
                    'requisition_item_id' => $splitDemandA['item_ids'][0], 'quantity' => '0.01',
                ]],
            ]],
            'Must exceed split demand'
        );
    } catch (InvalidArgumentException) {
        $splitOverAllocationRejected = true;
    }
    $assert('purchase_order_cumulative_reservation_prevents_overallocation_across_orders', $splitOverAllocationRejected);
    $purchaseOrders->cancel($membershipA, $organizationA, $splitPoOne['purchase_order_id']);
    $purchaseOrders->cancel($membershipA, $organizationA, $splitPoTwo['purchase_order_id']);

    // Two independent connections race to reserve the same demand. The parent
    // holds the demand row lock, then commits the full reservation while the
    // child is waiting. The child must re-read committed allocations after the
    // lock is released and reject its now-excess reservation.
    $concurrentProductId = $catalog->createProduct(
        $membershipA, $organizationA, 'Concurrent reservation test product',
        $unitId, $categoryId, 'CONC-' . bin2hex(random_bytes(4))
    );
    $concurrentDemand = $requisitions->create(
        $membershipA, $organizationA, $locationA,
        [['product_id' => $concurrentProductId, 'quantity' => '1', 'unit_id' => $unitId]],
        'Concurrent reservation fixture'
    );
    $concurrentDemandId = $concurrentDemand['item_ids'][0];
    $concurrentWinnerPoId = $uuid();
    $concurrentWinnerItemId = $uuid();
    $concurrentWinnerNumber = 'PO-CONC-' . strtoupper(bin2hex(random_bytes(4)));
    $db->beginTransaction();
    $lockDemand = $db->prepare(
        'SELECT id FROM requisition_items WHERE id = :item AND organization_id = :org FOR UPDATE'
    );
    $lockDemand->execute(['item' => $concurrentDemandId, 'org' => $organizationA]);
    $db->prepare(
        'INSERT INTO purchase_orders
         (id, organization_id, supplier_id, order_number, status, created_by_membership_id,
          currency, note, created_at, updated_at)
         VALUES (:id, :org, :supplier, :number, \'draft\', :member, \'RSD\',
                 \'Concurrent winner reservation\', UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    )->execute([
        'id' => $concurrentWinnerPoId, 'org' => $organizationA, 'supplier' => $supplierId,
        'number' => $concurrentWinnerNumber, 'member' => $membershipA,
    ]);
    $db->prepare(
        'INSERT INTO purchase_order_items
         (id, organization_id, purchase_order_id, product_id, quantity, unit_id, created_at)
         VALUES (:id, :org, :po, :product, \'1.0000\', :unit, UTC_TIMESTAMP())'
    )->execute([
        'id' => $concurrentWinnerItemId, 'org' => $organizationA, 'po' => $concurrentWinnerPoId,
        'product' => $concurrentProductId, 'unit' => $unitId,
    ]);

    $readyFile = tempnam(sys_get_temp_dir(), 'procura-concurrency-ready-');
    if ($readyFile === false) {
        throw new RuntimeException('Could not create concurrency-test signal file.');
    }
    unlink($readyFile);
    $workerCommand = escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(__DIR__ . '/purchase_order_concurrency_worker.php') . ' '
        . implode(' ', array_map('escapeshellarg', [
            $membershipA, $organizationA, $supplierId, $concurrentProductId, $unitId,
            $concurrentDemandId, '0.01', $readyFile,
        ]));
    $workerPipes = [];
    $workerProcess = proc_open(
        $workerCommand,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $workerPipes,
        PROCURA_ROOT
    );
    $workerReachedDemandLock = false;
    $workerOutput = '';
    $workerError = '';
    $workerExit = 2;
    if (is_resource($workerProcess)) {
        fclose($workerPipes[0]);
        $readyDeadline = microtime(true) + 10;
        while (!is_file($readyFile) && microtime(true) < $readyDeadline) {
            usleep(20000);
        }
        if (is_file($readyFile)) {
            $workerConnectionId = (int) file_get_contents($readyFile);
            $waitDeadline = microtime(true) + 10;
            $processQuery = $db->prepare(
                'SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = :id'
            );
            while (microtime(true) < $waitDeadline) {
                $processQuery->execute(['id' => $workerConnectionId]);
                $activeSql = (string) ($processQuery->fetchColumn() ?: '');
                if (str_contains($activeSql, 'SELECT ri.product_id')) {
                    $workerReachedDemandLock = true;
                    break;
                }
                usleep(20000);
            }
        }
        if ($workerReachedDemandLock) {
            $db->prepare(
                'INSERT INTO purchase_order_allocations
                 (id, organization_id, purchase_order_item_id, requisition_item_id, allocated_quantity, created_at)
                 VALUES (:id, :org, :po_item, :req_item, \'1.0000\', UTC_TIMESTAMP())'
            )->execute([
                'id' => $uuid(), 'org' => $organizationA, 'po_item' => $concurrentWinnerItemId,
                'req_item' => $concurrentDemandId,
            ]);
            $db->commit();
            $workerOutput = stream_get_contents($workerPipes[1]);
            $workerError = stream_get_contents($workerPipes[2]);
            fclose($workerPipes[1]);
            fclose($workerPipes[2]);
            $workerExit = proc_close($workerProcess);
        } else {
            proc_terminate($workerProcess);
            if ($db->inTransaction()) { $db->rollBack(); }
            $workerOutput = stream_get_contents($workerPipes[1]);
            $workerError = stream_get_contents($workerPipes[2]);
            fclose($workerPipes[1]);
            fclose($workerPipes[2]);
            proc_close($workerProcess);
        }
    } else {
        if ($db->inTransaction()) { $db->rollBack(); }
    }
    if (is_file($readyFile)) { unlink($readyFile); }
    $concurrentReservations = $db->prepare(
        'SELECT COALESCE(SUM(poa.allocated_quantity), 0)
         FROM purchase_order_allocations poa
         INNER JOIN purchase_order_items poi
           ON poi.id = poa.purchase_order_item_id AND poi.organization_id = poa.organization_id
         INNER JOIN purchase_orders po
           ON po.id = poi.purchase_order_id AND po.organization_id = poi.organization_id
         WHERE poa.requisition_item_id = :item AND poa.organization_id = :org
           AND po.status <> \'cancelled\''
    );
    $concurrentReservations->execute(['item' => $concurrentDemandId, 'org' => $organizationA]);
    $concurrentReservedQuantity = (string) $concurrentReservations->fetchColumn();
    $concurrentWorkerOrderCount = $db->prepare(
        'SELECT COUNT(*) FROM purchase_orders
         WHERE organization_id = :org AND note = \'Concurrent reservation integration test\''
    );
    $concurrentWorkerOrderCount->execute(['org' => $organizationA]);
    $assert(
        'purchase_order_concurrent_reservations_serialize_and_recheck_committed_quantity',
        $workerReachedDemandLock
        && $workerExit === 0
        && trim($workerOutput) === 'REJECTED'
        && $workerError === ''
        && $concurrentReservedQuantity === '1.0000'
        && (int) $concurrentWorkerOrderCount->fetchColumn() === 0
    );

    // Deterministic two-connection races for cancellation and receiving.
    $runOrderRace = static function (
        string $mode, string $poId, string $poItemId, string $demandId,
        string $quantity, string $waitingSql, callable $commitConcurrentChange
    ) use ($db, $membershipA, $organizationA, $locationA, $unitId): array {
        $ready = tempnam(sys_get_temp_dir(), 'procura-order-race-');
        if ($ready === false) { throw new RuntimeException('Cannot create worker signal.'); }
        unlink($ready);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/order_concurrency_worker.php') . ' '
            . implode(' ', array_map('escapeshellarg', [
                $mode, $membershipA, $organizationA, $poId, $locationA, $demandId, $poItemId, $unitId, $quantity, $ready,
            ]));
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, PROCURA_ROOT);
        if (!is_resource($process)) {
            if (is_file($ready)) { unlink($ready); }
            if ($db->inTransaction()) { $db->rollBack(); }
            return ['blocked' => false, 'output' => '', 'error' => 'proc_open failed', 'exit' => 2];
        }
        fclose($pipes[0]);
        $blocked = false;
        $deadline = microtime(true) + 10;
        while (!is_file($ready) && microtime(true) < $deadline) { usleep(20000); }
        if (is_file($ready)) {
            $workerId = (int) file_get_contents($ready);
            $query = $db->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = :id');
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $query->execute(['id' => $workerId]);
                if (str_contains((string) ($query->fetchColumn() ?: ''), $waitingSql)) {
                    $blocked = true;
                    break;
                }
                usleep(20000);
            }
        }
        if ($blocked) {
            $commitConcurrentChange();
            $db->commit();
        } else {
            proc_terminate($process);
            if ($db->inTransaction()) { $db->rollBack(); }
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $exit = proc_close($process);
        if (is_file($ready)) { unlink($ready); }
        return ['blocked' => $blocked, 'output' => trim($output), 'error' => trim($error), 'exit' => $exit];
    };
    $insertConcurrentOrder = static function (string $note, string $status, string $productId, string $demandId)
        use ($db, $uuid, $organizationA, $supplierId, $membershipA, $unitId): array {
        $poId = $uuid(); $itemId = $uuid();
        $db->prepare(
            'INSERT INTO purchase_orders
             (id, organization_id, supplier_id, order_number, status, created_by_membership_id,
              ordered_at, currency, note, created_at, updated_at)
             VALUES (:id, :org, :supplier, :number, :status, :member,
                     UTC_TIMESTAMP(), \'RSD\', :note, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        )->execute([
            'id' => $poId, 'org' => $organizationA, 'supplier' => $supplierId,
            'number' => 'PO-RACE-' . strtoupper(bin2hex(random_bytes(4))),
            'status' => $status, 'member' => $membershipA, 'note' => $note,
        ]);
        $db->prepare(
            'INSERT INTO purchase_order_items
             (id, organization_id, purchase_order_id, product_id, quantity, unit_id, created_at)
             VALUES (:id, :org, :po, :product, \'1.0000\', :unit, UTC_TIMESTAMP())'
        )->execute(['id' => $itemId, 'org' => $organizationA, 'po' => $poId, 'product' => $productId, 'unit' => $unitId]);
        $db->prepare(
            'INSERT INTO purchase_order_allocations
             (id, organization_id, purchase_order_item_id, requisition_item_id, allocated_quantity, created_at)
             VALUES (:id, :org, :item, :demand, \'1.0000\', UTC_TIMESTAMP())'
        )->execute(['id' => $uuid(), 'org' => $organizationA, 'item' => $itemId, 'demand' => $demandId]);
        return ['po' => $poId, 'item' => $itemId];
    };

    // Cancellation must not release a requisition when another order commits
    // while cancel() is blocked on that requisition row.
    $cancelRaceDemand = $requisitions->create(
        $membershipA, $organizationA, $locationC,
        [['product_id' => $concurrentProductId, 'quantity' => '2', 'unit_id' => $unitId]],
        'Concurrent cancellation fixture'
    );
    $cancelRaceId = $cancelRaceDemand['item_ids'][0];
    $cancelRacePo = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $concurrentProductId, 'quantity' => '1', 'unit_id' => $unitId,
            'allocations' => [['requisition_item_id' => $cancelRaceId, 'quantity' => '1']],
        ]],
        'Concurrent cancellation target'
    );
    $purchaseOrders->markOrdered($membershipA, $organizationA, $cancelRacePo['purchase_order_id']);
    $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         VALUES (:org, :role, :permission)'
    )->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $cancelPermissionId]);
    $db->beginTransaction();
    $db->prepare('SELECT id FROM requisition_items WHERE id = :id FOR UPDATE')->execute(['id' => $cancelRaceId]);
    $cancelRace = $runOrderRace(
        'cancel', $cancelRacePo['purchase_order_id'], $cancelRacePo['item_ids'][0],
        $cancelRaceId, '1', 'SELECT DISTINCT ri.id AS item_id',
        static function () use ($insertConcurrentOrder, $concurrentProductId, $cancelRaceId): void {
            $insertConcurrentOrder('Concurrent surviving order', 'ordered', $concurrentProductId, $cancelRaceId);
        }
    );
    $db->prepare('DELETE FROM role_permissions WHERE organization_id = :org AND role_id = :role AND permission_id = :permission')
        ->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $cancelPermissionId]);
    $cancelRaceCheck = $db->prepare(
        'SELECT ri.status, po.status AS cancelled_status,
                (SELECT COUNT(*) FROM purchase_order_allocations a
                 INNER JOIN purchase_order_items i ON i.id = a.purchase_order_item_id AND i.organization_id = a.organization_id
                 INNER JOIN purchase_orders p ON p.id = i.purchase_order_id AND p.organization_id = i.organization_id
                 WHERE a.requisition_item_id = ri.id AND p.status <> \'cancelled\') AS active_count
         FROM requisition_items ri INNER JOIN purchase_orders po ON po.id = :po
         WHERE ri.id = :item'
    );
    $cancelRaceCheck->execute(['po' => $cancelRacePo['purchase_order_id'], 'item' => $cancelRaceId]);
    $cancelRaceRow = $cancelRaceCheck->fetch(PDO::FETCH_ASSOC);
    $assert('purchase_order_concurrent_cancellation_preserves_other_live_allocation',
        $cancelRace['blocked'] && $cancelRace['exit'] === 0 && $cancelRace['output'] === 'DONE'
        && $cancelRace['error'] === '' && $cancelRaceRow !== false
        && $cancelRaceRow['cancelled_status'] === 'cancelled'
        && $cancelRaceRow['status'] === 'ordered_pending_delivery'
        && (int) $cancelRaceRow['active_count'] === 1
    );

    // A draft reservation is not a sent order. Cancelling the only sent PO
    // must release ordered_pending_delivery even when another draft remains.
    $draftAfterCancelProductId = $catalog->createProduct(
        $membershipA, $organizationA, 'Draft survivor test product',
        $unitId, $categoryId, 'DRAFT-RACE-' . bin2hex(random_bytes(4))
    );
    $draftAfterCancelDemand = $requisitions->create(
        $membershipA, $organizationA, $locationA,
        [['product_id' => $draftAfterCancelProductId, 'quantity' => '2', 'unit_id' => $unitId]],
        'Draft remains after sent order cancellation'
    );
    $draftAfterCancelId = $draftAfterCancelDemand['item_ids'][0];
    $sentBeforeDraft = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $draftAfterCancelProductId, 'quantity' => '1', 'unit_id' => $unitId,
            'allocations' => [['requisition_item_id' => $draftAfterCancelId, 'quantity' => '1']],
        ]],
        'Sent order to cancel while draft remains'
    );
    $draftSurvivor = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $draftAfterCancelProductId, 'quantity' => '1', 'unit_id' => $unitId,
            'allocations' => [['requisition_item_id' => $draftAfterCancelId, 'quantity' => '1']],
        ]],
        'Draft survivor'
    );
    $purchaseOrders->markOrdered($membershipA, $organizationA, $sentBeforeDraft['purchase_order_id']);
    $db->prepare(
        'INSERT INTO role_permissions (organization_id, role_id, permission_id)
         VALUES (:org, :role, :permission)'
    )->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $cancelPermissionId]);
    $purchaseOrders->cancel($membershipA, $organizationA, $sentBeforeDraft['purchase_order_id']);
    $draftAfterCancelStatus = $db->prepare('SELECT status FROM requisition_items WHERE id = :id');
    $draftAfterCancelStatus->execute(['id' => $draftAfterCancelId]);
    $releasedWithDraftRemaining = $draftAfterCancelStatus->fetchColumn() === 'requested';
    $purchaseOrders->markOrdered($membershipA, $organizationA, $draftSurvivor['purchase_order_id']);
    $purchaseOrders->cancel($membershipA, $organizationA, $draftSurvivor['purchase_order_id']);
    $draftAfterCancelStatus->execute(['id' => $draftAfterCancelId]);
    $releasedAfterFinalSentCancel = $draftAfterCancelStatus->fetchColumn() === 'requested';
    $db->prepare('DELETE FROM role_permissions WHERE organization_id = :org AND role_id = :role AND permission_id = :permission')
        ->execute(['org' => $organizationA, 'role' => $roleA, 'permission' => $cancelPermissionId]);
    $assert('cancelling_last_sent_order_releases_demand_even_if_draft_reservation_remains',
        $releasedWithDraftRemaining && $releasedAfterFinalSentCancel
    );

    // Receiving must see a receipt committed by a different order while it is
    // blocked on the same demand row, and only then mark demand delivered.
    $receiveRaceProductId = $catalog->createProduct(
        $membershipA, $organizationA, 'Concurrent receiving test product',
        $unitId, $categoryId, 'RECEIVE-RACE-' . bin2hex(random_bytes(4))
    );
    $receiveRaceDemand = $requisitions->create(
        $membershipA, $organizationA, $locationA,
        [['product_id' => $receiveRaceProductId, 'quantity' => '2', 'unit_id' => $unitId]],
        'Concurrent receiving fixture'
    );
    $receiveRaceId = $receiveRaceDemand['item_ids'][0];
    $receiveRacePo = $purchaseOrders->createDraft(
        $membershipA, $organizationA, $supplierId,
        [[
            'product_id' => $receiveRaceProductId, 'quantity' => '1', 'unit_id' => $unitId,
            'allocations' => [['requisition_item_id' => $receiveRaceId, 'quantity' => '1']],
        ]],
        'Concurrent receiving worker order'
    );
    $purchaseOrders->markOrdered($membershipA, $organizationA, $receiveRacePo['purchase_order_id']);
    $db->beginTransaction();
    $db->prepare('SELECT id FROM requisition_items WHERE id = :id FOR UPDATE')->execute(['id' => $receiveRaceId]);
    $receiveRace = $runOrderRace(
        'receive', $receiveRacePo['purchase_order_id'], $receiveRacePo['item_ids'][0],
        $receiveRaceId, '1', 'SELECT ri.requested_quantity',
        static function () use ($db, $uuid, $organizationA, $membershipA, $locationA, $receiveRaceId, $receiveRaceProductId, $unitId, $insertConcurrentOrder): void {
            $other = $insertConcurrentOrder('Concurrent already received order', 'received', $receiveRaceProductId, $receiveRaceId);
            $deliveryId = $uuid(); $deliveryItemId = $uuid();
            $db->prepare(
                'INSERT INTO deliveries
                 (id, organization_id, purchase_order_id, delivery_number, received_at,
                  received_at_location_id, received_by_membership_id, note, created_at)
                 VALUES (:id, :org, :po, :number, UTC_TIMESTAMP(), :location, :member, :note, UTC_TIMESTAMP())'
            )->execute([
                'id' => $deliveryId, 'org' => $organizationA, 'po' => $other['po'],
                'number' => 'RACE-DEL-' . strtoupper(bin2hex(random_bytes(3))),
                'location' => $locationA, 'member' => $membershipA, 'note' => 'Committed concurrent receipt',
            ]);
            $db->prepare(
                'INSERT INTO delivery_items
                 (id, organization_id, delivery_id, purchase_order_item_id, received_quantity, unit_id, discrepancy_note, created_at)
                 VALUES (:id, :org, :delivery, :po_item, \'1.0000\', :unit, NULL, UTC_TIMESTAMP())'
            )->execute(['id' => $deliveryItemId, 'org' => $organizationA, 'delivery' => $deliveryId, 'po_item' => $other['item'], 'unit' => $unitId]);
            $db->prepare(
                'INSERT INTO delivery_allocations
                 (id, organization_id, delivery_item_id, requisition_item_id, allocated_received_quantity, destination_location_id, created_at)
                 VALUES (:id, :org, :delivery_item, :demand, \'1.0000\', :location, UTC_TIMESTAMP())'
            )->execute(['id' => $uuid(), 'org' => $organizationA, 'delivery_item' => $deliveryItemId, 'demand' => $receiveRaceId, 'location' => $locationA]);
        }
    );
    $receiveRaceCheck = $db->prepare(
        'SELECT ri.status,
                (SELECT CAST(COALESCE(SUM(a.allocated_received_quantity), 0) AS DECIMAL(18,4))
                 FROM delivery_allocations a WHERE a.requisition_item_id = ri.id) AS received_total
         FROM requisition_items ri WHERE ri.id = :id'
    );
    $receiveRaceCheck->execute(['id' => $receiveRaceId]);
    $receiveRaceRow = $receiveRaceCheck->fetch(PDO::FETCH_ASSOC);
    $assert('delivery_concurrent_receiving_rechecks_committed_allocations_and_closes_demand',
        $receiveRace['blocked'] && $receiveRace['exit'] === 0 && $receiveRace['output'] === 'DONE'
        && $receiveRace['error'] === '' && $receiveRaceRow !== false
        && $receiveRaceRow['status'] === 'delivered' && $receiveRaceRow['received_total'] === '2.0000'
    );

    // Delivery-note confirmation is independent from physical receiving.
    $deliveryConfirmation = new \Procura\Receiving\DeliveryConfirmationService();
    $notificationRequired = false;
    try {
        $deliveryConfirmation->confirm(
            $membershipA, $organizationA, $firstDelivery['delivery_id'],
            false, 'delegated'
        );
    } catch (InvalidArgumentException) {
        $notificationRequired = true;
    }
    $deliveryConfirmation->confirm(
        $membershipA, $organizationA, $firstDelivery['delivery_id'],
        true, 'delegated', 'ROB-OT-001'
    );
    $confirmationQuery = $db->prepare(
        'SELECT communication_notified, confirmed_at, stock_entry_status,
                stock_entered_at, stock_entered_by_membership_id, stock_delegated_to_membership_id
         FROM deliveries WHERE id = :id AND organization_id = :org'
    );
    $confirmationQuery->execute(['id' => $firstDelivery['delivery_id'], 'org' => $organizationA]);
    $delegatedConfirmation = $confirmationQuery->fetch(PDO::FETCH_ASSOC);
    $assert(
        'delivery_confirmation_requires_channel_notification_and_keeps_delegated_entry_open',
        $notificationRequired
        && (int) $delegatedConfirmation['communication_notified'] === 1
        && $delegatedConfirmation['confirmed_at'] !== null
        && $delegatedConfirmation['stock_entry_status'] === 'delegated'
        && $delegatedConfirmation['stock_entered_at'] === null
        && $delegatedConfirmation['stock_delegated_to_membership_id'] === null
    );
    // A different active member with delivery.confirm and access to the same
    // location may complete the functional handoff; no named assignee exists.
    $deliveryConfirmation->markStockEntered(
        $newMemberId, $organizationA, $firstDelivery['delivery_id'], 'ROB-OT-001'
    );
    $confirmationQuery->execute(['id' => $firstDelivery['delivery_id'], 'org' => $organizationA]);
    $completedConfirmation = $confirmationQuery->fetch(PDO::FETCH_ASSOC);
    $assert(
        'delegated_stock_entry_requires_separate_completion_event',
        $completedConfirmation['stock_entry_status'] === 'entered'
        && $completedConfirmation['stock_entered_at'] !== null
        && $completedConfirmation['stock_entered_by_membership_id'] === $newMemberId
        && $completedConfirmation['stock_delegated_to_membership_id'] === null
    );

    $mappingId = $suppliers->mapProductToSupplier(
        $membershipA, $organizationA, $productId, $supplierId, $unitId, '12', 'SUP-SKU-1', 'Test pakovanje', true
    );
    try {
        $suppliers->mapProductToSupplier(
            $membershipA, $organizationA, $productId, $supplierId, $unitId, '12'
        );
        $duplicateMappingRejected = false;
    } catch (InvalidArgumentException $exception) {
        $duplicateMappingRejected = str_contains($exception->getMessage(), 'već povezan');
    }
    $assert('duplicate_product_supplier_mapping_has_clear_message', $duplicateMappingRejected);

    $assert('catalog_category_created', $categoryId !== '');
    $assert('catalog_product_created', $productId !== '');
    $activeProductsForOrganizationA = $catalog->listProducts($membershipA, $organizationA);
    $assert(
        'catalog_product_list_is_tenant_scoped',
        count($activeProductsForOrganizationA) === 6
        && in_array($productId, array_column($activeProductsForOrganizationA, 'id'), true)
        && in_array($concurrentProductId, array_column($activeProductsForOrganizationA, 'id'), true)
        && in_array($draftAfterCancelProductId, array_column($activeProductsForOrganizationA, 'id'), true)
        && in_array($receiveRaceProductId, array_column($activeProductsForOrganizationA, 'id'), true)
        && in_array($imported['id'], array_column($activeProductsForOrganizationA, 'id'), true)
        && in_array($rollbackConflictProductId, array_column($activeProductsForOrganizationA, 'id'), true)
    );
    $assert('supplier_created', $supplierId !== '');
    $assert('product_supplier_mapping_created', $mappingId !== '');
    $suppliers->updateProductMapping(
        $membershipA, $organizationA, $mappingId, $unitId, '6',
        'SUP-SKU-UPDATED', 'Updated supplier pack', true
    );
    $updatedMapping = array_values(array_filter(
        $suppliers->listProductMappings($membershipA, $organizationA, $productId),
        static fn (array $row): bool => $row['id'] === $mappingId
    ))[0] ?? null;
    $assert(
        'product_supplier_mapping_update_persists_pack_and_sku',
        $updatedMapping !== null
        && $updatedMapping['supplier_sku'] === 'SUP-SKU-UPDATED'
        && (string) $updatedMapping['units_per_order_unit'] === '6.000000'
    );


    $catalog->updateProduct(
        $membershipA, $organizationA, $productId, 'Test proizvod izmenjen',
        $unitId, $categoryId, 'SKU-UPDATED', 'Opis izmenjen', '1234567890123'
    );
    $updatedProduct = array_values(array_filter(
        $catalog->listProducts($membershipA, $organizationA),
        static fn (array $row): bool => $row['id'] === $productId
    ))[0] ?? null;
    $assert(
        'product_update_persists_validated_fields',
        $updatedProduct !== null
        && $updatedProduct['name'] === 'Test proizvod izmenjen'
        && $updatedProduct['sku'] === 'SKU-UPDATED'
        && $updatedProduct['barcode'] === '1234567890123'
    );

    $suppliers->updateSupplier(
        $membershipA, $organizationA, $supplierId, 'Test dobavljač izmenjen',
        'SUP-UPDATED', 'Kontakt osoba', 'kontakt@example.test',
        '+381111111', 'Test adresa 1', 'Plaćanje 15 dana', 'RSD'
    );
    $updatedSupplier = array_values(array_filter(
        $suppliers->listSuppliers($membershipA, $organizationA),
        static fn (array $row): bool => $row['id'] === $supplierId
    ))[0] ?? null;
    $assert(
        'supplier_update_persists_contact_and_terms',
        $updatedSupplier !== null
        && $updatedSupplier['name'] === 'Test dobavljač izmenjen'
        && $updatedSupplier['email'] === 'kontakt@example.test'
        && $updatedSupplier['payment_terms'] === 'Plaćanje 15 dana'
    );
    $assert('supplier_mapping_has_preferred_flag', (int) $suppliers->listProductMappings($membershipA, $organizationA, $productId)[0]['is_preferred'] === 1);
    $assert('catalog_denies_other_tenant_context', !Authorization::allows($membershipA, $organizationB, 'catalog.view'));

    $secondSupplierId = $suppliers->createSupplier(
        $membershipA, $organizationA, 'Drugi dobavljač', 'SUP-' . bin2hex(random_bytes(3))
    );
    $secondMappingId = $suppliers->mapProductToSupplier(
        $membershipA, $organizationA, $productId, $secondSupplierId, $unitId, '1', null, null, true
    );
    $mappings = $suppliers->listProductMappings($membershipA, $organizationA, $productId);
    $preferredCount = count(array_filter($mappings, static fn (array $row): bool => (int) $row['is_preferred'] === 1));
    $assert('preferred_supplier_replacement_keeps_exactly_one_preferred', $preferredCount === 1);
    $assert('preferred_supplier_replacement_creates_new_mapping', $secondMappingId !== $mappingId);
    $worklistWithExplicitSupplier = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $explicitWorklistLine = array_values(array_filter(
        $worklistWithExplicitSupplier,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert('procurement_worklist_preserves_explicit_supplier_selection',
        $explicitWorklistLine !== null
        && $explicitWorklistLine['selected_supplier_id'] === $supplierId
        && $explicitWorklistLine['supplier_selection_source'] === 'explicit');

    $db->prepare(
        'UPDATE requisition_items SET selected_supplier_id = NULL WHERE id = :id AND organization_id = :org'
    )->execute(['id' => $createdRequisition['item_ids'][0], 'org' => $organizationA]);

    $worklistWithMappedSupplier = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $mappedWorklistLine = array_values(array_filter(
        $worklistWithMappedSupplier,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert('procurement_worklist_uses_preferred_product_supplier_mapping',
        $mappedWorklistLine !== null
        && $mappedWorklistLine['selected_supplier_id'] === $secondSupplierId
        && $mappedWorklistLine['selected_supplier_name'] === 'Drugi dobavljač'
        && $mappedWorklistLine['supplier_selection_source'] === 'product_mapping');

    // With exactly one active mapping, resolve it even when it is not marked preferred.
    $suppliers->deactivateProductMapping($membershipA, $organizationA, $mappingId);
    $suppliers->updateProductMapping(
        $membershipA, $organizationA, $secondMappingId, $unitId, '1', null, null, false
    );
    $singleNonPreferredWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $singleNonPreferredLine = array_values(array_filter(
        $singleNonPreferredWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert('procurement_worklist_resolves_single_active_nonpreferred_supplier',
        $singleNonPreferredLine !== null
        && $singleNonPreferredLine['selected_supplier_id'] === $secondSupplierId
        && $singleNonPreferredLine['supplier_selection_source'] === 'product_mapping');

    // Multiple active mappings without a preferred supplier are ambiguous by design.
    $thirdSupplierId = $suppliers->createSupplier(
        $membershipA, $organizationA, 'Treći dobavljač', 'SUP-' . bin2hex(random_bytes(3))
    );
    $suppliers->mapProductToSupplier(
        $membershipA, $organizationA, $productId, $thirdSupplierId, $unitId, '1', null, null, false
    );
    $ambiguousWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $ambiguousLine = array_values(array_filter(
        $ambiguousWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert('procurement_worklist_does_not_guess_between_multiple_nonpreferred_suppliers',
        $ambiguousLine !== null
        && $ambiguousLine['selected_supplier_id'] === null
        && $ambiguousLine['supplier_selection_source'] === 'ambiguous');

    // A preferred mapping resolves the ambiguity without changing an explicit requisition choice.
    $suppliers->updateProductMapping(
        $membershipA, $organizationA, $secondMappingId, $unitId, '1', null, null, true
    );
    $preferredAgainWorklist = $requisitions->listProcurementWorklist($membershipA, $organizationA);
    $preferredAgainLine = array_values(array_filter(
        $preferredAgainWorklist,
        static fn (array $row): bool => $row['item_id'] === $createdRequisition['item_ids'][0]
    ))[0] ?? null;
    $assert('procurement_worklist_prefers_explicitly_preferred_mapping_when_multiple_exist',
        $preferredAgainLine !== null
        && $preferredAgainLine['selected_supplier_id'] === $secondSupplierId
        && $preferredAgainLine['supplier_selection_source'] === 'product_mapping');

    $suppliers->deactivateProductMapping($membershipA, $organizationA, $mappingId);
    $deactivatedMapping = array_values(array_filter(
        $suppliers->listProductMappings($membershipA, $organizationA, $productId),
        static fn (array $row): bool => $row['id'] === $mappingId
    ))[0] ?? null;
    $assert(
        'product_supplier_mapping_deactivation_preserves_record',
        $deactivatedMapping !== null
        && (int) $deactivatedMapping['is_active'] === 0
        && (int) $deactivatedMapping['is_preferred'] === 0
    );
    $suppliers->updateProductMapping(
        $membershipA, $organizationA, $mappingId, $unitId, '6',
        'SUP-SKU-REACTIVATED', 'Reactivated pack', false
    );
    $reactivatedMapping = array_values(array_filter(
        $suppliers->listProductMappings($membershipA, $organizationA, $productId),
        static fn (array $row): bool => $row['id'] === $mappingId
    ))[0] ?? null;
    $assert(
        'product_supplier_mapping_can_be_reactivated_without_duplicate',
        $reactivatedMapping !== null
        && (int) $reactivatedMapping['is_active'] === 1
        && $reactivatedMapping['supplier_sku'] === 'SUP-SKU-REACTIVATED'
    );

    $suppliers->deactivateSupplier($membershipA, $organizationA, $secondSupplierId);
    $activeSuppliers = $suppliers->listSuppliers($membershipA, $organizationA);
    $assert(
        'supplier_deactivation_removes_from_active_list',
        !in_array($secondSupplierId, array_column($activeSuppliers, 'id'), true)
    );
    $assert(
        'supplier_deactivation_disables_its_product_mapping',
        count(array_filter(
            $suppliers->listProductMappings($membershipA, $organizationA, $productId),
            static fn (array $row): bool =>
                $row['supplier_id'] === $secondSupplierId
                && (int) $row['is_active'] === 0
                && (int) $row['is_preferred'] === 0
        )) === 1
    );

    // Replacing a product creates a new identity and preserves the old record.
    $replaceSourceId = $catalog->createProduct(
        $membershipA, $organizationA, 'Proizvod za zamenu', $unitId, $categoryId,
        'SKU-OLD-' . bin2hex(random_bytes(3))
    );
    $replacementId = $catalog->replaceProduct(
        $membershipA, $organizationA, $replaceSourceId, 'Novi proizvod sa ispravnom jedinicom',
        $unitId, 'Ispravka specifikacije proizvoda', $categoryId,
        'SKU-NEW-' . bin2hex(random_bytes(3))
    );
    $replacementRows = $catalog->listProducts($membershipA, $organizationA, false);
    $oldReplacementRow = array_values(array_filter(
        $replacementRows, static fn (array $row): bool => $row['id'] === $replaceSourceId
    ))[0] ?? null;
    $newReplacementRow = array_values(array_filter(
        $replacementRows, static fn (array $row): bool => $row['id'] === $replacementId
    ))[0] ?? null;
    $assert(
        'product_replacement_preserves_old_and_links_new',
        $oldReplacementRow !== null
        && (int) $oldReplacementRow['is_active'] === 0
        && $newReplacementRow !== null
        && (int) $newReplacementRow['is_active'] === 1
    );

    $catalog->deactivateProduct($membershipA, $organizationA, $productId);
    $activeCatalogAfterDeactivation = $catalog->listProducts($membershipA, $organizationA);
    $assert(
        'product_deactivation_removes_only_target_from_active_catalog',
        !in_array($productId, array_column($activeCatalogAfterDeactivation, 'id'), true)
        && in_array($replacementId, array_column($activeCatalogAfterDeactivation, 'id'), true)
    );

    $auditCount = $db->prepare(
        'SELECT COUNT(*) FROM audit_logs
         WHERE organization_id = :organization_id
           AND actor_membership_id = :membership_id
           AND action IN (\'catalog.category.created\', \'catalog.product.created\', \'catalog.product.updated\', \'catalog.product.replaced\', \'catalog.product.created_as_replacement\',
                          \'supplier.created\', \'supplier.updated\', \'supplier.product_mapping.created\',
                          \'supplier.product_mapping.preference_changed\')'
    );
    $auditCount->execute(['organization_id' => $organizationA, 'membership_id' => $membershipA]);
    $assert('catalog_and_supplier_changes_are_audited', (int) $auditCount->fetchColumn() >= 6);

    try {
        $catalog->createProduct($membershipA, $organizationB, 'Cross tenant', $unitId);
        $assert('catalog_write_rejects_cross_tenant_membership', false);
    } catch (RuntimeException) {
        $assert('catalog_write_rejects_cross_tenant_membership', true);
    }

    // Exercise the complete staged supplier XLSX import against the isolated test database.
    $productMappingCountBeforeSupplierImport = count($suppliers->listProductMappings($membershipA, $organizationA));
    $db->prepare('UPDATE suppliers SET pib = :pib WHERE id = :id AND organization_id = :org')
        ->execute(['pib' => '109876543', 'id' => $supplierId, 'org' => $organizationA]);
    $workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $workbook->getActiveSheet();
    $sheet->setTitle('DOBAVLJACI');
    $headers = ['PIB', 'Matični broj', 'JBKJS', 'Naziv', 'Adresa', 'Telefon', 'Email', 'Kupac', 'Dobavljač', 'U sistemu PDV', 'Aktivan'];
    foreach ($headers as $column => $header) {
        $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column + 1) . '1', $header);
    }
    $supplierWorkbookRows = [
        ['109876543', '', '', 'Test dobavljač izmenjen', 'Test adresa 2', '+381222222', 'test-import@example.test', 'Ne', 'Da', 'Da', 'Ne'],
        ['222333444', '12345678', '', 'Novi Octopus dobavljač', 'Nova adresa 1', '+381333333', 'novi@example.test', 'Da', 'Da', 'Ne', 'Da'],
        ['111222333', '', '', 'Red koji nije dobavljač', '', '', '', 'Ne', 'Ne', 'Ne', 'Da'],
        ['000000000', '', '', 'Lokal', '', '', '', 'Ne', 'Da', 'Ne', 'Da'],
        ['', '', '', 'Drugi dobavljač iz Octopusa', 'Druga adresa', '', '', 'Ne', 'Da', 'Ne', 'Da'],
    ];
    foreach ($supplierWorkbookRows as $rowIndex => $values) {
        foreach ($values as $column => $value) {
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column + 1) . (string) ($rowIndex + 2), $value);
        }
    }
    $temporaryWorkbook = tempnam(sys_get_temp_dir(), 'procura-supplier-');
    if ($temporaryWorkbook === false) { throw new RuntimeException('Could not create supplier import test file.'); }
    unlink($temporaryWorkbook);
    $temporaryWorkbook .= '.xlsx';
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save($temporaryWorkbook);
    $workbook->disconnectWorksheets();

    try {
        $supplierImporter = new \Procura\Suppliers\SupplierImportService();
        $supplierBatchId = $supplierImporter->stageXlsx(
            $membershipA, $organizationA, $temporaryWorkbook, 'Dobavljaci-test.xlsx'
        );
        $supplierBatch = $supplierImporter->getBatch($membershipA, $organizationA, $supplierBatchId);
        $assert('supplier_xlsx_staging_detects_matches_new_manual_and_excluded_rows',
            (int) $supplierBatch['total_rows'] === 5
            && (int) $supplierBatch['matched_rows'] === 1
            && (int) $supplierBatch['new_rows'] === 2
            && (int) $supplierBatch['manual_review_rows'] === 1
            && (int) $supplierBatch['excluded_rows'] === 1);
        $supplierImporter->resolveRow(
            $membershipA, $organizationA, $supplierBatchId, 5, 'exclude'
        );
        $supplierImporter->resolveRow(
            $membershipA, $organizationA, $supplierBatchId, 6, 'update_existing', $secondSupplierId
        );
        $supplierBatch = $supplierImporter->getBatch($membershipA, $organizationA, $supplierBatchId);
        $supplierImporter->approveBatch(
            $membershipA, $organizationA, $supplierBatchId, (int) $supplierBatch['version']
        );
        $appliedSupplierCount = $supplierImporter->applyBatch($membershipA, $organizationA, $supplierBatchId);
        $existingSupplierCheck = $db->prepare(
            'SELECT id, name, pib FROM suppliers WHERE id = :id AND organization_id = :org'
        );
        $existingSupplierCheck->execute(['id' => $supplierId, 'org' => $organizationA]);
        $preservedSupplier = $existingSupplierCheck->fetch();
        $newSupplierCheck = $db->prepare(
            'SELECT id, name, pib FROM suppliers WHERE organization_id = :org AND pib = :pib'
        );
        $newSupplierCheck->execute(['org' => $organizationA, 'pib' => '222333444']);
        $newSupplier = $newSupplierCheck->fetch();
        $assert('supplier_xlsx_apply_updates_existing_supplier_without_changing_id',
            $appliedSupplierCount === 3
            && $preservedSupplier !== false
            && $preservedSupplier['id'] === $supplierId
            && $preservedSupplier['name'] === 'Test dobavljač izmenjen'
            && $preservedSupplier['pib'] === '109876543');
        $assert('supplier_xlsx_apply_creates_new_supplier_after_approval',
            $newSupplier !== false
            && $newSupplier['name'] === 'Novi Octopus dobavljač'
            && $newSupplier['pib'] === '222333444');
        $reactivatedSupplierQuery = $db->prepare(
            'SELECT id, name, is_active FROM suppliers WHERE id = :id AND organization_id = :org'
        );
        $reactivatedSupplierQuery->execute(['id' => $secondSupplierId, 'org' => $organizationA]);
        $reactivatedSupplier = $reactivatedSupplierQuery->fetch();
        $assert('supplier_xlsx_allows_manual_override_and_reactivation_of_existing_id',
            $reactivatedSupplier !== false
            && $reactivatedSupplier['id'] === $secondSupplierId
            && $reactivatedSupplier['name'] === 'Drugi dobavljač iz Octopusa'
            && (int) $reactivatedSupplier['is_active'] === 1);
        $reactivatedSupplierMappings = array_values(array_filter(
            $suppliers->listProductMappings($membershipA, $organizationA),
            static fn (array $mapping): bool => $mapping['supplier_id'] === $secondSupplierId
        ));
        $assert('supplier_xlsx_reactivation_does_not_reactivate_old_product_mappings',
            count($reactivatedSupplierMappings) === 1
            && (int) $reactivatedSupplierMappings[0]['is_active'] === 0);
        $batchStatusQuery = $db->prepare(
            'SELECT status FROM supplier_import_batches WHERE id = :id AND organization_id = :org'
        );
        $batchStatusQuery->execute(['id' => $supplierBatchId, 'org' => $organizationA]);
        $assert('supplier_xlsx_import_marks_batch_applied', $batchStatusQuery->fetchColumn() === 'applied');
        $assert('supplier_xlsx_import_preserves_product_supplier_mappings',
            count($suppliers->listProductMappings($membershipA, $organizationA)) === $productMappingCountBeforeSupplierImport);
        $supplierMappingsAfterImport = array_values(array_filter(
            $suppliers->listProductMappings($membershipA, $organizationA),
            static fn (array $mapping): bool => $mapping['supplier_id'] === $supplierId
        ));
        $assert('supplier_xlsx_deactivation_preserves_but_disables_product_mappings',
            $supplierMappingsAfterImport !== []
            && count(array_filter($supplierMappingsAfterImport, static fn (array $mapping): bool => (int) $mapping['is_active'] === 1)) === 0);
    } finally {
        if (is_file($temporaryWorkbook)) {
            unlink($temporaryWorkbook);
        }
    }


    // Organization-admin cleanup is transactional, tenant-scoped and preserves reference data.
    $cleanup = new \Procura\Admin\OperationalDataCleanupService();
    $cleanupDeniedForNonAdmin = !\Procura\Admin\OperationalDataCleanupService::canManage($membershipA, $organizationA);
    $db->prepare('UPDATE roles SET code = \'org_admin\' WHERE id = :role AND organization_id = :org')
        ->execute(['role' => $roleA, 'org' => $organizationA]);
    $cleanupAllowedForOrgAdmin = \Procura\Admin\OperationalDataCleanupService::canManage($membershipA, $organizationA);

    $protectedCountsBeforeCleanup = [];
    foreach (['products', 'product_categories', 'suppliers', 'product_suppliers'] as $table) {
        $query = $db->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE organization_id = :org');
        $query->execute(['org' => $organizationA]);
        $protectedCountsBeforeCleanup[$table] = (int) $query->fetchColumn();
    }

    $cleanupPreview = $cleanup->preview($membershipA, $organizationA);
    $cleanupHasOperationalRows = array_sum($cleanupPreview) > 0;
    $invalidCleanupConfirmationRejected = false;
    try {
        $cleanup->purge($membershipA, $organizationA, 'wrong confirmation');
    } catch (RuntimeException) {
        $invalidCleanupConfirmationRejected = true;
    }
    $cleanupAfterInvalidConfirmation = $cleanup->preview($membershipA, $organizationA);
    $cleanupDeletedCounts = $cleanup->purge(
        $membershipA, $organizationA, 'OBRISI NABAVNE PODATKE'
    );
    $cleanupAfterPurge = $cleanup->preview($membershipA, $organizationA);

    $protectedCountsAfterCleanup = [];
    foreach (['products', 'product_categories', 'suppliers', 'product_suppliers'] as $table) {
        $query = $db->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE organization_id = :org');
        $query->execute(['org' => $organizationA]);
        $protectedCountsAfterCleanup[$table] = (int) $query->fetchColumn();
    }
    $cleanupAudit = $db->prepare(
        'SELECT COUNT(*) FROM audit_logs
         WHERE organization_id = :organization_id AND actor_membership_id = :member
           AND action = \'admin.operational_data.purged\' AND entity_id = :entity_id'
    );
    $cleanupAudit->execute(['organization_id' => $organizationA, 'entity_id' => $organizationA, 'member' => $membershipA]);
    $assert(
        'operational_cleanup_is_restricted_to_org_admin',
        $cleanupDeniedForNonAdmin && $cleanupAllowedForOrgAdmin
    );
    $assert(
        'operational_cleanup_requires_exact_confirmation_and_is_atomic',
        $cleanupHasOperationalRows
        && $invalidCleanupConfirmationRejected
        && $cleanupAfterInvalidConfirmation === $cleanupPreview
        && array_sum($cleanupDeletedCounts) === array_sum($cleanupPreview)
        && array_sum($cleanupAfterPurge) === 0
    );
    $assert(
        'operational_cleanup_preserves_catalog_categories_suppliers_and_mappings',
        $protectedCountsBeforeCleanup === $protectedCountsAfterCleanup
    );
    $assert(
        'operational_cleanup_writes_audit_record',
        (int) $cleanupAudit->fetchColumn() === 1
    );
    $db->prepare('UPDATE roles SET code = \'integration_a\' WHERE id = :role AND organization_id = :org')
        ->execute(['role' => $roleA, 'org' => $organizationA]);

    // A revoked membership must disappear from subsequent access checks.
    $db->prepare('UPDATE memberships SET status = \'revoked\', updated_at = NOW() WHERE id = :id')
        ->execute(['id' => $membershipB]);
    $activeMemberships = $auth->activeMembershipsForUser($userId);
    $assert('revoked_membership_is_not_returned', count($activeMemberships) === 1);
    $assert(
        'revoked_membership_is_not_authorized',
        !Authorization::allows($membershipB, $organizationB, $permissionCode)
    );

    // Deactivating the account removes all active organization context.
    $db->prepare('UPDATE users SET is_active = 0, updated_at = NOW() WHERE id = :id')
        ->execute(['id' => $userId]);
    $assert('deactivated_user_has_no_active_memberships', $auth->activeMembershipsForUser($userId) === []);
    $assert(
        'deactivated_user_loses_permission_access',
        !Authorization::allows($membershipA, $organizationA, $permissionCode)
    );
    $assert(
        'deactivated_user_loses_location_access',
        !Authorization::canAccessLocation($membershipA, $organizationA, $locationA)
    );

    // Audit snapshots must preserve Serbian Unicode and valid JSON encoding.
    AuditLogger::record(
        $organizationA,
        $membershipA,
        'integration.test',
        'integration_fixture',
        $userId,
        ['name' => 'Kafić – pre izmene'],
        ['name' => 'Kafić – posle izmene']
    );
    $auditQuery = $db->prepare(
        'SELECT before_data, after_data
         FROM audit_logs
         WHERE organization_id = :organization_id
           AND entity_id = :entity_id
           AND action = \'integration.test\'
         ORDER BY created_at DESC
         LIMIT 1'
    );
    $auditQuery->execute(['organization_id' => $organizationA, 'entity_id' => $userId]);
    $audit = $auditQuery->fetch();
    $before = $audit ? json_decode($audit['before_data'], true) : null;
    $after = $audit ? json_decode($audit['after_data'], true) : null;
    $assert('audit_event_is_written', is_array($audit));
    $assert(
        'audit_snapshots_preserve_unicode',
        ($before['name'] ?? null) === 'Kafić – pre izmene'
        && ($after['name'] ?? null) === 'Kafić – posle izmene'
    );
} catch (Throwable $exception) {
    $checks['integration_setup_or_execution'] = false;
    fwrite(STDERR, 'Integration test error: ' . $exception->getMessage() . PHP_EOL);
}


$failed = array_filter($checks, static fn (bool $passed): bool => !$passed);
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
echo sprintf("Result: %d passed, %d failed. Fixtures retained in disposable test database.\n", count($checks) - count($failed), count($failed));

exit($failed === [] ? 0 : 1);
