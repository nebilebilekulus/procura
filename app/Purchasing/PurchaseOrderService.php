<?php
declare(strict_types=1);

namespace Procura\Purchasing;

use DateTimeImmutable;
use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PDO;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use Procura\Core\CodedRuntimeException;
use Procura\Core\Decimal;
use RuntimeException;
use Throwable;

final class PurchaseOrderService
{
    private int $deadlockRetryDepth = 0;

    /**
     * Each PO line is allocated in full to location demand. A draft does not
     * change requisition status; only markOrdered() commits the demand state.
     *
     * @param array<int,array{product_id:string,quantity:string|int,unit_id:string,allocations:array<int,array{requisition_item_id:string,quantity:string|int}>,unit_price?:string|int|float|null,note?:?string}> $items
     */
    public function createDraft(
        string $membershipId,
        string $organizationId,
        string $supplierId,
        array $items,
        ?string $note = null,
        ?string $expectedDeliveryAt = null
    ): array {
        $this->authorize($membershipId, $organizationId, 'purchase_order.manage');
        if ($items === [] || count($items) > 100) {
            throw new CodedInvalidArgumentException('purchase_order.error.line_count', 'A purchase order must contain between 1 and 100 lines.');
        }
        $db = Database::connection();
        // The demand row lock serializes reservations. READ COMMITTED ensures the
        // following allocation SUM sees reservations committed while this
        // transaction was waiting for that lock (REPEATABLE READ could use a
        // snapshot established by the earlier product lookup).
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $supplierQuery = $db->prepare(
                'SELECT id, currency FROM suppliers
                 WHERE id = :supplier AND organization_id = :org AND is_active = 1 FOR UPDATE'
            );
            $supplierQuery->execute(['supplier' => $supplierId, 'org' => $organizationId]);
            $supplier = $supplierQuery->fetch(PDO::FETCH_ASSOC);
            if (!$supplier) {
                throw new CodedInvalidArgumentException('purchase_order.error.supplier_inactive', 'Supplier is not active in this organization.');
            }

            $poId = self::uuid();
            $poNumber = 'PO-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $db->prepare(
                'INSERT INTO purchase_orders
                 (id, organization_id, supplier_id, order_number, status, created_by_membership_id,
                  expected_delivery_at, currency, note, created_at, updated_at)
                 VALUES (:id, :org, :supplier, :number, \'draft\', :member,
                         :expected, :currency, :note, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([
                'id' => $poId, 'org' => $organizationId, 'supplier' => $supplierId,
                'number' => $poNumber, 'member' => $membershipId,
                'expected' => self::dateTime($expectedDeliveryAt),
                'currency' => $supplier['currency'],
                'note' => self::nullableText($note, 2000, 'Purchase order note'),
            ]);

            $poItemIds = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new CodedInvalidArgumentException('purchase_order.error.line_invalid', 'Invalid purchase order line.');
                }
                $productId = trim((string) ($item['product_id'] ?? ''));
                $unitId = trim((string) ($item['unit_id'] ?? ''));
                $quantity = self::quantity($item['quantity'] ?? null);
                $allocations = $item['allocations'] ?? null;
                if ($productId === '' || $unitId === '' || !is_array($allocations) || $allocations === []) {
                    throw new CodedInvalidArgumentException('purchase_order.error.line_incomplete', 'Each purchase order line needs a product, unit and at least one demand allocation.');
                }

                $productQuery = $db->prepare(
                    'SELECT id FROM products WHERE id = :id AND organization_id = :org AND is_active = 1'
                );
                $productQuery->execute(['id' => $productId, 'org' => $organizationId]);
                if ($productQuery->fetchColumn() === false) {
                    throw new CodedInvalidArgumentException('common.error.product_inactive', 'Product is not active in this organization.');
                }

                $poItemId = self::uuid();
                $price = $item['unit_price'] ?? null;
                if ($price !== null && (!is_string($price) && !is_int($price) && !is_float($price))) {
                    throw new CodedInvalidArgumentException('purchase_order.error.unit_price_invalid', 'Invalid unit price.');
                }
                if ($price !== null && !preg_match('/^\d{1,14}(?:\.\d{1,4})?$/', (string) $price)) {
                    throw new CodedInvalidArgumentException('purchase_order.error.unit_price_precision', 'Unit price must be a non-negative decimal with at most four decimal places.');
                }
                $db->prepare(
                    'INSERT INTO purchase_order_items
                     (id, organization_id, purchase_order_id, product_id, quantity, unit_id,
                      unit_price, note, created_at)
                     VALUES (:id, :org, :po, :product, :quantity, :unit, :price, :note, UTC_TIMESTAMP())'
                )->execute([
                    'id' => $poItemId, 'org' => $organizationId, 'po' => $poId,
                    'product' => $productId, 'quantity' => $quantity, 'unit' => $unitId,
                    'price' => $price,
                    'note' => self::nullableText(isset($item['note']) ? (string) $item['note'] : null, 500, 'Purchase order line note'),
                ]);

                $seenDemand = [];
                foreach ($allocations as $allocation) {
                    if (!is_array($allocation)) {
                        throw new CodedInvalidArgumentException('purchase_order.error.allocation_invalid', 'Invalid demand allocation.');
                    }
                    $reqItemId = trim((string) ($allocation['requisition_item_id'] ?? ''));
                    $allocatedQuantity = self::quantity($allocation['quantity'] ?? null);
                    if ($reqItemId === '' || isset($seenDemand[$reqItemId])) {
                        throw new CodedInvalidArgumentException('purchase_order.error.duplicate_allocation', 'Each demand line may appear only once per purchase order line.');
                    }
                    $seenDemand[$reqItemId] = true;

                    $demandQuery = $db->prepare(
                        'SELECT ri.product_id, ri.unit_id, ri.requested_quantity, ri.status, r.location_id
                         FROM requisition_items ri
                         INNER JOIN requisitions r
                           ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                         WHERE ri.id = :item AND ri.organization_id = :org FOR UPDATE'
                    );
                    $demandQuery->execute(['item' => $reqItemId, 'org' => $organizationId]);
                    $demand = $demandQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$demand || $demand['product_id'] !== $productId || $demand['unit_id'] !== $unitId
                        || !in_array($demand['status'], ['requested', 'ordered_pending_delivery'], true)) {
                        throw new CodedInvalidArgumentException('purchase_order.error.allocation_mismatch', 'Allocation must match an active requisition line with the same product and base unit.');
                    }
                    if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $demand['location_id'])) {
                        throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for every location included in this purchase order.');
                    }

                    $remainingQuery = $db->prepare(
                        'SELECT CAST(
                           CAST(:requested AS DECIMAL(18,4)) -
                           COALESCE((SELECT SUM(poa.allocated_quantity)
                             FROM purchase_order_allocations poa
                             INNER JOIN purchase_order_items poi
                               ON poi.id = poa.purchase_order_item_id AND poi.organization_id = poa.organization_id
                             INNER JOIN purchase_orders po
                               ON po.id = poi.purchase_order_id AND po.organization_id = poi.organization_id
                             WHERE poa.requisition_item_id = :item AND poa.organization_id = :org
                               AND po.status <> \'cancelled\'), 0)
                         AS DECIMAL(18,4)) AS remaining_quantity'
                    );
                    $remainingQuery->execute([
                        'requested' => $demand['requested_quantity'], 'item' => $reqItemId, 'org' => $organizationId,
                    ]);
                    $remaining = (string) $remainingQuery->fetchColumn();
                    $compare = $db->prepare(
                        'SELECT CAST(:requested AS DECIMAL(18,4)) <= CAST(:remaining AS DECIMAL(18,4))'
                    );
                    $compare->execute(['requested' => $allocatedQuantity, 'remaining' => $remaining]);
                    if ((int) $compare->fetchColumn() !== 1) {
                        throw new CodedInvalidArgumentException('purchase_order.error.allocation_exceeded', 'Allocation exceeds the unallocated requested quantity.');
                    }

                    $db->prepare(
                        'INSERT INTO purchase_order_allocations
                         (id, organization_id, purchase_order_item_id, requisition_item_id, allocated_quantity, created_at)
                         VALUES (:id, :org, :po_item, :req_item, :quantity, UTC_TIMESTAMP())'
                    )->execute([
                        'id' => self::uuid(), 'org' => $organizationId, 'po_item' => $poItemId,
                        'req_item' => $reqItemId, 'quantity' => $allocatedQuantity,
                    ]);
                }

                $sumQuery = $db->prepare(
                    'SELECT CAST(COALESCE(SUM(allocated_quantity), 0) AS DECIMAL(18,4)) = CAST(:quantity AS DECIMAL(18,4))
                     FROM purchase_order_allocations
                     WHERE purchase_order_item_id = :item AND organization_id = :org'
                );
                $sumQuery->execute(['quantity' => $quantity, 'item' => $poItemId, 'org' => $organizationId]);
                if ((int) $sumQuery->fetchColumn() !== 1) {
                    throw new CodedInvalidArgumentException('purchase_order.error.allocation_total_mismatch', 'Purchase order line quantity must equal the sum of its demand allocations.');
                }
                $poItemIds[] = $poItemId;
            }

            AuditLogger::record($organizationId, $membershipId, 'purchase_order.draft_created',
                'purchase_order', $poId, null,
                ['order_number' => $poNumber, 'supplier_id' => $supplierId, 'line_count' => count($poItemIds)]);
            $db->commit();
            return ['purchase_order_id' => $poId, 'order_number' => $poNumber, 'item_ids' => $poItemIds];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (Database::isRetryableTransactionError($exception) && $this->deadlockRetryDepth < 2) {
                $this->deadlockRetryDepth++;
                Database::pauseBeforeTransactionRetry($this->deadlockRetryDepth);
                try {
                    return $this->createDraft($membershipId, $organizationId, $supplierId, $items, $note, $expectedDeliveryAt);
                } finally {
                    $this->deadlockRetryDepth--;
                }
            }
            throw $exception;
        }
    }

    /** Confirm the order was sent; only this advances allocated demand to ordered-pending. */
    public function markOrdered(string $membershipId, string $organizationId, string $purchaseOrderId): void
    {
        $this->authorize($membershipId, $organizationId, 'purchase_order.manage');
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $poQuery = $db->prepare(
                'SELECT id, status, order_number FROM purchase_orders
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $poQuery->execute(['id' => $purchaseOrderId, 'org' => $organizationId]);
            $po = $poQuery->fetch(PDO::FETCH_ASSOC);
            if (!$po || $po['status'] !== 'draft') {
                throw new CodedInvalidArgumentException('purchase_order.error.order_draft_only', 'Only a draft purchase order can be marked as ordered.');
            }

            $demandQuery = $db->prepare(
                'SELECT DISTINCT ri.id AS item_id, ri.status, r.location_id
                 FROM purchase_order_items poi
                 INNER JOIN purchase_order_allocations poa
                   ON poa.purchase_order_item_id = poi.id AND poa.organization_id = poi.organization_id
                 INNER JOIN requisition_items ri
                   ON ri.id = poa.requisition_item_id AND ri.organization_id = poa.organization_id
                 INNER JOIN requisitions r
                   ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                 WHERE poi.purchase_order_id = :po AND poi.organization_id = :org
                 ORDER BY ri.id FOR UPDATE'
            );
            $demandQuery->execute(['po' => $purchaseOrderId, 'org' => $organizationId]);
            $lines = $demandQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($lines === []) {
                throw new CodedInvalidArgumentException('purchase_order.error.no_allocations', 'A purchase order without demand allocations cannot be ordered.');
            }

            foreach ($lines as $line) {
                if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $line['location_id'])) {
                    throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for every location included in this purchase order.');
                }
                if (!in_array($line['status'], ['requested', 'ordered_pending_delivery'], true)) {
                    throw new CodedInvalidArgumentException('purchase_order.error.requisition_ineligible', 'A linked requisition line is no longer eligible for ordering.');
                }
                if ($line['status'] === 'requested') {
                    $db->prepare(
                        'UPDATE requisition_items SET status = \'ordered_pending_delivery\', updated_at = UTC_TIMESTAMP()
                         WHERE id = :item AND organization_id = :org AND status = \'requested\''
                    )->execute(['item' => $line['item_id'], 'org' => $organizationId]);
                    $db->prepare(
                        'INSERT INTO requisition_status_history
                         (id, organization_id, requisition_item_id, from_status, to_status,
                          reason_code, note, changed_by_membership_id, changed_at)
                         VALUES (:id, :org, :item, \'requested\', \'ordered_pending_delivery\',
                                 NULL, :note, :member, UTC_TIMESTAMP())'
                    )->execute([
                        'id' => self::uuid(), 'org' => $organizationId, 'item' => $line['item_id'],
                        'note' => 'Porudžbenica ' . $po['order_number'], 'member' => $membershipId,
                    ]);
                    AuditLogger::record($organizationId, $membershipId, 'requisition.allocated_and_ordered',
                        'requisition_item', (string) $line['item_id'],
                        ['status' => 'requested'],
                        ['status' => 'ordered_pending_delivery', 'purchase_order_id' => $purchaseOrderId]);
                }
            }

            $db->prepare(
                'UPDATE purchase_orders SET status = \'ordered\', ordered_at = UTC_TIMESTAMP(),
                 updated_at = UTC_TIMESTAMP() WHERE id = :id AND organization_id = :org AND status = \'draft\''
            )->execute(['id' => $purchaseOrderId, 'org' => $organizationId]);
            AuditLogger::record($organizationId, $membershipId, 'purchase_order.marked_ordered',
                'purchase_order', $purchaseOrderId, ['status' => 'draft'], ['status' => 'ordered']);
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (Database::isRetryableTransactionError($exception) && $this->deadlockRetryDepth < 2) {
                $this->deadlockRetryDepth++;
                Database::pauseBeforeTransactionRetry($this->deadlockRetryDepth);
                try {
                    $this->markOrdered($membershipId, $organizationId, $purchaseOrderId);
                    return;
                } finally {
                    $this->deadlockRetryDepth--;
                }
            }
            throw $exception;
        }
    }

    /**
     * A draft may be cancelled by its creator or procurement, finance and org admins.
     * Once sent, only procurement, finance and org admins may cancel it.
     * Partially or fully received orders cannot be cancelled.
     */
    public function canCancel(string $membershipId, string $organizationId, string $purchaseOrderId): bool
    {
        if (!Authorization::isActiveMembership($membershipId, $organizationId)) { return false; }
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT status, created_by_membership_id FROM purchase_orders
             WHERE id = :id AND organization_id = :org'
        );
        $query->execute(['id' => $purchaseOrderId, 'org' => $organizationId]);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        if (!$order || !in_array($order['status'], ['draft', 'ordered'], true)) {
            return false;
        }
        if ($this->hasCancellationRole($membershipId, $organizationId)) {
            return true;
        }
        if ($order['status'] !== 'draft'
            || !hash_equals((string) $order['created_by_membership_id'], $membershipId)) {
            return false;
        }

        $locationQuery = $db->prepare(
            'SELECT DISTINCT r.location_id
             FROM purchase_order_items poi
             INNER JOIN purchase_order_allocations poa
               ON poa.purchase_order_item_id = poi.id AND poa.organization_id = poi.organization_id
             INNER JOIN requisition_items ri
               ON ri.id = poa.requisition_item_id AND ri.organization_id = poa.organization_id
             INNER JOIN requisitions r
               ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
             WHERE poi.purchase_order_id = :po AND poi.organization_id = :org'
        );
        $locationQuery->execute(['po' => $purchaseOrderId, 'org' => $organizationId]);
        foreach ($locationQuery->fetchAll(PDO::FETCH_COLUMN) as $locationId) {
            if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $locationId)) {
                return false;
            }
        }

        return true;
    }

    public function cancel(string $membershipId, string $organizationId, string $purchaseOrderId): void
    {
        if (!Authorization::isActiveMembership($membershipId, $organizationId)) {
            throw new CodedRuntimeException('common.error.forbidden', 'Active organization membership is required.');
        }
        $db = Database::connection();
        // Cancellation rechecks remaining reservations after locking demand rows.
        // Use a fresh committed view if another order commits while this waits.
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $poQuery = $db->prepare(
                'SELECT id, order_number, status, created_by_membership_id
                 FROM purchase_orders
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $poQuery->execute(['id' => $purchaseOrderId, 'org' => $organizationId]);
            $po = $poQuery->fetch(PDO::FETCH_ASSOC);
            if (!$po || !in_array($po['status'], ['draft', 'ordered'], true)) {
                throw new CodedInvalidArgumentException('purchase_order.error.cancel_state', 'Only draft or sent purchase orders without recorded receipts can be cancelled.');
            }

            $privileged = $this->hasCancellationRole($membershipId, $organizationId);
            $isCreator = hash_equals((string) $po['created_by_membership_id'], $membershipId);
            if (!$privileged && !($po['status'] === 'draft' && $isCreator)) {
                throw new CodedRuntimeException('purchase_order.error.cancel_forbidden', 'Only the draft creator, procurement, finance or an organization admin may cancel this purchase order.');
            }

            $demandQuery = $db->prepare(
                'SELECT DISTINCT ri.id AS item_id, ri.status, r.location_id
                 FROM purchase_order_items poi
                 INNER JOIN purchase_order_allocations poa
                   ON poa.purchase_order_item_id = poi.id AND poa.organization_id = poi.organization_id
                 INNER JOIN requisition_items ri
                   ON ri.id = poa.requisition_item_id AND ri.organization_id = poa.organization_id
                 INNER JOIN requisitions r
                   ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                 WHERE poi.purchase_order_id = :po AND poi.organization_id = :org
                 ORDER BY ri.id FOR UPDATE'
            );
            $demandQuery->execute(['po' => $purchaseOrderId, 'org' => $organizationId]);
            $demandLines = $demandQuery->fetchAll(PDO::FETCH_ASSOC);
            if (!$privileged) {
                foreach ($demandLines as $line) {
                    if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $line['location_id'])) {
                        throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for every location included in this purchase order.');
                    }
                }
            }

            $db->prepare(
                'UPDATE purchase_orders
                 SET status = \'cancelled\', updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org AND status = :status'
            )->execute(['id' => $purchaseOrderId, 'org' => $organizationId, 'status' => $po['status']]);

            if ($po['status'] === 'ordered') {
                foreach ($demandLines as $line) {
                    if ($line['status'] !== 'ordered_pending_delivery') {
                        continue;
                    }
                    $remainingQuery = $db->prepare(
                        'SELECT COALESCE(SUM(poa.allocated_quantity), 0)
                         FROM purchase_order_allocations poa
                         INNER JOIN purchase_order_items poi
                           ON poi.id = poa.purchase_order_item_id AND poi.organization_id = poa.organization_id
                         INNER JOIN purchase_orders po
                           ON po.id = poi.purchase_order_id AND po.organization_id = poi.organization_id
                         WHERE poa.requisition_item_id = :item AND poa.organization_id = :org
                           AND po.id <> :cancelled_po AND po.status IN (\'ordered\', \'partially_received\')'
                    );
                    $remainingQuery->execute([
                        'item' => $line['item_id'], 'org' => $organizationId,
                        'cancelled_po' => $purchaseOrderId,
                    ]);
                    if (Decimal::isPositive((string) $remainingQuery->fetchColumn())) {
                        continue;
                    }
                    $db->prepare(
                        'UPDATE requisition_items SET status = \'requested\', updated_at = UTC_TIMESTAMP()
                         WHERE id = :item AND organization_id = :org AND status = \'ordered_pending_delivery\''
                    )->execute(['item' => $line['item_id'], 'org' => $organizationId]);
                    $db->prepare(
                        'INSERT INTO requisition_status_history
                         (id, organization_id, requisition_item_id, from_status, to_status,
                          reason_code, note, changed_by_membership_id, changed_at)
                         VALUES (:id, :org, :item, \'ordered_pending_delivery\', \'requested\',
                                 \'purchase_order_cancelled\', :note, :member, UTC_TIMESTAMP())'
                    )->execute([
                        'id' => self::uuid(), 'org' => $organizationId, 'item' => $line['item_id'],
                        'note' => 'Otkazana porudžbenica ' . $po['order_number'], 'member' => $membershipId,
                    ]);
                    AuditLogger::record($organizationId, $membershipId, 'requisition.released_after_order_cancellation',
                        'requisition_item', (string) $line['item_id'],
                        ['status' => 'ordered_pending_delivery'],
                        ['status' => 'requested', 'purchase_order_id' => $purchaseOrderId]);
                }
            }

            AuditLogger::record($organizationId, $membershipId, 'purchase_order.cancelled',
                'purchase_order', $purchaseOrderId,
                ['status' => $po['status']], ['status' => 'cancelled']);
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (Database::isRetryableTransactionError($exception) && $this->deadlockRetryDepth < 2) {
                $this->deadlockRetryDepth++;
                Database::pauseBeforeTransactionRetry($this->deadlockRetryDepth);
                try {
                    $this->cancel($membershipId, $organizationId, $purchaseOrderId);
                    return;
                } finally {
                    $this->deadlockRetryDepth--;
                }
            }
            throw $exception;
        }
    }

    private function hasCancellationRole(string $membershipId, string $organizationId): bool
    {
        return Authorization::allows($membershipId, $organizationId, 'purchase_order.cancel_any');
    }

    /**
     * Return purchase orders visible through at least one allocated demand location.
     * Each order includes line totals and location-level allocation traceability.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listVisible(string $membershipId, string $organizationId): array
    {
        $this->authorize($membershipId, $organizationId, 'purchase_order.manage');
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT po.id, po.order_number, po.supplier_order_number, po.status,
                    po.currency, po.note, po.created_at, po.ordered_at, po.expected_delivery_at,
                    s.name AS supplier_name,
                    poi.id AS item_id, poi.quantity, poi.unit_price, poi.note AS item_note,
                    p.name AS product_name, p.sku, u.symbol AS unit_symbol,
                    poa.allocated_quantity, l.id AS location_id, l.name AS location_name,
                    r.request_number, ri.id AS requisition_item_id
             FROM purchase_orders po
             INNER JOIN suppliers s
               ON s.id = po.supplier_id AND s.organization_id = po.organization_id
             INNER JOIN purchase_order_items poi
               ON poi.purchase_order_id = po.id AND poi.organization_id = po.organization_id
             INNER JOIN products p
               ON p.id = poi.product_id AND p.organization_id = poi.organization_id
             INNER JOIN units_of_measure u ON u.id = poi.unit_id
             INNER JOIN purchase_order_allocations poa
               ON poa.purchase_order_item_id = poi.id AND poa.organization_id = poi.organization_id
             INNER JOIN requisition_items ri
               ON ri.id = poa.requisition_item_id AND ri.organization_id = poa.organization_id
             INNER JOIN requisitions r
               ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
             INNER JOIN locations l
               ON l.id = r.location_id AND l.organization_id = r.organization_id
             WHERE po.organization_id = :org
             ORDER BY po.created_at DESC, po.order_number DESC, p.name, l.name'
        );
        $query->execute(['org' => $organizationId]);
        $orders = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $poId = (string) $row['id'];
            if (!isset($orders[$poId])) {
                $orders[$poId] = [
                    'id' => $poId,
                    'order_number' => $row['order_number'],
                    'supplier_order_number' => $row['supplier_order_number'],
                    'status' => $row['status'],
                    'currency' => $row['currency'],
                    'note' => $row['note'],
                    'created_at' => $row['created_at'],
                    'ordered_at' => $row['ordered_at'],
                    'expected_delivery_at' => $row['expected_delivery_at'],
                    'supplier_name' => $row['supplier_name'],
                    'all_locations_accessible' => true,
                    'items' => [],
                ];
            }
            if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $row['location_id'])) {
                $orders[$poId]['all_locations_accessible'] = false;
                continue;
            }
            $itemId = (string) $row['item_id'];
            if (!isset($orders[$poId]['items'][$itemId])) {
                $orders[$poId]['items'][$itemId] = [
                    'id' => $itemId,
                    'product_name' => $row['product_name'],
                    'sku' => $row['sku'],
                    'quantity' => $row['quantity'],
                    'unit_symbol' => $row['unit_symbol'],
                    'unit_price' => $row['unit_price'],
                    'note' => $row['item_note'],
                    'allocations' => [],
                ];
            }
            $orders[$poId]['items'][$itemId]['allocations'][] = [
                'quantity' => $row['allocated_quantity'],
                'location_name' => $row['location_name'],
                'request_number' => $row['request_number'],
            ];
        }
        foreach ($orders as $id => &$order) {
            if (!$order['all_locations_accessible']) {
                unset($orders[$id]);
                continue;
            }
            unset($order['all_locations_accessible']);
            $order['items'] = array_values($order['items']);
        }
        unset($order);
        return array_values($orders);
    }

    private function authorize(string $membershipId, string $organizationId, string $permission): void
    {
        if (!Authorization::allows($membershipId, $organizationId, $permission)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this purchase order operation.');
        }
    }

    private static function quantity(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,4})?$/', trim((string) $value))
            || !Decimal::isPositive((string) $value)) {
            throw new CodedInvalidArgumentException('common.error.quantity_precision', 'Quantity must be greater than zero with at most four decimal places.');
        }
        return Decimal::format(Decimal::normalize($value));
    }

    private static function nullableText(?string $value, int $max, string $label): ?string
    {
        if ($value === null) { return null; }
        $value = trim($value);
        if ($value === '') { return null; }
        if (strlen($value) > $max) { throw new CodedInvalidArgumentException('common.error.validation', $label . ' is too long.'); }
        return $value;
    }

    private static function dateTime(?string $value): ?string
    {
        if ($value === null || trim($value) === '') { return null; }
        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new CodedInvalidArgumentException('purchase_order.error.expected_delivery_format', 'Expected delivery must use YYYY-MM-DD HH:MM:SS.');
        }
        return $value;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
