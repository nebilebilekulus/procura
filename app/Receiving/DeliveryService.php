<?php
declare(strict_types=1);

namespace Procura\Receiving;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PDO;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use Procura\Core\Decimal;
use RuntimeException;
use Procura\Core\CodedRuntimeException;
use Throwable;

final class DeliveryService
{
    private int $deadlockRetryDepth = 0;

    /**
     * Record one supplier delivery note. Every received quantity is distributed
     * across the original demand allocations; no quantity can be received twice.
     *
     * @param array<int,array{purchase_order_item_id:string,received_quantity:string|int,unit_id:string,allocations:array<int,array{requisition_item_id:string,quantity:string|int}>,discrepancy_note?:?string}> $items
     */
    public function receive(
        string $membershipId,
        string $organizationId,
        string $purchaseOrderId,
        string $receivingLocationId,
        array $items,
        ?string $deliveryNumber = null,
        ?string $receivedAt = null,
        ?string $note = null,
        ?string $idempotencyKey = null
    ): array {
        if (!Authorization::allows($membershipId, $organizationId, 'delivery.receive')) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to receive deliveries.');
        }
        if (!Authorization::canAccessLocation($membershipId, $organizationId, $receivingLocationId)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for the receiving location.');
        }
        if ($items === [] || count($items) > 100) {
            throw new CodedInvalidArgumentException('delivery.error.line_count', 'A delivery must contain between 1 and 100 purchase-order lines.');
        }
        $deliveryNumber = self::nullableText($deliveryNumber, 100, 'Delivery number');
        $note = self::nullableText($note, 2000, 'Delivery note');
        $receivedAt = self::dateTime($receivedAt);
        $idempotencyKey = trim((string) $idempotencyKey);
        if (!preg_match('/^[a-f0-9]{64}$/', $idempotencyKey)) {
            throw new CodedInvalidArgumentException('delivery.error.idempotency_invalid', 'A valid 64-character idempotency key is required for every delivery receipt.');
        }
        $fingerprint = hash('sha256', json_encode([
            'purchase_order_id' => $purchaseOrderId,
            'receiving_location_id' => $receivingLocationId,
            'items' => $items,
            'delivery_number' => $deliveryNumber,
            'received_at' => $receivedAt,
            'note' => $note,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $db = Database::connection();
        // Receiving recalculates cumulative receipt totals after locking demand
        // rows; READ COMMITTED prevents a stale snapshot after waiting on another PO.
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $poQuery = $db->prepare(
                'SELECT id, status, order_number FROM purchase_orders
                 WHERE id = :id AND organization_id = :org FOR UPDATE'
            );
            $poQuery->execute(['id' => $purchaseOrderId, 'org' => $organizationId]);
            $po = $poQuery->fetch(PDO::FETCH_ASSOC);
            if (!$po) {
                throw new CodedInvalidArgumentException('delivery.error.order_not_found', 'Purchase order was not found in this organization.');
            }
            $existingRequest = $db->prepare(
                'SELECT id, delivery_number, request_fingerprint
                 FROM deliveries
                 WHERE organization_id = :org AND purchase_order_id = :po
                   AND received_by_membership_id = :member AND idempotency_key = :key
                 LIMIT 1'
            );
            $existingRequest->execute([
                'org' => $organizationId, 'po' => $purchaseOrderId,
                'member' => $membershipId, 'key' => $idempotencyKey,
            ]);
            $existingDelivery = $existingRequest->fetch(PDO::FETCH_ASSOC);
            if ($existingDelivery) {
                if (!hash_equals((string) $existingDelivery['request_fingerprint'], $fingerprint)) {
                    throw new CodedInvalidArgumentException('delivery.error.idempotency_conflict', 'This idempotency key was already used with different delivery data.');
                }
                $statusQuery = $db->prepare('SELECT status FROM purchase_orders WHERE id = :po AND organization_id = :org');
                $statusQuery->execute(['po' => $purchaseOrderId, 'org' => $organizationId]);
                $currentPoStatus = (string) $statusQuery->fetchColumn();
                $db->commit();
                return [
                    'delivery_id' => (string) $existingDelivery['id'],
                    'delivery_number' => $existingDelivery['delivery_number'],
                    'purchase_order_status' => $currentPoStatus,
                    'idempotent_replay' => true,
                ];
            }
            if (!in_array($po['status'], ['ordered', 'partially_received'], true)) {
                throw new CodedInvalidArgumentException('delivery.error.order_state', 'Only an ordered or partially received purchase order can be received.');
            }

            $deliveryId = self::uuid();
            $db->prepare(
                'INSERT INTO deliveries
                 (id, organization_id, purchase_order_id, delivery_number, idempotency_key, request_fingerprint, received_at,
                  received_at_location_id, received_by_membership_id, note, created_at)
                 VALUES (:id, :org, :po, :number, :idempotency_key, :fingerprint, :received_at, :location, :member, :note, UTC_TIMESTAMP())'
            )->execute([
                'id' => $deliveryId, 'org' => $organizationId, 'po' => $purchaseOrderId,
                'number' => $deliveryNumber, 'idempotency_key' => $idempotencyKey, 'fingerprint' => $fingerprint, 'received_at' => $receivedAt ?? gmdate('Y-m-d H:i:s'),
                'location' => $receivingLocationId, 'member' => $membershipId, 'note' => $note,
            ]);

            $seenPoItems = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new CodedInvalidArgumentException('delivery.error.line_invalid', 'Invalid delivery line.');
                }
                $poItemId = trim((string) ($item['purchase_order_item_id'] ?? ''));
                $receivedQuantity = self::quantity($item['received_quantity'] ?? null);
                $unitId = trim((string) ($item['unit_id'] ?? ''));
                $allocations = $item['allocations'] ?? null;
                if ($poItemId === '' || $unitId === '' || !is_array($allocations) || $allocations === []) {
                    throw new CodedInvalidArgumentException('delivery.error.line_incomplete', 'Each delivery line needs a purchase-order item, unit and demand allocations.');
                }
                if (isset($seenPoItems[$poItemId])) {
                    throw new CodedInvalidArgumentException('delivery.error.duplicate_order_item', 'A purchase-order item may appear only once on a delivery note.');
                }
                $seenPoItems[$poItemId] = true;

                $poItemQuery = $db->prepare(
                    'SELECT poi.quantity, poi.unit_id, poi.product_id
                     FROM purchase_order_items poi
                     WHERE poi.id = :item AND poi.purchase_order_id = :po
                       AND poi.organization_id = :org FOR UPDATE'
                );
                $poItemQuery->execute(['item' => $poItemId, 'po' => $purchaseOrderId, 'org' => $organizationId]);
                $poItem = $poItemQuery->fetch(PDO::FETCH_ASSOC);
                if (!$poItem || $poItem['unit_id'] !== $unitId) {
                    throw new CodedInvalidArgumentException('delivery.error.unit_mismatch', 'Delivery line must reference a purchase-order item with the same unit.');
                }

                $receivedQuery = $db->prepare(
                    'SELECT CAST(COALESCE(SUM(di.received_quantity), 0) AS DECIMAL(18,4))
                     FROM delivery_items di
                     INNER JOIN deliveries d ON d.id = di.delivery_id AND d.organization_id = di.organization_id
                     WHERE di.purchase_order_item_id = :item AND di.organization_id = :org'
                );
                $receivedQuery->execute(['item' => $poItemId, 'org' => $organizationId]);
                $alreadyReceived = (string) $receivedQuery->fetchColumn();
                $remainingPo = self::subtract($poItem['quantity'], $alreadyReceived);
                if (self::compare($receivedQuantity, $remainingPo) > 0) {
                    throw new CodedInvalidArgumentException('delivery.error.quantity_exceeds_order', 'Received quantity exceeds the outstanding purchase-order quantity.');
                }

                $deliveryItemId = self::uuid();
                $db->prepare(
                    'INSERT INTO delivery_items
                     (id, organization_id, delivery_id, purchase_order_item_id, received_quantity,
                      unit_id, discrepancy_note, created_at)
                     VALUES (:id, :org, :delivery, :po_item, :quantity, :unit, :discrepancy, UTC_TIMESTAMP())'
                )->execute([
                    'id' => $deliveryItemId, 'org' => $organizationId, 'delivery' => $deliveryId,
                    'po_item' => $poItemId, 'quantity' => $receivedQuantity, 'unit' => $unitId,
                    'discrepancy' => self::nullableText(isset($item['discrepancy_note']) ? (string) $item['discrepancy_note'] : null, 500, 'Discrepancy note'),
                ]);

                $allocationSum = '0';
                $seenDemand = [];
                foreach ($allocations as $allocation) {
                    if (!is_array($allocation)) {
                        throw new CodedInvalidArgumentException('delivery.error.allocation_invalid', 'Invalid received-quantity allocation.');
                    }
                    $reqItemId = trim((string) ($allocation['requisition_item_id'] ?? ''));
                    $allocatedReceived = self::quantity($allocation['quantity'] ?? null);
                    if ($reqItemId === '' || isset($seenDemand[$reqItemId])) {
                        throw new CodedInvalidArgumentException('delivery.error.duplicate_requisition_line', 'A requisition line may appear only once per delivery item.');
                    }
                    $seenDemand[$reqItemId] = true;

                    $demandQuery = $db->prepare(
                        'SELECT ri.requested_quantity, ri.status, ri.product_id, ri.unit_id,
                                r.location_id
                         FROM requisition_items ri
                         INNER JOIN requisitions r
                           ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                         WHERE ri.id = :item AND ri.organization_id = :org FOR UPDATE'
                    );
                    $demandQuery->execute(['item' => $reqItemId, 'org' => $organizationId]);
                    $demand = $demandQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$demand || $demand['product_id'] !== $poItem['product_id']
                        || $demand['unit_id'] !== $unitId
                        || $demand['status'] !== 'ordered_pending_delivery') {
                        throw new CodedInvalidArgumentException('delivery.error.requisition_mapping', 'Received quantity must map to an ordered requisition line with the same product and unit.');
                    }
                    // The receivable worklist hides orders unless every destination
                    // is accessible. Enforce the same boundary in the service so a
                    // direct call cannot bypass the worklist's location filtering.
                    if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $demand['location_id'])) {
                        throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for every destination location included in this delivery.');
                    }

                    $poAllocationQuery = $db->prepare(
                        'SELECT CAST(COALESCE(SUM(allocated_quantity), 0) AS DECIMAL(18,4))
                         FROM purchase_order_allocations
                         WHERE purchase_order_item_id = :po_item AND requisition_item_id = :req_item
                           AND organization_id = :org'
                    );
                    $poAllocationQuery->execute([
                        'po_item' => $poItemId, 'req_item' => $reqItemId, 'org' => $organizationId,
                    ]);
                    $poAllocated = (string) $poAllocationQuery->fetchColumn();
                    if (self::compare($poAllocated, '0') <= 0) {
                        throw new CodedInvalidArgumentException('delivery.error.not_allocated', 'Received quantity is not allocated to this requisition line on the selected purchase order.');
                    }

                    $receivedAllocationQuery = $db->prepare(
                        'SELECT CAST(COALESCE(SUM(da.allocated_received_quantity), 0) AS DECIMAL(18,4))
                         FROM delivery_allocations da
                         INNER JOIN delivery_items di ON di.id = da.delivery_item_id AND di.organization_id = da.organization_id
                         WHERE di.purchase_order_item_id = :po_item
                           AND da.requisition_item_id = :req_item AND da.organization_id = :org'
                    );
                    $receivedAllocationQuery->execute([
                        'po_item' => $poItemId, 'req_item' => $reqItemId, 'org' => $organizationId,
                    ]);
                    $alreadyReceivedForDemand = (string) $receivedAllocationQuery->fetchColumn();
                    $remainingDemand = self::subtract($poAllocated, $alreadyReceivedForDemand);
                    if (self::compare($allocatedReceived, $remainingDemand) > 0) {
                        throw new CodedInvalidArgumentException('delivery.error.allocation_exceeds_order', 'Received allocation exceeds the quantity ordered for this requisition line.');
                    }

                    $allocationSum = self::add($allocationSum, $allocatedReceived);
                    $db->prepare(
                        'INSERT INTO delivery_allocations
                         (id, organization_id, delivery_item_id, requisition_item_id,
                          allocated_received_quantity, destination_location_id, created_at)
                         VALUES (:id, :org, :delivery_item, :req_item, :quantity, :location, UTC_TIMESTAMP())'
                    )->execute([
                        'id' => self::uuid(), 'org' => $organizationId, 'delivery_item' => $deliveryItemId,
                        'req_item' => $reqItemId, 'quantity' => $allocatedReceived,
                        'location' => $demand['location_id'],
                    ]);
                }

                if (self::compare($allocationSum, $receivedQuantity) !== 0) {
                    throw new CodedInvalidArgumentException('delivery.error.allocation_total_mismatch', 'The sum of received allocations must equal the received quantity.');
                }
            }

            // A requisition line is delivered only when all ordered allocations
            // across every purchase order have been fully received.
            $affected = $db->prepare(
                'SELECT DISTINCT ri.id, ri.requested_quantity, ri.status
                 FROM delivery_items di
                 INNER JOIN delivery_allocations da
                   ON da.delivery_item_id = di.id AND da.organization_id = di.organization_id
                 INNER JOIN requisition_items ri
                   ON ri.id = da.requisition_item_id AND ri.organization_id = da.organization_id
                 WHERE di.delivery_id = :delivery AND di.organization_id = :org
                 FOR UPDATE'
            );
            $affected->execute(['delivery' => $deliveryId, 'org' => $organizationId]);
            foreach ($affected->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $totalReceivedQuery = $db->prepare(
                    'SELECT CAST(COALESCE(SUM(da.allocated_received_quantity), 0) AS DECIMAL(18,4))
                     FROM delivery_allocations da
                     WHERE da.requisition_item_id = :item AND da.organization_id = :org'
                );
                $totalReceivedQuery->execute(['item' => $line['id'], 'org' => $organizationId]);
                $totalReceived = (string) $totalReceivedQuery->fetchColumn();
                if (self::compare($totalReceived, (string) $line['requested_quantity']) > 0) {
                    throw new CodedInvalidArgumentException('delivery.error.requisition_quantity_exceeded', 'Total received quantity exceeds the requisition quantity.');
                }
                if (self::compare($totalReceived, (string) $line['requested_quantity']) === 0
                    && $line['status'] === 'ordered_pending_delivery') {
                    $db->prepare(
                        'UPDATE requisition_items SET status = \'delivered\', updated_at = UTC_TIMESTAMP()
                         WHERE id = :item AND organization_id = :org AND status = \'ordered_pending_delivery\''
                    )->execute(['item' => $line['id'], 'org' => $organizationId]);
                    $db->prepare(
                        'INSERT INTO requisition_status_history
                         (id, organization_id, requisition_item_id, from_status, to_status,
                          reason_code, note, changed_by_membership_id, changed_at)
                         VALUES (:id, :org, :item, \'ordered_pending_delivery\', \'delivered\',
                                 NULL, :note, :member, UTC_TIMESTAMP())'
                    )->execute([
                        'id' => self::uuid(), 'org' => $organizationId, 'item' => $line['id'],
                        'note' => 'Prijem robe ' . ($deliveryNumber ?? $deliveryId), 'member' => $membershipId,
                    ]);
                    AuditLogger::record($organizationId, $membershipId, 'requisition.fully_delivered',
                        'requisition_item', (string) $line['id'],
                        ['status' => 'ordered_pending_delivery'],
                        ['status' => 'delivered', 'received_quantity' => $totalReceived]);
                }
            }

            $poTotals = $db->prepare(
                'SELECT
                   (SELECT CAST(COALESCE(SUM(quantity), 0) AS DECIMAL(18,4))
                    FROM purchase_order_items WHERE purchase_order_id = :po1 AND organization_id = :org1) AS ordered_total,
                   (SELECT CAST(COALESCE(SUM(di.received_quantity), 0) AS DECIMAL(18,4))
                    FROM delivery_items di
                    INNER JOIN deliveries d ON d.id = di.delivery_id AND d.organization_id = di.organization_id
                    INNER JOIN purchase_order_items poi ON poi.id = di.purchase_order_item_id AND poi.organization_id = di.organization_id
                    WHERE d.purchase_order_id = :po2 AND di.organization_id = :org2) AS received_total'
            );
            $poTotals->execute([
                'po1' => $purchaseOrderId, 'org1' => $organizationId,
                'po2' => $purchaseOrderId, 'org2' => $organizationId,
            ]);
            $totals = $poTotals->fetch(PDO::FETCH_ASSOC);
            $poStatus = self::compare((string) $totals['received_total'], (string) $totals['ordered_total']) >= 0
                ? 'received' : 'partially_received';
            $db->prepare(
                'UPDATE purchase_orders SET status = :status, updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org'
            )->execute(['status' => $poStatus, 'id' => $purchaseOrderId, 'org' => $organizationId]);

            AuditLogger::record($organizationId, $membershipId, 'delivery.received',
                'delivery', $deliveryId, null,
                [
                    'purchase_order_id' => $purchaseOrderId, 'delivery_number' => $deliveryNumber,
                    'line_count' => count($items), 'purchase_order_status' => $poStatus,
                ]);
            $db->commit();
            return ['delivery_id' => $deliveryId, 'delivery_number' => $deliveryNumber, 'purchase_order_status' => $poStatus];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (Database::isRetryableTransactionError($exception) && $this->deadlockRetryDepth < 2) {
                $this->deadlockRetryDepth++;
                Database::pauseBeforeTransactionRetry($this->deadlockRetryDepth);
                try {
                    return $this->receive(
                        $membershipId, $organizationId, $purchaseOrderId, $receivingLocationId,
                        $items, $deliveryNumber, $receivedAt, $note, $idempotencyKey
                    );
                } finally {
                    $this->deadlockRetryDepth--;
                }
            }
            throw $exception;
        }
    }

    /**
     * List outstanding supplier orders and their still-unreceived demand allocations.
     * Receiving users only see orders whose every destination location is accessible.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listReceivable(string $membershipId, string $organizationId): array
    {
        if (!Authorization::allows($membershipId, $organizationId, 'delivery.receive')) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to view receivable orders.');
        }
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT po.id, po.order_number, po.status, po.expected_delivery_at,
                    s.name AS supplier_name,
                    poi.id AS item_id, poi.quantity, poi.unit_id, u.symbol AS unit_symbol,
                    p.name AS product_name, p.sku,
                    poa.requisition_item_id, poa.allocated_quantity,
                    ri.status AS demand_status, r.request_number, r.location_id, l.name AS location_name
             FROM purchase_orders po
             INNER JOIN suppliers s ON s.id = po.supplier_id AND s.organization_id = po.organization_id
             INNER JOIN purchase_order_items poi ON poi.purchase_order_id = po.id AND poi.organization_id = po.organization_id
             INNER JOIN products p ON p.id = poi.product_id AND p.organization_id = poi.organization_id
             INNER JOIN units_of_measure u ON u.id = poi.unit_id
             INNER JOIN purchase_order_allocations poa ON poa.purchase_order_item_id = poi.id AND poa.organization_id = poi.organization_id
             INNER JOIN requisition_items ri ON ri.id = poa.requisition_item_id AND ri.organization_id = poa.organization_id
             INNER JOIN requisitions r ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
             INNER JOIN locations l ON l.id = r.location_id AND l.organization_id = r.organization_id
             WHERE po.organization_id = :org
               AND po.status IN (\'ordered\', \'partially_received\')
             ORDER BY po.created_at DESC, po.order_number, p.name, l.name'
        );
        $query->execute(['org' => $organizationId]);
        $orders = [];
        $allAccessible = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $poId = (string) $row['id'];
            $allAccessible[$poId] = ($allAccessible[$poId] ?? true)
                && Authorization::canAccessLocation($membershipId, $organizationId, (string) $row['location_id']);
            if (!isset($orders[$poId])) {
                $orders[$poId] = [
                    'id' => $poId, 'order_number' => $row['order_number'],
                    'status' => $row['status'], 'supplier_name' => $row['supplier_name'],
                    'expected_delivery_at' => $row['expected_delivery_at'], 'items' => [],
                ];
            }
            $itemId = (string) $row['item_id'];
            if (!isset($orders[$poId]['items'][$itemId])) {
                $orders[$poId]['items'][$itemId] = [
                    'id' => $itemId, 'product_name' => $row['product_name'], 'sku' => $row['sku'],
                    'quantity' => $row['quantity'], 'unit_id' => $row['unit_id'],
                    'unit_symbol' => $row['unit_symbol'], 'allocations' => [],
                ];
            }
            $orders[$poId]['items'][$itemId]['allocations'][] = [
                'requisition_item_id' => $row['requisition_item_id'],
                'allocated_quantity' => $row['allocated_quantity'],
                'request_number' => $row['request_number'],
                'location_id' => $row['location_id'],
                'location_name' => $row['location_name'],
            ];
        }
        foreach ($orders as $id => &$order) {
            if (!$allAccessible[$id]) {
                unset($orders[$id]);
                continue;
            }
            foreach ($order['items'] as $itemId => &$item) {
                $received = $db->prepare(
                    'SELECT CAST(COALESCE(SUM(received_quantity),0) AS DECIMAL(18,4))
                     FROM delivery_items WHERE purchase_order_item_id = :item AND organization_id = :org'
                );
                $received->execute(['item' => $itemId, 'org' => $organizationId]);
                $item['already_received'] = (string) $received->fetchColumn();
                $item['remaining_quantity'] = self::subtract((string) $item['quantity'], $item['already_received']);
                foreach ($item['allocations'] as &$allocation) {
                    $receivedAllocation = $db->prepare(
                        'SELECT CAST(COALESCE(SUM(da.allocated_received_quantity),0) AS DECIMAL(18,4))
                         FROM delivery_allocations da
                         INNER JOIN delivery_items di ON di.id = da.delivery_item_id AND di.organization_id = da.organization_id
                         WHERE di.purchase_order_item_id = :po_item
                           AND da.requisition_item_id = :req_item AND da.organization_id = :org'
                    );
                    $receivedAllocation->execute([
                        'po_item' => $itemId, 'req_item' => $allocation['requisition_item_id'], 'org' => $organizationId,
                    ]);
                    $allocation['already_received'] = (string) $receivedAllocation->fetchColumn();
                    $allocation['remaining_quantity'] = self::subtract(
                        (string) $allocation['allocated_quantity'], $allocation['already_received']
                    );
                }
                unset($allocation);
            }
            unset($item);
            $order['items'] = array_values($order['items']);
        }
        unset($order);
        return array_values($orders);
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

    private static function add(string $left, string $right): string
    {
        return Decimal::add($left, $right);
    }

    private static function subtract(string $left, string $right): string
    {
        return Decimal::subtract($left, $right);
    }

    private static function compare(string $left, string $right): int
    {
        return Decimal::compare($left, $right);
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
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new CodedInvalidArgumentException('delivery.error.received_at_format', 'Received-at must use YYYY-MM-DD HH:MM:SS.');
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
