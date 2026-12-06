<?php
declare(strict_types=1);

namespace Procura\Audit;

use JsonException;
use Procura\Core\Database;
use Procura\Core\CodedRuntimeException;
use RuntimeException;

/**
 * Writes append-only business events to the organization-scoped audit log.
 *
 * Call this service from the same database transaction as the business change
 * whenever the operation must be audited atomically.
 */
final class AuditLogger
{
    /**
     * Record one change without storing credentials or other secret material.
     *
     * Callers are responsible for sanitizing before/after snapshots and for
     * excluding passwords, tokens, payment credentials and other secrets.
     *
     * @throws JsonException When a supplied snapshot cannot be encoded.
     * @throws RuntimeException When the event cannot be written.
     */
    public static function record(
        string $organizationId,
        ?string $actorMembershipId,
        string $action,
        string $entityType,
        ?string $entityId = null,
        ?array $before = null,
        ?array $after = null
    ): void {
        if (trim($organizationId) === '' || trim($action) === '' || trim($entityType) === '') {
            throw new CodedRuntimeException('common.error.generic', 'Audit event is missing a required identifier.');
        }

        if (strlen($action) > 100 || strlen($entityType) > 100) {
            throw new CodedRuntimeException('common.error.generic', 'Audit event action or entity type is too long.');
        }

        $beforeJson = self::encodeSnapshot($before);
        $afterJson = self::encodeSnapshot($after);

        $statement = Database::connection()->prepare(
            'INSERT INTO audit_logs (
                id, organization_id, actor_membership_id, action, entity_type,
                entity_id, before_data, after_data, ip_address, user_agent, created_at
             ) VALUES (
                :id, :organization_id, :actor_membership_id, :action, :entity_type,
                :entity_id, :before_data, :after_data, :ip_address, :user_agent, NOW()
             )'
        );

        $statement->execute([
            'id' => self::uuid(),
            'organization_id' => $organizationId,
            'actor_membership_id' => $actorMembershipId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_data' => $beforeJson,
            'after_data' => $afterJson,
            'ip_address' => self::requestValue('REMOTE_ADDR', 45),
            'user_agent' => self::requestValue('HTTP_USER_AGENT', 500),
        ]);
    }

    /**
     * Keep audit snapshots valid JSON and preserve Unicode business data.
     */
    private static function encodeSnapshot(?array $snapshot): ?string
    {
        if ($snapshot === null) {
            return null;
        }

        return json_encode(
            $snapshot,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Request metadata is optional and is truncated to the schema limits.
     */
    private static function requestValue(string $key, int $maxLength): ?string
    {
        $value = $_SERVER[$key] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, $maxLength);
    }

    /**
     * Generate an RFC 4122 version 4 UUID without an external dependency.
     */
    private static function uuid(): string
    {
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
    }
}
