<?php
declare(strict_types=1);

namespace Procura\Auth;

use PDO;
use Procura\Core\Database;

final class AuthService
{

    /**
     * Reload active organization memberships from the database.
     *
     * Session data is only a navigation snapshot; it must never be treated
     * as the authority for current access after a role or membership change.
     */
    public function activeMembershipsForUser(string $userId): array
    {
        $query = Database::connection()->prepare(
            'SELECT m.id AS membership_id, m.organization_id,
                    o.name AS organization_name, o.slug AS organization_slug
             FROM memberships m
             INNER JOIN organizations o ON o.id = m.organization_id
             INNER JOIN users u ON u.id = m.user_id
             WHERE m.user_id = :user_id
               AND m.status = \'active\'
               AND o.status = \'active\'
               AND u.is_active = 1
             ORDER BY o.name ASC'
        );
        $query->execute(['user_id' => $userId]);

        return $query->fetchAll();
    }

    public function authenticate(string $email, string $password): ?array
    {
        $email = strtolower(trim($email));
        if ($email === '' || $password === '' || strlen($email) > 190 || strlen($password) > 4096) {
            return null;
        }

        $db = Database::connection();
        $statement = $db->prepare(
            'SELECT id, email, password_hash, full_name, is_active
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();
        $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $passwordValid = password_verify($password, $hash);

        if (!$user || (int) $user['is_active'] !== 1 || !$passwordValid) {
            return null;
        }

        $membershipQuery = $db->prepare(
            'SELECT m.id AS membership_id, m.organization_id, o.name AS organization_name, o.slug AS organization_slug
             FROM memberships m
             INNER JOIN organizations o ON o.id = m.organization_id
             WHERE m.user_id = :user_id
               AND m.status = \'active\'
               AND o.status = \'active\'
             ORDER BY o.name ASC'
        );
        $membershipQuery->execute(['user_id' => $user['id']]);
        $memberships = $membershipQuery->fetchAll();

        if (!$memberships) {
            return null;
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $rehash = $db->prepare('UPDATE users SET password_hash = :hash, updated_at = NOW() WHERE id = :id');
            $rehash->execute([
                'hash' => password_hash($password, PASSWORD_DEFAULT),
                'id' => $user['id'],
            ]);
        }

        $db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')
            ->execute(['id' => $user['id']]);

        unset($user['password_hash'], $user['is_active']);

        return [
            'user' => $user,
            'memberships' => $memberships,
        ];
    }
}
