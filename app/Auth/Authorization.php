<?php
declare(strict_types=1);

namespace Procura\Auth;

use PDO;
use Procura\Core\Database;

final class Authorization
{
    public static function allows(string $membershipId, string $organizationId, string $permission): bool
    {
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT 1
             FROM membership_roles mr
             INNER JOIN role_permissions rp
               ON rp.role_id = mr.role_id
              AND rp.organization_id = mr.organization_id
             INNER JOIN permissions p ON p.id = rp.permission_id
             INNER JOIN memberships m
               ON m.id = mr.membership_id
              AND m.organization_id = mr.organization_id
             INNER JOIN roles r
               ON r.id = mr.role_id
              AND r.organization_id = mr.organization_id
             WHERE mr.membership_id = :membership_id
               AND mr.organization_id = :organization_id
               AND m.status = \'active\'
               AND p.code = :permission
             LIMIT 1'
        );
        $query->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
            'permission' => $permission,
        ]);

        return $query->fetchColumn() !== false;
    }

    public static function canAccessLocation(
        string $membershipId,
        string $organizationId,
        string $locationId
    ): bool {
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT 1
             FROM membership_location_access
             WHERE membership_id = :membership_id
               AND organization_id = :organization_id
               AND location_id = :location_id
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
