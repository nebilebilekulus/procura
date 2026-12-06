<?php
declare(strict_types=1);

namespace Procura\Suppliers;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;

/**
 * Tenant-scoped supplier directory and product-supplier mappings.
 */
final class SupplierService
{
    public function listSuppliers(string $membershipId, string $organizationId, bool $activeOnly = true): array
    {
        $this->authorize($membershipId, $organizationId, 'supplier.view');

        $sql = 'SELECT id, code, pib, registration_number, jbkjs, vat_registered,
                       is_customer, is_supplier, name, contact_name, email, phone, address,
                       payment_terms, currency, is_active
                FROM suppliers
                WHERE organization_id = :organization_id';
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY name ASC';

        $query = Database::connection()->prepare($sql);
        $query->execute(['organization_id' => $organizationId]);

        return $query->fetchAll();
    }

    public function createSupplier(
        string $membershipId,
        string $organizationId,
        string $name,
        ?string $code = null,
        ?string $contactName = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $address = null,
        string $currency = 'RSD'
    ): string {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');

        $name = trim($name);
        $code = self::nullableTrim($code);
        $contactName = self::nullableTrim($contactName);
        $email = self::nullableTrim($email);
        $phone = self::nullableTrim($phone);
        $address = self::nullableTrim($address);
        $currency = strtoupper(trim($currency));

        if ($name === '' || self::length($name) > 190) {
            throw new CodedInvalidArgumentException('supplier.error.name_length', 'Supplier name must contain 1 to 190 characters.');
        }
        if ($code !== null && self::length($code) > 60) {
            throw new CodedInvalidArgumentException('supplier.error.code_length', 'Supplier code must not exceed 60 characters.');
        }
        if ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190)) {
            throw new CodedInvalidArgumentException('supplier.error.email_invalid', 'Supplier email address is invalid.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new CodedInvalidArgumentException('supplier.error.currency_invalid', 'Currency must be a three-letter ISO code.');
        }

        $id = self::uuid();
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $insert = $db->prepare(
                'INSERT INTO suppliers (
                    id, organization_id, code, name, contact_name, email, phone,
                    address, currency, is_active, created_at, updated_at
                 ) VALUES (
                    :id, :organization_id, :code, :name, :contact_name, :email, :phone,
                    :address, :currency, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $insert->execute([
                'id' => $id,
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'contact_name' => $contactName,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'currency' => $currency,
            ]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'supplier.created',
                'supplier',
                $id,
                null,
                ['code' => $code, 'name' => $name, 'currency' => $currency]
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

    public function listProductMappings(
        string $membershipId,
        string $organizationId,
        ?string $productId = null
    ): array {
        $this->authorize($membershipId, $organizationId, 'supplier.view');

        $sql = 'SELECT ps.id, ps.product_id, p.name AS product_name,
                       ps.supplier_id, s.name AS supplier_name, ps.supplier_sku,
                       ps.order_unit_id, u.name AS order_unit_name, u.symbol AS order_unit_symbol,
                       ps.units_per_order_unit, ps.supplier_product_name,
                       ps.is_preferred, ps.is_active
                FROM product_suppliers ps
                INNER JOIN products p
                  ON p.id = ps.product_id AND p.organization_id = ps.organization_id
                INNER JOIN suppliers s
                  ON s.id = ps.supplier_id AND s.organization_id = ps.organization_id
                INNER JOIN units_of_measure u ON u.id = ps.order_unit_id
                WHERE ps.organization_id = :organization_id';
        $params = ['organization_id' => $organizationId];
        if ($productId !== null) {
            $sql .= ' AND ps.product_id = :product_id';
            $params['product_id'] = $productId;
        }
        $sql .= ' ORDER BY p.name ASC, s.name ASC';

        $query = Database::connection()->prepare($sql);
        $query->execute($params);

        return $query->fetchAll();
    }

    public function mapProductToSupplier(
        string $membershipId,
        string $organizationId,
        string $productId,
        string $supplierId,
        string $orderUnitId,
        string $unitsPerOrderUnit = '1',
        ?string $supplierSku = null,
        ?string $supplierProductName = null,
        bool $preferred = false
    ): string {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');

        $factor = trim($unitsPerOrderUnit);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/', $factor) || (float) $factor <= 0) {
            throw new CodedInvalidArgumentException('supplier.error.units_per_order', 'Units per order unit must be a positive decimal with up to six places.');
        }
        $supplierSku = self::nullableTrim($supplierSku);
        $supplierProductName = self::nullableTrim($supplierProductName);
        if ($supplierSku !== null && self::length($supplierSku) > 100) {
            throw new CodedInvalidArgumentException('supplier.error.sku_length', 'Supplier SKU must not exceed 100 characters.');
        }
        if ($supplierProductName !== null && self::length($supplierProductName) > 190) {
            throw new CodedInvalidArgumentException('supplier.error.product_name_length', 'Supplier product name must not exceed 190 characters.');
        }

        $id = self::uuid();
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $product = $db->prepare(
                'SELECT id FROM products WHERE id = :id AND organization_id = :organization_id AND is_active = 1 FOR UPDATE'
            );
            $product->execute(['id' => $productId, 'organization_id' => $organizationId]);
            if ($product->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('common.error.product_inactive', 'Product is not active in this organization.');
            }

            $supplier = $db->prepare(
                'SELECT id FROM suppliers WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
            );
            $supplier->execute(['id' => $supplierId, 'organization_id' => $organizationId]);
            if ($supplier->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('purchase_order.error.supplier_inactive', 'Supplier is not active in this organization.');
            }

            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
            $unit->execute(['id' => $orderUnitId]);
            if ($unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('supplier.error.order_unit_unknown', 'Unknown order unit of measure.');
            }

            $existingMapping = $db->prepare(
                'SELECT id, is_active FROM product_suppliers
                 WHERE organization_id = :organization_id
                   AND product_id = :product_id
                   AND supplier_id = :supplier_id
                 FOR UPDATE'
            );
            $existingMapping->execute([
                'organization_id' => $organizationId,
                'product_id' => $productId,
                'supplier_id' => $supplierId,
            ]);
            $existingMappingRow = $existingMapping->fetch(\PDO::FETCH_ASSOC);
            if ($existingMappingRow && (int) $existingMappingRow['is_active'] === 1) {
                throw new CodedInvalidArgumentException('supplier.error.mapping_duplicate', 'Ovaj dobavljač je već povezan sa izabranim proizvodom. Izmenite postojeću vezu u listi ispod.');
            }

            if ($preferred) {
                $existingPreferred = $db->prepare(
                    'SELECT id FROM product_suppliers
                     WHERE organization_id = :organization_id
                       AND product_id = :product_id
                       AND is_preferred = 1
                       AND is_active = 1
                     FOR UPDATE'
                );
                $existingPreferred->execute([
                    'organization_id' => $organizationId,
                    'product_id' => $productId,
                ]);
                $previousPreferredIds = $existingPreferred->fetchAll(\PDO::FETCH_COLUMN);

                $clearPreferred = $db->prepare(
                    'UPDATE product_suppliers
                     SET is_preferred = 0, updated_at = UTC_TIMESTAMP()
                     WHERE organization_id = :organization_id
                       AND product_id = :product_id
                       AND is_preferred = 1
                       AND is_active = 1'
                );
                $clearPreferred->execute([
                    'organization_id' => $organizationId,
                    'product_id' => $productId,
                ]);
                if ($previousPreferredIds !== []) {
                    AuditLogger::record(
                        $organizationId,
                        $membershipId,
                        'supplier.product_mapping.preference_changed',
                        'product',
                        $productId,
                        ['preferred_mapping_ids' => $previousPreferredIds],
                        ['preferred_mapping_ids' => []]
                    );
                }
            }

            if ($existingMappingRow) {
                $reactivate = $db->prepare(
                    'UPDATE product_suppliers
                     SET supplier_sku = :supplier_sku,
                         order_unit_id = :order_unit_id,
                         units_per_order_unit = :units_per_order_unit,
                         supplier_product_name = :supplier_product_name,
                         is_preferred = :is_preferred,
                         is_active = 1,
                         updated_at = UTC_TIMESTAMP()
                     WHERE id = :id AND organization_id = :organization_id'
                );
                $reactivate->execute([
                    'supplier_sku' => $supplierSku,
                    'order_unit_id' => $orderUnitId,
                    'units_per_order_unit' => $factor,
                    'supplier_product_name' => $supplierProductName,
                    'is_preferred' => $preferred ? 1 : 0,
                    'id' => $existingMappingRow['id'],
                    'organization_id' => $organizationId,
                ]);
                $id = (string) $existingMappingRow['id'];
                AuditLogger::record(
                    $organizationId, $membershipId, 'supplier.product_mapping.reactivated',
                    'product_supplier', $id,
                    ['is_active' => 0],
                    ['product_id' => $productId, 'supplier_id' => $supplierId, 'is_active' => 1, 'is_preferred' => $preferred]
                );
                $db->commit();
                return $id;
            }

            $insert = $db->prepare(
                'INSERT INTO product_suppliers (
                    id, organization_id, product_id, supplier_id, supplier_sku,
                    order_unit_id, units_per_order_unit, supplier_product_name,
                    is_preferred, is_active, created_at, updated_at
                 ) VALUES (
                    :id, :organization_id, :product_id, :supplier_id, :supplier_sku,
                    :order_unit_id, :units_per_order_unit, :supplier_product_name,
                    :is_preferred, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )'
            );
            $insert->execute([
                'id' => $id,
                'organization_id' => $organizationId,
                'product_id' => $productId,
                'supplier_id' => $supplierId,
                'supplier_sku' => $supplierSku,
                'order_unit_id' => $orderUnitId,
                'units_per_order_unit' => $factor,
                'supplier_product_name' => $supplierProductName,
                'is_preferred' => $preferred ? 1 : 0,
            ]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'supplier.product_mapping.created',
                'product_supplier',
                $id,
                null,
                [
                    'product_id' => $productId,
                    'supplier_id' => $supplierId,
                    'order_unit_id' => $orderUnitId,
                    'units_per_order_unit' => $factor,
                    'is_preferred' => $preferred,
                ]
            );
            $db->commit();

            return $id;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof \PDOException
                && (string) $exception->getCode() === '23000'
                && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new CodedInvalidArgumentException(
                    'supplier.error.mapping_duplicate',
                    'Ovaj dobavljač je već povezan sa izabranim proizvodom. Izmenite postojeću vezu u listi ispod.',
                    $exception
                );
            }
            throw $exception;
        }
    }

    public function updateProductMapping(
        string $membershipId,
        string $organizationId,
        string $mappingId,
        string $orderUnitId,
        string $unitsPerOrderUnit,
        ?string $supplierSku = null,
        ?string $supplierProductName = null,
        bool $preferred = false
    ): void {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');
        $factor = trim($unitsPerOrderUnit);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\\.[0-9]{1,6})?$/', $factor) || (float) $factor <= 0) {
            throw new CodedInvalidArgumentException('supplier.error.units_per_order', 'Units per order unit must be a positive decimal with up to six places.');
        }
        $supplierSku = self::nullableTrim($supplierSku);
        $supplierProductName = self::nullableTrim($supplierProductName);
        if ($supplierSku !== null && self::length($supplierSku) > 100) {
            throw new CodedInvalidArgumentException('supplier.error.sku_length', 'Supplier SKU must not exceed 100 characters.');
        }
        if ($supplierProductName !== null && self::length($supplierProductName) > 190) {
            throw new CodedInvalidArgumentException('supplier.error.product_name_length', 'Supplier product name must not exceed 190 characters.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, product_id, supplier_id, supplier_sku, supplier_product_name,
                        order_unit_id, units_per_order_unit, is_preferred, is_active
                 FROM product_suppliers
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $mappingId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before) {
                throw new CodedInvalidArgumentException('supplier.error.mapping_not_found', 'Product-supplier mapping not found.');
            }
            $product = $db->prepare(
                'SELECT id FROM products WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
            );
            $product->execute(['id' => $before['product_id'], 'organization_id' => $organizationId]);
            $supplier = $db->prepare(
                'SELECT id FROM suppliers WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
            );
            $supplier->execute(['id' => $before['supplier_id'], 'organization_id' => $organizationId]);
            $unit = $db->prepare('SELECT id FROM units_of_measure WHERE id = :id');
            $unit->execute(['id' => $orderUnitId]);
            if ($product->fetchColumn() === false || $supplier->fetchColumn() === false || $unit->fetchColumn() === false) {
                throw new CodedInvalidArgumentException('supplier.error.mapping_reference_unavailable', 'Product, supplier or order unit is not available.');
            }

            if ($preferred) {
                $clear = $db->prepare(
                    'UPDATE product_suppliers SET is_preferred = 0, updated_at = UTC_TIMESTAMP()
                     WHERE organization_id = :organization_id AND product_id = :product_id
                       AND is_active = 1 AND is_preferred = 1 AND id <> :mapping_id'
                );
                $clear->execute([
                    'organization_id' => $organizationId,
                    'product_id' => $before['product_id'],
                    'mapping_id' => $mappingId,
                ]);
            }
            $after = [
                'supplier_sku' => $supplierSku,
                'supplier_product_name' => $supplierProductName,
                'order_unit_id' => $orderUnitId,
                'units_per_order_unit' => $factor,
                'is_preferred' => $preferred ? 1 : 0,
                'is_active' => 1,
            ];
            $update = $db->prepare(
                'UPDATE product_suppliers SET supplier_sku = :supplier_sku,
                 supplier_product_name = :supplier_product_name, order_unit_id = :order_unit_id,
                 units_per_order_unit = :units_per_order_unit, is_preferred = :is_preferred,
                 is_active = 1, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            );
            // is_active is part of the audit snapshot, but the SQL sets it
            // explicitly and therefore has no matching bound placeholder.
            $updateParams = $after;
            unset($updateParams['is_active']);
            $update->execute($updateParams + ['id' => $mappingId, 'organization_id' => $organizationId]);
            AuditLogger::record(
                $organizationId, $membershipId, 'supplier.product_mapping.updated',
                'product_supplier', $mappingId, $before, $after
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function deactivateProductMapping(
        string $membershipId,
        string $organizationId,
        string $mappingId
    ): void {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT id, product_id, supplier_id, is_active, is_preferred
                 FROM product_suppliers
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $mappingId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before) {
                throw new CodedInvalidArgumentException('supplier.error.mapping_not_found', 'Product-supplier mapping not found.');
            }
            if ((int) $before['is_active'] === 1) {
                $db->prepare(
                    'UPDATE product_suppliers SET is_active = 0, is_preferred = 0, updated_at = UTC_TIMESTAMP()
                     WHERE id = :id AND organization_id = :organization_id'
                )->execute(['id' => $mappingId, 'organization_id' => $organizationId]);
                AuditLogger::record(
                    $organizationId, $membershipId, 'supplier.product_mapping.deactivated',
                    'product_supplier', $mappingId, $before,
                    ['is_active' => 0, 'is_preferred' => 0]
                );
            }
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function updateSupplier(
        string $membershipId,
        string $organizationId,
        string $supplierId,
        string $name,
        ?string $code = null,
        ?string $contactName = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $address = null,
        ?string $paymentTerms = null,
        string $currency = 'RSD'
    ): void {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');

        $name = trim($name);
        $code = self::nullableTrim($code);
        $contactName = self::nullableTrim($contactName);
        $email = self::nullableTrim($email);
        $phone = self::nullableTrim($phone);
        $address = self::nullableTrim($address);
        $paymentTerms = self::nullableTrim($paymentTerms);
        $currency = strtoupper(trim($currency));

        if ($name === '' || self::length($name) > 190) {
            throw new CodedInvalidArgumentException('supplier.error.name_length', 'Supplier name must contain 1 to 190 characters.');
        }
        if ($code !== null && self::length($code) > 60) {
            throw new CodedInvalidArgumentException('supplier.error.code_length', 'Supplier code must not exceed 60 characters.');
        }
        if ($contactName !== null && self::length($contactName) > 190) {
            throw new CodedInvalidArgumentException('supplier.error.contact_length', 'Contact name must not exceed 190 characters.');
        }
        if ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190)) {
            throw new CodedInvalidArgumentException('supplier.error.email_invalid', 'Supplier email address is invalid.');
        }
        if ($phone !== null && self::length($phone) > 80) {
            throw new CodedInvalidArgumentException('supplier.error.phone_length', 'Supplier phone must not exceed 80 characters.');
        }
        if ($address !== null && self::length($address) > 255) {
            throw new CodedInvalidArgumentException('supplier.error.address_length', 'Supplier address must not exceed 255 characters.');
        }
        if ($paymentTerms !== null && self::length($paymentTerms) > 255) {
            throw new CodedInvalidArgumentException('supplier.error.payment_terms_length', 'Payment terms must not exceed 255 characters.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new CodedInvalidArgumentException('supplier.error.currency_invalid', 'Currency must be a three-letter ISO code.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT code, name, contact_name, email, phone, address, payment_terms, currency, is_active
                 FROM suppliers WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $supplierId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before || (int) $before['is_active'] !== 1) {
                throw new CodedInvalidArgumentException('supplier.error.not_found', 'Active supplier not found in this organization.');
            }

            $after = [
                'code' => $code,
                'name' => $name,
                'contact_name' => $contactName,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'payment_terms' => $paymentTerms,
                'currency' => $currency,
            ];
            $update = $db->prepare(
                'UPDATE suppliers SET code = :code, name = :name, contact_name = :contact_name,
                 email = :email, phone = :phone, address = :address, payment_terms = :payment_terms,
                 currency = :currency, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute($after + ['id' => $supplierId, 'organization_id' => $organizationId]);

            AuditLogger::record(
                $organizationId, $membershipId, 'supplier.updated',
                'supplier', $supplierId, $before, $after
            );
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function deactivateSupplier(string $membershipId, string $organizationId, string $supplierId): void
    {
        $this->authorize($membershipId, $organizationId, 'supplier.manage');
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $find = $db->prepare(
                'SELECT id, name, is_active FROM suppliers
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $supplierId, 'organization_id' => $organizationId]);
            $supplier = $find->fetch();
            if (!$supplier) {
                throw new CodedInvalidArgumentException('supplier.error.not_found', 'Supplier not found in this organization.');
            }
            if ((int) $supplier['is_active'] === 0) {
                $db->commit();
                return;
            }

            $db->prepare(
                'UPDATE suppliers SET is_active = 0, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            )->execute(['id' => $supplierId, 'organization_id' => $organizationId]);

            $db->prepare(
                'UPDATE product_suppliers
                 SET is_active = 0, is_preferred = 0, updated_at = UTC_TIMESTAMP()
                 WHERE supplier_id = :supplier_id AND organization_id = :organization_id'
            )->execute(['supplier_id' => $supplierId, 'organization_id' => $organizationId]);

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'supplier.deactivated',
                'supplier',
                $supplierId,
                ['name' => $supplier['name'], 'is_active' => 1],
                ['name' => $supplier['name'], 'is_active' => 0]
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
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to access this supplier operation.');
        }
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private static function length(string $value): int
    {
        $matched = preg_match_all('/./us', $value, $characters);
        if ($matched === false) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Text must be valid UTF-8.');
        }
        return $matched;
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
            substr($hex, 20)
        );
    }
}
