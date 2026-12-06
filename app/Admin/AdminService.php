<?php
declare(strict_types=1);

namespace Procura\Admin;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PDO;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Auth\PasswordPolicy;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;

/**
 * Organization-scoped membership administration.
 *
 * A membership is activated/deactivated within one organization. The global
 * user record is never disabled by this service because the same account may
 * belong to other organizations.
 */
final class AdminService
{
    public function listUsers(string $actorMembershipId, string $organizationId): array
    {
        $this->authorize($actorMembershipId, $organizationId);
        $query = Database::connection()->prepare(
            'SELECT m.id AS membership_id, m.status AS membership_status, m.location_access_scope,
                    u.id AS user_id, u.email, u.full_name, u.is_active AS user_is_active,
                    GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ", ") AS role_names,
                    GROUP_CONCAT(DISTINCT r.code ORDER BY r.code SEPARATOR ",") AS role_codes,
                    GROUP_CONCAT(DISTINCT l.name ORDER BY l.name SEPARATOR ", ") AS location_names,
                    COUNT(DISTINCT mla.location_id) AS location_count
             FROM memberships m
             INNER JOIN users u ON u.id = m.user_id
             LEFT JOIN membership_roles mr
               ON mr.membership_id = m.id AND mr.organization_id = m.organization_id
             LEFT JOIN roles r
               ON r.id = mr.role_id AND r.organization_id = mr.organization_id
             LEFT JOIN membership_location_access mla
               ON mla.membership_id = m.id AND mla.organization_id = m.organization_id
             LEFT JOIN locations l
               ON l.id = mla.location_id AND l.organization_id = mla.organization_id
             WHERE m.organization_id = :organization_id
             GROUP BY m.id, m.status, m.location_access_scope, u.id, u.email, u.full_name, u.is_active
             ORDER BY u.full_name ASC, u.email ASC'
        );
        $query->execute(['organization_id' => $organizationId]);
        return $query->fetchAll();
    }

    public function listRoles(string $actorMembershipId, string $organizationId): array
    {
        $this->authorize($actorMembershipId, $organizationId);
        $isOrgAdmin = $this->isOrgAdmin($actorMembershipId, $organizationId);
        $query = Database::connection()->prepare(
            'SELECT id, code, name FROM roles
             WHERE organization_id = :organization_id
             ORDER BY name ASC'
        );
        $query->execute(['organization_id' => $organizationId]);
        $roles = $query->fetchAll();
        return array_values(array_filter(
            $roles,
            static fn (array $role): bool => $role['code'] !== 'org_admin' || $isOrgAdmin
        ));
    }

    public function passwordPolicy(string $actorMembershipId, string $organizationId): array
    {
        $this->authorize($actorMembershipId, $organizationId);
        return PasswordPolicy::forOrganization($organizationId);
    }

    public function canManagePasswordPolicy(string $actorMembershipId, string $organizationId): bool
    {
        $this->authorize($actorMembershipId, $organizationId);
        return $this->isOrgAdmin($actorMembershipId, $organizationId);
    }

    public function savePasswordPolicy(
        string $actorMembershipId,
        string $organizationId,
        int $minimumLength,
        array $requirements
    ): void {
        $this->authorize($actorMembershipId, $organizationId);
        $this->authorizePasswordPolicy($actorMembershipId, $organizationId);
        if ($minimumLength < 4 || $minimumLength > 128) {
            throw new CodedInvalidArgumentException('admin.error.password_min_length', 'Minimalna dužina mora biti između 4 i 128 znakova.');
        }
        $values = [];
        foreach (['uppercase', 'lowercase', 'number', 'symbol'] as $name) {
            $values[$name] = in_array($name, $requirements, true) ? 1 : 0;
        }

        $db = Database::connection();
        $before = PasswordPolicy::forOrganization($organizationId);
        $db->beginTransaction();
        try {
            $db->prepare(
                'INSERT INTO organization_password_policies
                    (organization_id, minimum_length, require_uppercase, require_lowercase,
                     require_number, require_symbol, updated_by_membership_id, updated_at)
                 VALUES (:organization_id, :minimum_length, :uppercase, :lowercase,
                         :number, :symbol, :actor, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    minimum_length = VALUES(minimum_length),
                    require_uppercase = VALUES(require_uppercase),
                    require_lowercase = VALUES(require_lowercase),
                    require_number = VALUES(require_number),
                    require_symbol = VALUES(require_symbol),
                    updated_by_membership_id = VALUES(updated_by_membership_id),
                    updated_at = UTC_TIMESTAMP()'
            )->execute([
                'organization_id' => $organizationId,
                'minimum_length' => $minimumLength,
                'uppercase' => $values['uppercase'],
                'lowercase' => $values['lowercase'],
                'number' => $values['number'],
                'symbol' => $values['symbol'],
                'actor' => $actorMembershipId,
            ]);
            AuditLogger::record(
                $organizationId, $actorMembershipId, 'admin.password_policy.updated',
                'organization_password_policy', $organizationId, $before,
                ['minimum_length' => $minimumLength,
                 'require_uppercase' => $values['uppercase'],
                 'require_lowercase' => $values['lowercase'],
                 'require_number' => $values['number'],
                 'require_symbol' => $values['symbol']]
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function listLocations(string $actorMembershipId, string $organizationId): array
    {
        $this->authorize($actorMembershipId, $organizationId);
        $query = Database::connection()->prepare(
            'SELECT id, code, name FROM locations
             WHERE organization_id = :organization_id AND is_active = 1
             ORDER BY name ASC'
        );
        $query->execute(['organization_id' => $organizationId]);
        return $query->fetchAll();
    }

    /**
     * Create a global account when email is new, or attach an existing account
     * to this organization. Existing global account data is never overwritten.
     */
    public function createMembership(
        string $actorMembershipId,
        string $organizationId,
        string $email,
        string $fullName,
        ?string $initialPassword,
        string $roleCode,
        array $locationIds,
        ?bool $allLocationsAccess = null
    ): string {
        $this->authorize($actorMembershipId, $organizationId);
        $email = strtolower(trim($email));
        $fullName = trim($fullName);
        $initialPassword = $initialPassword ?? '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw new CodedInvalidArgumentException('admin.error.email_invalid', 'Unesite ispravnu email adresu.');
        }
        if (self::length($fullName) < 2 || self::length($fullName) > 190) {
            throw new CodedInvalidArgumentException('admin.error.name_length', 'Ime i prezime moraju imati 2 do 190 karaktera.');
        }
        if (strlen($initialPassword) > 4096) {
            throw new CodedInvalidArgumentException('admin.error.initial_password_length', 'Početna lozinka je predugačka.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $role = $this->findAssignableRole($db, $actorMembershipId, $organizationId, $roleCode);
            $allLocationsAccess ??= ($roleCode === 'procurement');
            $validLocations = $this->validateLocations($db, $organizationId, $locationIds, $allLocationsAccess);
            $userQuery = $db->prepare('SELECT id, is_active FROM users WHERE email = :email FOR UPDATE');
            $userQuery->execute(['email' => $email]);
            $user = $userQuery->fetch();

            if ($user) {
                if ((int) $user['is_active'] !== 1) {
                    throw new CodedInvalidArgumentException('admin.error.user_globally_inactive', 'Postojeći korisnički nalog je globalno deaktiviran. Potrebna je platform administracija.');
                }
                $userId = (string) $user['id'];
                $existingMembership = $db->prepare(
                    'SELECT id FROM memberships WHERE organization_id = :organization_id AND user_id = :user_id'
                );
                $existingMembership->execute(['organization_id' => $organizationId, 'user_id' => $userId]);
                if ($existingMembership->fetchColumn()) {
                    throw new CodedInvalidArgumentException('admin.error.already_member', 'Korisnik je već član ove organizacije. Izmenite postojeći nalog.');
                }
            } else {
                PasswordPolicy::assertValid($initialPassword, PasswordPolicy::forOrganization($organizationId));
                $userId = self::uuid();
                $insertUser = $db->prepare(
                    'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at, updated_at)
                     VALUES (:id, :email, :password_hash, :full_name, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
                );
                $insertUser->execute([
                    'id' => $userId,
                    'email' => $email,
                    'password_hash' => password_hash($initialPassword, PASSWORD_DEFAULT),
                    'full_name' => $fullName,
                ]);
            }

            $membershipId = self::uuid();
            $db->prepare(
                'INSERT INTO memberships (id, organization_id, user_id, status, location_access_scope, created_at, updated_at)
                 VALUES (:id, :organization_id, :user_id, "active", :location_scope, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([
                'id' => $membershipId,
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'location_scope' => $allLocationsAccess ? 'all' : 'assigned',
            ]);
            $db->prepare(
                'INSERT INTO membership_roles (organization_id, membership_id, role_id)
                 VALUES (:organization_id, :membership_id, :role_id)'
            )->execute([
                'organization_id' => $organizationId,
                'membership_id' => $membershipId,
                'role_id' => $role['id'],
            ]);
            $this->replaceLocations($db, $organizationId, $membershipId, $validLocations);

            AuditLogger::record(
                $organizationId, $actorMembershipId, 'admin.membership.created',
                'membership', $membershipId, null,
                [
                    'user_id' => $userId,
                    'email' => $email,
                    'role' => $roleCode,
                    'location_ids' => $validLocations,
                    'location_access_scope' => $allLocationsAccess ? 'all' : 'assigned',
                    'existing_global_user' => (bool) $user,
                ]
            );
            $db->commit();
            return $membershipId;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateMembership(
        string $actorMembershipId,
        string $organizationId,
        string $membershipId,
        string $roleCode,
        array $locationIds,
        bool $active,
        bool $allLocationsAccess = false
    ): void {
        $this->authorize($actorMembershipId, $organizationId);
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $memberQuery = $db->prepare(
                'SELECT m.id, m.status, m.location_access_scope, u.email, u.full_name
                 FROM memberships m INNER JOIN users u ON u.id = m.user_id
                 WHERE m.id = :membership_id AND m.organization_id = :organization_id
                 FOR UPDATE'
            );
            $memberQuery->execute(['membership_id' => $membershipId, 'organization_id' => $organizationId]);
            $member = $memberQuery->fetch();
            if (!$member) {
                throw new CodedInvalidArgumentException('admin.error.membership_not_found', 'Članstvo nije pronađeno u ovoj organizaciji.');
            }
            if ($membershipId === $actorMembershipId && !$active) {
                throw new CodedInvalidArgumentException('admin.error.self_deactivation', 'Ne možete deaktivirati sopstveno članstvo.');
            }

            $role = $this->findAssignableRole($db, $actorMembershipId, $organizationId, $roleCode);
            $validLocations = $this->validateLocations($db, $organizationId, $locationIds, $allLocationsAccess);

            $previousRoleCode = $this->currentRoleCode($db, $organizationId, $membershipId);
            if ($previousRoleCode === 'org_admin' && !$this->isOrgAdmin($actorMembershipId, $organizationId)) {
                throw new CodedInvalidArgumentException('admin.error.admin_membership_protected', 'Samo administrator organizacije može menjati članstvo drugog administratora.');
            }
            if ((!$active || $roleCode !== 'org_admin') && $previousRoleCode === 'org_admin') {
                $count = $db->prepare(
                    'SELECT COUNT(DISTINCT m.id)
                     FROM memberships m
                     INNER JOIN membership_roles mr
                       ON mr.membership_id = m.id AND mr.organization_id = m.organization_id
                     INNER JOIN roles r
                       ON r.id = mr.role_id AND r.organization_id = mr.organization_id
                     WHERE m.organization_id = :organization_id
                       AND m.status = "active" AND r.code = "org_admin"
                       AND m.id <> :membership_id'
                );
                $count->execute(['organization_id' => $organizationId, 'membership_id' => $membershipId]);
                if ((int) $count->fetchColumn() === 0) {
                    throw new CodedInvalidArgumentException('admin.error.last_admin_required', 'Organizacija mora imati najmanje jednog aktivnog administratora.');
                }
            }

            $before = [
                'status' => (string) $member['status'],
                'location_access_scope' => (string) $member['location_access_scope'],
                'role' => $previousRoleCode,
                'location_ids' => $this->currentLocationIds($db, $organizationId, $membershipId),
            ];

            $db->prepare(
                'UPDATE memberships SET status = :status, location_access_scope = :location_scope, updated_at = UTC_TIMESTAMP()
                 WHERE id = :membership_id AND organization_id = :organization_id'
            )->execute([
                'status' => $active ? 'active' : 'inactive',
                'location_scope' => $allLocationsAccess ? 'all' : 'assigned',
                'membership_id' => $membershipId,
                'organization_id' => $organizationId,
            ]);
            $db->prepare(
                'DELETE FROM membership_roles WHERE membership_id = :membership_id AND organization_id = :organization_id'
            )->execute(['membership_id' => $membershipId, 'organization_id' => $organizationId]);
            $db->prepare(
                'INSERT INTO membership_roles (organization_id, membership_id, role_id)
                 VALUES (:organization_id, :membership_id, :role_id)'
            )->execute([
                'organization_id' => $organizationId,
                'membership_id' => $membershipId,
                'role_id' => $role['id'],
            ]);
            $this->replaceLocations($db, $organizationId, $membershipId, $validLocations);

            AuditLogger::record(
                $organizationId, $actorMembershipId, 'admin.membership.updated',
                'membership', $membershipId, $before,
                [
                    'status' => $active ? 'active' : 'inactive',
                    'role' => $roleCode,
                    'location_ids' => $validLocations,
                    'location_access_scope' => $allLocationsAccess ? 'all' : 'assigned',
                ]
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function setUserPassword(
        string $actorMembershipId,
        string $organizationId,
        string $targetMembershipId,
        string $newPassword,
        bool $acknowledgeGlobalChange
    ): void {
        $this->authorize($actorMembershipId, $organizationId);
        $this->authorizePasswordPolicy($actorMembershipId, $organizationId);
        if (!$acknowledgeGlobalChange) {
            throw new CodedInvalidArgumentException('admin.error.global_password_confirmation', 'Potvrdite da promena utiče na prijavu korisnika u svim organizacijama.');
        }
        PasswordPolicy::assertValid($newPassword, PasswordPolicy::forOrganization($organizationId));
        if (strlen($newPassword) > 4096) {
            throw new CodedInvalidArgumentException('admin.error.password_too_long', 'Lozinka je predugačka.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $target = $db->prepare(
                'SELECT u.id FROM memberships m
                 INNER JOIN users u ON u.id = m.user_id
                 WHERE m.id = :membership_id AND m.organization_id = :organization_id
                   AND m.status = \'active\' AND u.is_active = 1 FOR UPDATE'
            );
            $target->execute(['membership_id' => $targetMembershipId, 'organization_id' => $organizationId]);
            $userId = $target->fetchColumn();
            if ($userId === false) {
                throw new CodedInvalidArgumentException('admin.error.active_user_not_found', 'Aktivni korisnik nije pronađen u ovoj organizaciji.');
            }
            $db->prepare('UPDATE users SET password_hash = :password_hash, updated_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute(['password_hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $userId]);
            AuditLogger::record(
                $organizationId, $actorMembershipId, 'admin.user_password.updated',
                'user', (string) $userId, null,
                ['password_updated' => true, 'credential_scope' => 'all organizations']
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    private const INDIVIDUAL_PERMISSION_CODES = [
        'financial.view',
        'financial.invoice.manage',
        'financial.posting.manage',
        'financial.payment.manage',
    ];

    public function listMembershipPermissions(
        string $actorMembershipId,
        string $organizationId,
        string $targetMembershipId
    ): array {
        $this->authorizePrivilegeAdministration($actorMembershipId, $organizationId);
        $this->assertMembershipInOrganization($organizationId, $targetMembershipId);

        $query = Database::connection()->prepare(
            'SELECT p.code, p.description AS name, mp.granted_at, mp.granted_by_membership_id,
                    grantor.full_name AS granted_by_name
             FROM membership_permissions mp
             INNER JOIN permissions p ON p.id = mp.permission_id
             INNER JOIN memberships grantor_membership
               ON grantor_membership.id = mp.granted_by_membership_id
              AND grantor_membership.organization_id = mp.organization_id
             INNER JOIN users grantor ON grantor.id = grantor_membership.user_id
             WHERE mp.organization_id = :organization_id
               AND mp.membership_id = :membership_id
             ORDER BY p.code'
        );
        $query->execute([
            'organization_id' => $organizationId,
            'membership_id' => $targetMembershipId,
        ]);
        return $query->fetchAll();
    }

    public function setMembershipPermissions(
        string $actorMembershipId,
        string $organizationId,
        string $targetMembershipId,
        array $permissionCodes
    ): void {
        $this->authorizePrivilegeAdministration($actorMembershipId, $organizationId);
        $this->assertMembershipInOrganization($organizationId, $targetMembershipId);

        $codes = array_values(array_unique(array_map(
            static fn ($code): string => trim((string) $code),
            $permissionCodes
        )));
        foreach ($codes as $code) {
            if (!in_array($code, self::INDIVIDUAL_PERMISSION_CODES, true)) {
                throw new CodedInvalidArgumentException('admin.error.permission_not_assignable', 'Izabrana privilegija ne može se dodeliti individualno.');
            }
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $currentQuery = $db->prepare(
                'SELECT p.code FROM membership_permissions mp
                 INNER JOIN permissions p ON p.id = mp.permission_id
                 WHERE mp.organization_id = :organization_id
                   AND mp.membership_id = :membership_id
                 ORDER BY p.code FOR UPDATE'
            );
            $currentQuery->execute([
                'organization_id' => $organizationId,
                'membership_id' => $targetMembershipId,
            ]);
            $before = $currentQuery->fetchAll(PDO::FETCH_COLUMN);
            sort($before);
            sort($codes);

            if ($before !== $codes) {
                $db->prepare(
                    'DELETE FROM membership_permissions
                     WHERE organization_id = :organization_id AND membership_id = :membership_id'
                )->execute([
                    'organization_id' => $organizationId,
                    'membership_id' => $targetMembershipId,
                ]);

                $findPermission = $db->prepare(
                    'SELECT id FROM permissions WHERE code = :code LIMIT 1'
                );
                $insert = $db->prepare(
                    'INSERT INTO membership_permissions
                     (organization_id, membership_id, permission_id, granted_by_membership_id, granted_at)
                     VALUES (:organization_id, :membership_id, :permission_id, :actor_membership_id, UTC_TIMESTAMP())'
                );
                foreach ($codes as $code) {
                    $findPermission->execute(['code' => $code]);
                    $permissionId = $findPermission->fetchColumn();
                    if ($permissionId === false) {
                        throw new CodedRuntimeException('common.error.generic', 'Nedostaje definicija privilegije: ' . $code);
                    }
                    $insert->execute([
                        'organization_id' => $organizationId,
                        'membership_id' => $targetMembershipId,
                        'permission_id' => $permissionId,
                        'actor_membership_id' => $actorMembershipId,
                    ]);
                }

                AuditLogger::record(
                    $organizationId,
                    $actorMembershipId,
                    'admin.membership_permissions.updated',
                    'membership',
                    $targetMembershipId,
                    ['permissions' => $before],
                    ['permissions' => $codes]
                );
            }
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private function authorizePrivilegeAdministration(string $actorMembershipId, string $organizationId): void
    {
        $this->authorize($actorMembershipId, $organizationId);
        if (!$this->isOrgAdmin($actorMembershipId, $organizationId)) {
            throw new CodedRuntimeException('admin.error.finance_permission_forbidden', 'Samo administrator organizacije može dodeljivati finansijske privilegije.');
        }
    }

    private function authorizePasswordPolicy(string $actorMembershipId, string $organizationId): void
    {
        if (!$this->isOrgAdmin($actorMembershipId, $organizationId)) {
            throw new CodedRuntimeException('admin.error.password_policy_forbidden', 'Samo administrator organizacije može menjati pravila za lozinke.');
        }
    }

    private function assertMembershipInOrganization(string $organizationId, string $membershipId): void
    {
        $query = Database::connection()->prepare(
            'SELECT 1 FROM memberships
             WHERE id = :membership_id AND organization_id = :organization_id LIMIT 1'
        );
        $query->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
        ]);
        if ($query->fetchColumn() === false) {
            throw new CodedInvalidArgumentException('admin.error.membership_not_found', 'Članstvo nije pronađeno u ovoj organizaciji.');
        }
    }

    private function authorize(string $actorMembershipId, string $organizationId): void
    {
        if (!Authorization::allows($actorMembershipId, $organizationId, 'users.manage')) {
            throw new CodedRuntimeException('common.error.forbidden', 'Nemate dozvolu za administraciju korisnika.');
        }
    }

    private function isOrgAdmin(string $membershipId, string $organizationId): bool
    {
        $query = Database::connection()->prepare(
            'SELECT 1 FROM membership_roles mr
             INNER JOIN roles r ON r.id = mr.role_id AND r.organization_id = mr.organization_id
             INNER JOIN memberships m ON m.id = mr.membership_id AND m.organization_id = mr.organization_id
             WHERE mr.membership_id = :membership_id AND mr.organization_id = :organization_id
               AND m.status = "active" AND r.code = "org_admin" LIMIT 1'
        );
        $query->execute(['membership_id' => $membershipId, 'organization_id' => $organizationId]);
        return $query->fetchColumn() !== false;
    }

    private function findAssignableRole(PDO $db, string $actorMembershipId, string $organizationId, string $roleCode): array
    {
        if ($roleCode === 'org_admin' && !$this->isOrgAdmin($actorMembershipId, $organizationId)) {
            throw new CodedInvalidArgumentException('admin.error.admin_role_assignment', 'Samo postojeći administrator organizacije može dodeliti ulogu administratora.');
        }
        $query = $db->prepare(
            'SELECT id, code, name FROM roles
             WHERE organization_id = :organization_id AND code = :code LIMIT 1'
        );
        $query->execute(['organization_id' => $organizationId, 'code' => $roleCode]);
        $role = $query->fetch();
        if (!$role) {
            throw new CodedInvalidArgumentException('admin.error.role_not_found', 'Izabrana uloga ne postoji u ovoj organizaciji.');
        }
        return $role;
    }

    private function validateLocations(PDO $db, string $organizationId, array $locationIds, bool $allLocationsAccess = false): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string) $id), $locationIds),
            static fn (string $id): bool => $id !== ''
        )));
        if (!$ids && !$allLocationsAccess) {
            throw new CodedInvalidArgumentException('admin.error.location_required', 'Dodelite najmanje jednu aktivnu lokaciju ili uključite pristup svim lokacijama.');
        }
        if ($allLocationsAccess && !$ids) { return []; }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $db->prepare(
            'SELECT id FROM locations WHERE organization_id = ? AND is_active = 1 AND id IN (' . $placeholders . ')'
        );
        $query->execute(array_merge([$organizationId], $ids));
        $valid = $query->fetchAll(PDO::FETCH_COLUMN);
        if (count($valid) !== count($ids)) {
            throw new CodedInvalidArgumentException('admin.error.location_invalid', 'Jedna ili više lokacija nisu aktivne ili ne pripadaju ovoj organizaciji.');
        }
        sort($valid);
        return $valid;
    }

    private function replaceLocations(PDO $db, string $organizationId, string $membershipId, array $locationIds): void
    {
        $db->prepare(
            'DELETE FROM membership_location_access WHERE membership_id = :membership_id AND organization_id = :organization_id'
        )->execute(['membership_id' => $membershipId, 'organization_id' => $organizationId]);
        $insert = $db->prepare(
            'INSERT INTO membership_location_access (organization_id, membership_id, location_id)
             VALUES (:organization_id, :membership_id, :location_id)'
        );
        foreach ($locationIds as $locationId) {
            $insert->execute([
                'organization_id' => $organizationId,
                'membership_id' => $membershipId,
                'location_id' => $locationId,
            ]);
        }
    }

    private function currentRoleCode(PDO $db, string $organizationId, string $membershipId): ?string
    {
        $query = $db->prepare(
            'SELECT r.code FROM membership_roles mr
             INNER JOIN roles r ON r.id = mr.role_id AND r.organization_id = mr.organization_id
             WHERE mr.organization_id = :organization_id AND mr.membership_id = :membership_id LIMIT 1'
        );
        $query->execute(['organization_id' => $organizationId, 'membership_id' => $membershipId]);
        $value = $query->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private function currentLocationIds(PDO $db, string $organizationId, string $membershipId): array
    {
        $query = $db->prepare(
            'SELECT location_id FROM membership_location_access
             WHERE organization_id = :organization_id AND membership_id = :membership_id ORDER BY location_id'
        );
        $query->execute(['organization_id' => $organizationId, 'membership_id' => $membershipId]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function length(string $value): int
    {
        $length = preg_match_all('/./us', $value, $matches);
        if ($length === false) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Tekst mora biti ispravan UTF-8.');
        }
        return $length;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4),
            substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}

