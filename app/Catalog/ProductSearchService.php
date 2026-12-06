<?php
declare(strict_types=1);

namespace Procura\Catalog;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;

/**
 * Tenant-scoped product search and organization-maintained search aliases.
 *
 * Search intentionally has no external/AI dependency. Canonical product data
 * is normalized in PHP so the same rules work on MariaDB and PostgreSQL.
 */
final class ProductSearchService
{
    /** Return a small organization-scoped result set for requisition autocomplete. */
    public function suggestForRequisition(string $membershipId, string $organizationId, string $query): array
    {
        if (!Authorization::allows($membershipId, $organizationId, 'requisition.create')) {
            throw new CodedRuntimeException('common.error.forbidden', 'Nemate dozvolu za izbor proizvoda u trebovanju.');
        }
        $query = trim($query);
        $length = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
        if ($length < 2 || $length > 100) {
            return [];
        }
        $db = Database::connection();
        $statement = $db->prepare(
            'SELECT p.id, p.sku, p.name, p.base_unit_id,
                    u.symbol AS unit_symbol, u.name AS unit_name
             FROM products p
             INNER JOIN units_of_measure u ON u.id = p.base_unit_id
             WHERE p.organization_id = :organization_id AND p.is_active = 1
               AND (p.name LIKE :contains_name ESCAPE \'!\'
                    OR COALESCE(p.sku, \'\') LIKE :contains_sku ESCAPE \'!\'
                    OR COALESCE(p.barcode, \'\') LIKE :contains_barcode ESCAPE \'!\'
                    OR (:normalized_query <> \'\' AND EXISTS (SELECT 1 FROM product_search_aliases a
                               WHERE a.organization_id = p.organization_id
                                 AND a.product_id = p.id
                                 AND a.normalized_alias LIKE :contains_alias ESCAPE \'!\')))
             ORDER BY CASE WHEN p.name LIKE :prefix ESCAPE \'!\' THEN 0 ELSE 1 END,
                      p.name ASC
             LIMIT 15'
        );
        $escapeLike = static fn (string $value): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $normalized = self::normalize($query);
        $contains = '%' . $escapeLike($query) . '%';
        $statement->execute([
            'organization_id' => $organizationId,
            'contains_name' => $contains,
            'contains_sku' => $contains,
            'contains_barcode' => $contains,
            'normalized_query' => $normalized,
            'contains_alias' => '%' . $escapeLike($normalized) . '%',
            'prefix' => $escapeLike($query) . '%',
        ]);
        return $statement->fetchAll();
    }

    public static function normalize(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (function_exists('mb_strtolower')) {
            $value = mb_strtolower($value, 'UTF-8');
        } else {
            $value = strtolower($value);
        }

        $cyrillic = [
            'џ' => 'dz', 'љ' => 'lj', 'њ' => 'nj',
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'ђ' => 'dj', 'е' => 'e', 'ж' => 'z', 'з' => 'z', 'и' => 'i',
            'ј' => 'j', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
            'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'ћ' => 'c', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c',
            'ч' => 'c', 'ш' => 's',
        ];
        $value = strtr($value, $cyrillic);

        if (function_exists('iconv')) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($ascii !== false) {
                $value = $ascii;
            }
        }

        $value = preg_replace('/[^a-z0-9]+/i', ' ', $value) ?? '';
        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * Filters rows already scoped to the authenticated organization.
     * Rows may use either catalog keys (id/name) or procurement keys
     * (product_id/product_name).
     */
    public function filterRows(string $organizationId, array $rows, string $query): array
    {
        $needle = self::normalize($query);
        if ($needle === '') {
            return $rows;
        }

        $aliasesByProduct = $this->aliasesForOrganization($organizationId);
        $tokens = preg_split('/\s+/', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $matches = [];
        foreach ($rows as $row) {
            $productId = (string) ($row['id'] ?? $row['product_id'] ?? '');
            $fields = [
                (string) ($row['name'] ?? $row['product_name'] ?? ''),
                (string) ($row['sku'] ?? ''),
                (string) ($row['barcode'] ?? ''),
                (string) ($row['category_name'] ?? ''),
                (string) ($row['location_name'] ?? ''),
                (string) ($row['request_number'] ?? ''),
                (string) ($row['selected_supplier_name'] ?? ''),
            ];
            foreach ($aliasesByProduct[$productId] ?? [] as $alias) {
                $fields[] = $alias;
            }

            $normalizedFields = array_map([self::class, 'normalize'], $fields);
            $allTokensMatch = true;
            foreach ($tokens as $token) {
                $tokenMatch = false;
                foreach ($normalizedFields as $field) {
                    if ($field !== '' && str_contains($field, $token)) {
                        $tokenMatch = true;
                        break;
                    }
                }
                if (!$tokenMatch) {
                    $allTokensMatch = false;
                    break;
                }
            }
            if ($allTokensMatch) {
                $matches[] = $row;
            }
        }

        return $matches;
    }

    public function listAliases(string $membershipId, string $organizationId, string $productId): array
    {
        $this->authorize($membershipId, $organizationId, 'catalog.view');
        $query = Database::connection()->prepare(
            'SELECT id, product_id, alias, created_at
             FROM product_search_aliases
             WHERE organization_id = :organization_id AND product_id = :product_id
             ORDER BY alias ASC'
        );
        $query->execute(['organization_id' => $organizationId, 'product_id' => $productId]);
        return $query->fetchAll();
    }

    public function addAlias(
        string $membershipId,
        string $organizationId,
        string $productId,
        string $alias
    ): string {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $alias = trim($alias);
        $normalized = self::normalize($alias);
        if ($alias === '' || self::length($alias) > 190 || $normalized === '') {
            throw new CodedInvalidArgumentException('catalog.error.alias_length', 'Alias must contain 1 to 190 searchable characters.');
        }

        $db = Database::connection();
        $product = $db->prepare(
            'SELECT id FROM products WHERE id = :product_id AND organization_id = :organization_id'
        );
        $product->execute(['product_id' => $productId, 'organization_id' => $organizationId]);
        if ($product->fetchColumn() === false) {
            throw new CodedInvalidArgumentException('catalog.error.product_not_found', 'Product not found in this organization.');
        }

        $id = self::uuid();
        try {
            $insert = $db->prepare(
                'INSERT INTO product_search_aliases
                    (id, organization_id, product_id, alias, normalized_alias, created_by_membership_id, created_at)
                 VALUES (:id, :organization_id, :product_id, :alias, :normalized_alias, :membership_id, UTC_TIMESTAMP())'
            );
            $insert->execute([
                'id' => $id,
                'organization_id' => $organizationId,
                'product_id' => $productId,
                'alias' => $alias,
                'normalized_alias' => $normalized,
                'membership_id' => $membershipId,
            ]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new CodedInvalidArgumentException('catalog.error.alias_duplicate', 'This search alias already exists for the product.');
            }
            throw $exception;
        }

        AuditLogger::record(
            $organizationId, $membershipId, 'catalog.product_alias.created',
            'product_search_alias', $id, null,
            ['product_id' => $productId, 'alias' => $alias, 'normalized_alias' => $normalized]
        );
        return $id;
    }

    public function deleteAlias(string $membershipId, string $organizationId, string $aliasId): void
    {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $db = Database::connection();
        $find = $db->prepare(
            'SELECT id, product_id, alias, normalized_alias
             FROM product_search_aliases
             WHERE id = :id AND organization_id = :organization_id'
        );
        $find->execute(['id' => $aliasId, 'organization_id' => $organizationId]);
        $alias = $find->fetch();
        if (!$alias) {
            throw new CodedInvalidArgumentException('catalog.error.alias_not_found', 'Search alias not found in this organization.');
        }

        $delete = $db->prepare(
            'DELETE FROM product_search_aliases WHERE id = :id AND organization_id = :organization_id'
        );
        $delete->execute(['id' => $aliasId, 'organization_id' => $organizationId]);
        AuditLogger::record(
            $organizationId, $membershipId, 'catalog.product_alias.deleted',
            'product_search_alias', $aliasId, $alias, null
        );
    }

    private function aliasesForOrganization(string $organizationId): array
    {
        $query = Database::connection()->prepare(
            'SELECT product_id, alias, normalized_alias
             FROM product_search_aliases
             WHERE organization_id = :organization_id'
        );
        $query->execute(['organization_id' => $organizationId]);
        $aliases = [];
        foreach ($query->fetchAll() as $row) {
            $aliases[(string) $row['product_id']][] = (string) $row['normalized_alias'];
        }
        return $aliases;
    }

    private function authorize(string $membershipId, string $organizationId, string $permission): void
    {
        if (!Authorization::allows($membershipId, $organizationId, $permission)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to access product search aliases.');
        }
    }

    private static function length(string $value): int
    {
        $length = preg_match_all('/./us', $value, $matches);
        if ($length === false) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Text must be valid UTF-8.');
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

