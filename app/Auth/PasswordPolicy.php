<?php
declare(strict_types=1);

namespace Procura\Auth;

use InvalidArgumentException;
use Procura\Core\Database;

final class PasswordPolicy
{
    public static function forOrganization(string $organizationId): array
    {
        $query = Database::connection()->prepare(
            'SELECT minimum_length, require_uppercase, require_lowercase,
                    require_number, require_symbol
             FROM organization_password_policies WHERE organization_id = :organization_id'
        );
        $query->execute(['organization_id' => $organizationId]);
        $policy = $query->fetch();
        if (!$policy) {
            return [
                'minimum_length' => 4,
                'require_uppercase' => 0,
                'require_lowercase' => 0,
                'require_number' => 0,
                'require_symbol' => 0,
            ];
        }
        $policy['minimum_length'] = (int) $policy['minimum_length'];
        foreach (['require_uppercase', 'require_lowercase', 'require_number', 'require_symbol'] as $key) {
            $policy[$key] = (int) $policy[$key];
        }
        return $policy;
    }

    public static function assertValid(string $password, array $policy): void
    {
        $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($length < (int) $policy['minimum_length']) {
            throw new InvalidArgumentException('Lozinka mora imati najmanje ' . (int) $policy['minimum_length'] . ' znakova.');
        }
        if ((int) ($policy['require_uppercase'] ?? 0) === 1 && !preg_match('/\p{Lu}/u', $password)) {
            throw new InvalidArgumentException('Lozinka mora sadržati najmanje jedno veliko slovo.');
        }
        if ((int) ($policy['require_lowercase'] ?? 0) === 1 && !preg_match('/\p{Ll}/u', $password)) {
            throw new InvalidArgumentException('Lozinka mora sadržati najmanje jedno malo slovo.');
        }
        if ((int) ($policy['require_number'] ?? 0) === 1 && !preg_match('/[0-9]/', $password)) {
            throw new InvalidArgumentException('Lozinka mora sadržati najmanje jednu cifru.');
        }
        if ((int) ($policy['require_symbol'] ?? 0) === 1 && !preg_match('/[^\p{L}\p{N}]/u', $password)) {
            throw new InvalidArgumentException('Lozinka mora sadržati najmanje jedan znak koji nije slovo ili cifra.');
        }
    }
}

