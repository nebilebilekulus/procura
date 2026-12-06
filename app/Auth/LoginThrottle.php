<?php
declare(strict_types=1);

namespace Procura\Auth;

use Procura\Core\Config;
use Procura\Core\Database;
use Procura\Core\CodedRuntimeException;

final class LoginThrottle
{
    private const WINDOW_MINUTES = 15;
    private const MAX_EMAIL_ATTEMPTS = 8;
    private const MAX_IP_ATTEMPTS = 30;

    private function applicationKey(): string
    {
        $key = Config::get('APP_KEY');
        if ($key === null || strlen($key) < 32 || str_contains($key, 'replace-with')) {
            throw new CodedRuntimeException('common.error.generic', 'Set a unique APP_KEY with at least 32 random characters.');
        }
        return $key;
    }

    public function isBlocked(string $email, string $ip): bool
    {
        $key = $this->applicationKey();
        $emailHash = hash_hmac('sha256', strtolower(trim($email)), $key);
        $ipHash = hash_hmac('sha256', $ip, $key);

        $query = Database::connection()->prepare(
            'SELECT
                SUM(email_fingerprint = :email_hash) AS email_count,
                SUM(ip_fingerprint = :ip_hash) AS ip_count
             FROM login_attempts
             WHERE was_successful = 0
               AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE)'
        );
        $query->execute(['email_hash' => $emailHash, 'ip_hash' => $ipHash]);
        $counts = $query->fetch() ?: [];

        return (int) ($counts['email_count'] ?? 0) >= self::MAX_EMAIL_ATTEMPTS
            || (int) ($counts['ip_count'] ?? 0) >= self::MAX_IP_ATTEMPTS;
    }

    public function record(string $email, string $ip, bool $successful): void
    {
        $key = $this->applicationKey();
        $query = Database::connection()->prepare(
            'INSERT INTO login_attempts (email_fingerprint, ip_fingerprint, attempted_at, was_successful)
             VALUES (:email_hash, :ip_hash, UTC_TIMESTAMP(), :successful)'
        );
        $query->execute([
            'email_hash' => hash_hmac('sha256', strtolower(trim($email)), $key),
            'ip_hash' => hash_hmac('sha256', $ip, $key),
            'successful' => $successful ? 1 : 0,
        ]);
    }

    public function cleanup(): void
    {
        Database::connection()->exec(
            'DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)'
        );
    }
}
