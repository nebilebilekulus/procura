<?php
declare(strict_types=1);

namespace Procura\Auth;

use Procura\Core\Database;

final class Authorization
{
    public static function allows(string $membershipId, string $organizationId, string $permission): bool
    {
        $db = Database::connection();
        $activeContext = 'EXISTS (
            SELECT 1 FROM memberships m
            INNER JOIN users u ON u.id = m.user_id
            INNER JOIN organizations o ON o.id = m.organization_id
            WHERE m.id = :context_membership_id AND m.organization_id = :context_organization_id
              AND m.status = \'active\' AND u.is_active = 1 AND o.status = \'active\'
        )';

        $roleQuery = $db->prepare(
            'SELECT 1
             FROM membership_roles mr
             INNER JOIN role_permissions rp
               ON rp.role_id = mr.role_id AND rp.organization_id = mr.organization_id
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE mr.membership_id = :membership_id
               AND mr.organization_id = :organization_id
               AND p.code = :permission
               AND ' . $activeContext . '
             LIMIT 1'
        );
        $roleQuery->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
            'permission' => $permission,
            'context_membership_id' => $membershipId,
            'context_organization_id' => $organizationId,
        ]);
        if ($roleQuery->fetchColumn() !== false) {
            return true;
        }

        $grantQuery = $db->prepare(
            'SELECT 1
             FROM membership_permissions mp
             INNER JOIN permissions p ON p.id = mp.permission_id
             WHERE mp.membership_id = :membership_id
               AND mp.organization_id = :organization_id
               AND p.code = :permission
               AND ' . $activeContext . '
             LIMIT 1'
        );
        $grantQuery->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
            'permission' => $permission,
            'context_membership_id' => $membershipId,
            'context_organization_id' => $organizationId,
        ]);

        return $grantQuery->fetchColumn() !== false;
    }

    public static function isActiveMembership(string $membershipId, string $organizationId): bool
    {
        $query = Database::connection()->prepare(
            'SELECT 1 FROM memberships m
             INNER JOIN users u ON u.id = m.user_id
             INNER JOIN organizations o ON o.id = m.organization_id
             WHERE m.id = :membership_id AND m.organization_id = :organization_id
               AND m.status = \'active\' AND u.is_active = 1 AND o.status = \'active\'
             LIMIT 1'
        );
        $query->execute(['membership_id' => $membershipId, 'organization_id' => $organizationId]);
        return $query->fetchColumn() !== false;
    }

    public static function canAccessLocation(
        string $membershipId,
        string $organizationId,
        string $locationId
    ): bool {
        $db = Database::connection();
        $scopeQuery = $db->prepare(
            'SELECT m.location_access_scope FROM memberships m
             INNER JOIN users u ON u.id = m.user_id
             INNER JOIN organizations o ON o.id = m.organization_id
             INNER JOIN locations l ON l.id = :location_id AND l.organization_id = m.organization_id
             WHERE m.id = :membership_id AND m.organization_id = :organization_id
               AND m.status = \'active\' AND u.is_active = 1 AND o.status = \'active\' AND l.is_active = 1
             LIMIT 1'
        );
        $scopeQuery->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
            'location_id' => $locationId,
        ]);
        $scope = $scopeQuery->fetchColumn();
        if ($scope === 'all') { return true; }
        if ($scope === false) { return false; }

        $query = $db->prepare(
            'SELECT 1
             FROM membership_location_access mla
             INNER JOIN memberships m
               ON m.id = mla.membership_id
              AND m.organization_id = mla.organization_id
             INNER JOIN users u ON u.id = m.user_id
             INNER JOIN organizations o ON o.id = mla.organization_id
             INNER JOIN locations l
               ON l.id = mla.location_id
              AND l.organization_id = mla.organization_id
             WHERE mla.membership_id = :membership_id
               AND mla.organization_id = :organization_id
               AND mla.location_id = :location_id
               AND m.status = \'active\'
               AND u.is_active = 1
               AND o.status = \'active\'
               AND l.is_active = 1
             LIMIT 1'
        );
        $query->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
            'location_id' => $locationId,
        ]);

        return $query->fetchColumn() !== false;
    }
}
