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
 * Organization-scoped catalog read/write operations.
 *
 * All tenant-owned queries are constrained by the authenticated organization
 * context supplied by the caller. Permission checks are repeated here rather
 * than delegated to the presentation layer.
 */
final class CatalogService
{
    public function listUnits(): array
    {
        return Database::connection()->query(
            'SELECT id, code, name, symbol FROM units_of_measure ORDER BY name ASC'
        )->fetchAll();
    }

    public function listCategories(string $membershipId, string $organizationId): array
    {
        $this->authorize($membershipId, $organizationId, 'catalog.view');

        $query = Database::connection()->prepare(
            'SELECT id, name, parent_id, is_active, created_at
             FROM product_categories
             WHERE organization_id = :organization_id
             ORDER BY name ASC'
        );
        $query->execute(['organization_id' => $organizationId]);

        return $query->fetchAll();
    }

    public function createCategory(
        string $membershipId,
        string $organizationId,
        string $name,
        ?string $parentId = null
    ): string {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $name = trim($name);
        if ($name === '' || self::characterLength($name) > 120) {
            throw new CodedInvalidArgumentException('catalog.error.category_name_length', 'Category name must contain 1 to 120 characters.');
        }

        $id = self::uuid();
        $db = Database::connection();
        $db->beginTransaction();

        try {
            if ($parentId !== null) {
                $parent = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :parent_id AND organization_id = :organization_id AND is_active = 1'
                );
                $parent->execute(['parent_id' => $parentId, 'organization_id' => $organizationId]);
                if ($parent->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('catalog.error.parent_inactive', 'Parent category is not active in this organization.');
                }
            }

            $insert = $db->prepare(
                'INSERT INTO product_categories (id, organization_id, name, parent_id, is_active, created_at)
                 VALUES (:id, :organization_id, :name, :parent_id, 1, UTC_TIMESTAMP())'
            );
            $insert->execute([
                'id' => $id,
                'organization_id' => $organizationId,
                'name' => $name,
                'parent_id' => $parentId,
            ]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'catalog.category.created',
                'product_category',
                $id,
                null,
                ['name' => $name, 'parent_id' => $parentId]
            );
            $db->commit();

            return $id;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateCategory(
        string $membershipId,
        string $organizationId,
        string $categoryId,
        string $name,
        ?string $parentId = null
    ): void {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $name = trim($name);
        if ($name === '' || self::characterLength($name) > 120) {
            throw new CodedInvalidArgumentException('catalog.error.category_name_length', 'Category name must contain 1 to 120 characters.');
        }
        if ($parentId === $categoryId) {
            throw new CodedInvalidArgumentException('catalog.error.category_self_parent', 'A category cannot be its own parent.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, name, parent_id, is_active FROM product_categories
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before || (int) $before['is_active'] !== 1) {
                throw new CodedInvalidArgumentException('catalog.error.category_not_found', 'Active category not found in this organization.');
            }

            if ($parentId !== null) {
                $parent = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
                );
                $parent->execute(['id' => $parentId, 'organization_id' => $organizationId]);
                if ($parent->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('catalog.error.parent_inactive', 'Parent category is not active in this organization.');
                }
                $descendants = $db->prepare(
                    'WITH RECURSIVE descendants AS (
                       SELECT id FROM product_categories
                       WHERE parent_id = :root_id AND organization_id = :root_org
                       UNION ALL
                       SELECT child.id FROM product_categories child
                       INNER JOIN descendants d ON child.parent_id = d.id
                       WHERE child.organization_id = :child_org
                     ) SELECT 1 FROM descendants WHERE id = :candidate_id LIMIT 1'
                );
                $descendants->execute([
                    'root_id' => $categoryId,
                    'root_org' => $organizationId,
                    'child_org' => $organizationId,
                    'candidate_id' => $parentId,
                ]);
                if ($descendants->fetchColumn() !== false) {
                    throw new CodedInvalidArgumentException('catalog.error.category_cycle', 'A category cannot be moved beneath one of its descendants.');
                }
            }

            $after = ['name' => $name, 'parent_id' => $parentId];
            $update = $db->prepare(
                'UPDATE product_categories SET name = :name, parent_id = :parent_id
                 WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute($after + ['id' => $categoryId, 'organization_id' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.category.updated',
                'product_category', $categoryId, $before, $after
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function deactivateCategory(
        string $membershipId,
        string $organizationId,
        string $categoryId
    ): void {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, name, is_active FROM product_categories
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
            $category = $find->fetch();
            if (!$category) {
                throw new CodedInvalidArgumentException('catalog.error.category_not_found', 'Category not found in this organization.');
            }
            if ((int) $category['is_active'] === 0) {
                $db->commit();
                return;
            }

            $children = $db->prepare(
                'SELECT COUNT(*) FROM product_categories
                 WHERE parent_id = :id AND organization_id = :organization_id AND is_active = 1'
            );
            $children->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
            if ((int) $children->fetchColumn() > 0) {
                throw new CodedInvalidArgumentException('catalog.error.category_has_children', 'Move or deactivate active subcategories first.');
            }

            $products = $db->prepare(
                'SELECT COUNT(*) FROM products
                 WHERE category_id = :id AND organization_id = :organization_id AND is_active = 1'
            );
            $products->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
            if ((int) $products->fetchColumn() > 0) {
                throw new CodedInvalidArgumentException('catalog.error.category_has_products', 'Move active products to another category before deactivation.');
            }

            $db->prepare(
                'UPDATE product_categories SET is_active = 0
                 WHERE id = :id AND organization_id = :organization_id'
            )->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.category.deactivated',
                'product_category', $categoryId,
                ['name' => $category['name'], 'is_active' => 1],
                ['name' => $category['name'], 'is_active' => 0]
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function listProducts(string $membershipId, string $organizationId, bool $activeOnly = true): array
    {
        $this->authorize($membershipId, $organizationId, 'catalog.view');

        $sql = 'SELECT p.id, p.sku, p.name, p.description, p.barcode, p.image_path, p.external_url, p.is_active,
                       p.category_id, c.name AS category_name,
                       p.base_unit_id, u.code AS unit_code, u.name AS unit_name, u.symbol AS unit_symbol
                FROM products p
                LEFT JOIN product_categories c
                  ON c.id = p.category_id AND c.organization_id = p.organization_id
                INNER JOIN units_of_measure u ON u.id = p.base_unit_id
                WHERE p.organization_id = :organization_id';
        if ($activeOnly) {
            $sql .= ' AND p.is_active = 1';
        }
        $sql .= ' ORDER BY p.name ASC';

        $query = Database::connection()->prepare($sql);
        $query->execute(['organization_id' => $organizationId]);

        return $query->fetchAll();
    }

    public function createProduct(
        string $membershipId,
        string $organizationId,
        string $name,
        string $unitId,
        ?string $categoryId = null,
        ?string $sku = null,
        ?string $description = null,
        ?string $barcode = null
    ): string {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');

        $name = trim($name);
        $sku = self::nullableTrim($sku);
        $description = self::nullableTrim($description);
        $barcode = self::nullableTrim($barcode);

        if ($name === '' || self::characterLength($name) > 190) {
            throw new CodedInvalidArgumentException('catalog.error.product_name_length', 'Product name must contain 1 to 190 characters.');
        }
        if ($sku !== null && self::characterLength($sku) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.sku_length', 'SKU must not exceed 80 characters.');
        }
        if ($barcode !== null && self::characterLength($barcode) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.barcode_length', 'Barcode must not exceed 80 characters.');
        }

        $id = self::uuid();
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :unit_id');
            $unit->execute(['unit_id' => $unitId]);
            if ($unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('catalog.error.unit_unknown', 'Unknown unit of measure.');
            }

            if ($categoryId !== null) {
                $category = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :category_id AND organization_id = :organization_id AND is_active = 1'
                );
                $category->execute([
                    'category_id' => $categoryId,
                    'organization_id' => $organizationId,
                ]);
                if ($category->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('catalog.error.category_inactive', 'Category is not active in this organization.');
                }
            }

            $insert = $db->prepare(
                'INSERT INTO products (
                    id, organization_id, category_id, base_unit_id, sku, name,
                    description, barcode, is_active, created_at, updated_at
                 ) VALUES (
                    :id, :organization_id, :category_id, :base_unit_id, :sku, :name,
                    :description, :barcode, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $insert->execute([
                'id' => $id,
                'organization_id' => $organizationId,
                'category_id' => $categoryId,
                'base_unit_id' => $unitId,
                'sku' => $sku,
                'name' => $name,
                'description' => $description,
                'barcode' => $barcode,
            ]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'catalog.product.created',
                'product',
                $id,
                null,
                [
                    'sku' => $sku,
                    'name' => $name,
                    'category_id' => $categoryId,
                    'base_unit_id' => $unitId,
                    'barcode' => $barcode,
                ]
            );
            $db->commit();

            return $id;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateProduct(
        string $membershipId,
        string $organizationId,
        string $productId,
        string $name,
        string $unitId,
        ?string $categoryId = null,
        ?string $sku = null,
        ?string $description = null,
        ?string $barcode = null
    ): void {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');

        $name = trim($name);
        $sku = self::nullableTrim($sku);
        $description = self::nullableTrim($description);
        $barcode = self::nullableTrim($barcode);
        if ($name === '' || self::characterLength($name) > 190) {
            throw new CodedInvalidArgumentException('catalog.error.product_name_length', 'Product name must contain 1 to 190 characters.');
        }
        if ($sku !== null && self::characterLength($sku) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.sku_length', 'SKU must not exceed 80 characters.');
        }
        if ($barcode !== null && self::characterLength($barcode) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.barcode_length', 'Barcode must not exceed 80 characters.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, name, category_id, base_unit_id, sku, description, barcode, is_active
                 FROM products WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $productId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before || (int) $before['is_active'] !== 1) {
                throw new CodedInvalidArgumentException('catalog.error.product_not_found', 'Active product not found in this organization.');
            }

            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
            $unit->execute(['id' => $unitId]);
            if ($unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('catalog.error.unit_unknown', 'Unknown unit of measure.');
            }
            if ($categoryId !== null) {
                $category = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
                );
                $category->execute(['id' => $categoryId, 'organization_id' => $organizationId]);
                if ($category->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('catalog.error.category_inactive', 'Category is not active in this organization.');
                }
            }

            // A base-unit change would reinterpret historical requisition and PO quantities.
            if ($before['base_unit_id'] !== $unitId) {
                $usage = $db->prepare(
                    'SELECT
                       EXISTS(SELECT 1 FROM requisition_items
                              WHERE product_id = :requisition_product_id
                                AND organization_id = :requisition_organization_id)
                       OR EXISTS(SELECT 1 FROM purchase_order_items
                                 WHERE product_id = :order_product_id
                                   AND organization_id = :order_organization_id)'
                );
                $usage->execute([
                    'requisition_product_id' => $productId,
                    'requisition_organization_id' => $organizationId,
                    'order_product_id' => $productId,
                    'order_organization_id' => $organizationId,
                ]);
                if ((int) $usage->fetchColumn() === 1) {
                    throw new CodedInvalidArgumentException(
                        'products.error.base_unit_locked',
                        'Base unit cannot be changed after the product has been used in a requisition or purchase order.'
                    );
                }
            }

            $after = [
                'name' => $name,
                'category_id' => $categoryId,
                'base_unit_id' => $unitId,
                'sku' => $sku,
                'description' => $description,
                'barcode' => $barcode,
            ];
            $update = $db->prepare(
                'UPDATE products SET name = :name, category_id = :category_id,
                 base_unit_id = :base_unit_id, sku = :sku, description = :description,
                 barcode = :barcode, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute($after + ['id' => $productId, 'organization_id' => $organizationId]);

            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.product.updated',
                'product', $productId, $before, $after
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Replaces a product without rewriting historical requisitions or orders.
     * The replacement receives a new immutable ID and a new SKU; supplier
     * mappings are deliberately not copied because pack sizes/terms need review.
     */
    public function replaceProduct(
        string $membershipId,
        string $organizationId,
        string $oldProductId,
        string $newName,
        string $newUnitId,
        string $reason,
        ?string $newCategoryId = null,
        ?string $newSku = null,
        ?string $newDescription = null,
        ?string $newBarcode = null
    ): string {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');

        $newName = trim($newName);
        $reason = trim($reason);
        $newSku = self::nullableTrim($newSku);
        $newDescription = self::nullableTrim($newDescription);
        $newBarcode = self::nullableTrim($newBarcode);
        if ($newName === '' || self::characterLength($newName) > 190) {
            throw new CodedInvalidArgumentException('catalog.error.replacement_name_length', 'Replacement product name must contain 1 to 190 characters.');
        }
        if ($reason === '' || self::characterLength($reason) > 500) {
            throw new CodedInvalidArgumentException('catalog.error.replacement_reason', 'A replacement reason of 1 to 500 characters is required.');
        }
        if ($newSku !== null && self::characterLength($newSku) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.sku_length', 'SKU must not exceed 80 characters.');
        }
        if ($newBarcode !== null && self::characterLength($newBarcode) > 80) {
            throw new CodedInvalidArgumentException('catalog.error.barcode_length', 'Barcode must not exceed 80 characters.');
        }

        $db = Database::connection();
        $newProductId = self::uuid();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, sku, name, description, barcode, category_id, base_unit_id, is_active
                 FROM products WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $oldProductId, 'organization_id' => $organizationId]);
            $old = $find->fetch();
            if (!$old || (int) $old['is_active'] !== 1) {
                throw new CodedInvalidArgumentException('catalog.error.source_product_not_found', 'Active source product not found in this organization.');
            }

            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
            $unit->execute(['id' => $newUnitId]);
            if ($unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('catalog.error.replacement_unit_unknown', 'Unknown replacement unit of measure.');
            }
            if ($newCategoryId !== null) {
                $category = $db->prepare(
                    'SELECT id FROM product_categories
                     WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
                );
                $category->execute(['id' => $newCategoryId, 'organization_id' => $organizationId]);
                if ($category->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('catalog.error.replacement_category_inactive', 'Replacement category is not active in this organization.');
                }
            }

            $insert = $db->prepare(
                'INSERT INTO products (
                    id, organization_id, category_id, base_unit_id, sku, name,
                    description, barcode, is_active, created_at, updated_at
                 ) VALUES (
                    :id, :organization_id, :category_id, :base_unit_id, :sku, :name,
                    :description, :barcode, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $insert->execute([
                'id' => $newProductId,
                'organization_id' => $organizationId,
                'category_id' => $newCategoryId,
                'base_unit_id' => $newUnitId,
                'sku' => $newSku,
                'name' => $newName,
                'description' => $newDescription,
                'barcode' => $newBarcode,
            ]);

            $db->prepare(
                'UPDATE products SET is_active = 0, replaced_by_product_id = :replacement_id,
                 updated_at = UTC_TIMESTAMP()
                 WHERE id = :old_id AND organization_id = :organization_id'
            )->execute([
                'replacement_id' => $newProductId,
                'old_id' => $oldProductId,
                'organization_id' => $organizationId,
            ]);
            $db->prepare(
                'UPDATE product_suppliers
                 SET is_active = 0, is_preferred = 0, updated_at = UTC_TIMESTAMP()
                 WHERE product_id = :product_id AND organization_id = :organization_id'
            )->execute(['product_id' => $oldProductId, 'organization_id' => $organizationId]);

            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.product.replaced',
                'product', $oldProductId,
                ['product' => $old, 'is_active' => 1],
                ['replacement_product_id' => $newProductId, 'reason' => $reason]
            );
            AuditLogger::record(
                $organizationId, $membershipId, 'catalog.product.created_as_replacement',
                'product', $newProductId,
                null,
                [
                    'replaces_product_id' => $oldProductId,
                    'sku' => $newSku,
                    'name' => $newName,
                    'category_id' => $newCategoryId,
                    'base_unit_id' => $newUnitId,
                    'barcode' => $newBarcode,
                    'reason' => $reason,
                ]
            );
            $db->commit();
            return $newProductId;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function deactivateProduct(string $membershipId, string $organizationId, string $productId): void
    {
        $this->authorize($membershipId, $organizationId, 'catalog.manage');
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $find = $db->prepare(
                'SELECT id, name, is_active FROM products
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $productId, 'organization_id' => $organizationId]);
            $product = $find->fetch();
            if (!$product) {
                throw new CodedInvalidArgumentException('catalog.error.product_not_found', 'Product not found in this organization.');
            }
            if ((int) $product['is_active'] === 0) {
                $db->commit();
                return;
            }

            $update = $db->prepare(
                'UPDATE products SET is_active = 0, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute(['id' => $productId, 'organization_id' => $organizationId]);

            $db->prepare(
                'UPDATE product_suppliers
                 SET is_active = 0, is_preferred = 0, updated_at = UTC_TIMESTAMP()
                 WHERE product_id = :product_id AND organization_id = :organization_id'
            )->execute(['product_id' => $productId, 'organization_id' => $organizationId]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'catalog.product.deactivated',
                'product',
                $productId,
                ['name' => $product['name'], 'is_active' => 1],
                ['name' => $product['name'], 'is_active' => 0]
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private function authorize(string $membershipId, string $organizationId, string $permission): void
    {
        if (!Authorization::allows($membershipId, $organizationId, $permission)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to access this catalog operation.');
        }
    }

    private static function characterLength(string $value): int
    {
        $matched = preg_match_all('/./us', $value, $characters);
        if ($matched === false) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Text must be valid UTF-8.');
        }
        return $matched;
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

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
