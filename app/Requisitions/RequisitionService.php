<?php
declare(strict_types=1);

namespace Procura\Requisitions;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use PDO;
use PDOException;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use Procura\Core\Decimal;
use RuntimeException;
use Procura\Core\CodedRuntimeException;

final class RequisitionService
{
    private int $deadlockRetryDepth = 0;

    private const ACTIVE_STATUSES = ['requested', 'ordered_pending_delivery', 'on_hold'];

    /**
     * Create one location requisition. Duplicate detection is serialized per
     * organization/location/product so simultaneous requests cannot race.
     *
     * @param array<int,array{product_id:string,quantity:string|int,unit_id:string,selected_supplier_id?:?string,note?:?string}> $lines
     * @return array{requisition_id:string,request_number:string,item_ids:array<int,string>}
     */
    public function create(
        string $membershipId,
        string $organizationId,
        string $locationId,
        array $lines,
        ?string $note = null
    ): array {
        $this->authorize($membershipId, $organizationId, 'requisition.create');
        if (!Authorization::canAccessLocation($membershipId, $organizationId, $locationId)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this location.');
        }
        if ($lines === [] || count($lines) > 100) {
            throw new CodedInvalidArgumentException('requisition.error.line_count', 'A requisition must contain between 1 and 100 lines.');
        }
        $note = self::nullableText($note, 2000, 'Requisition note');

        $normalized = [];
        $seenProducts = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new CodedInvalidArgumentException('requisition.error.line_invalid', 'Invalid requisition line.');
            }
            $productId = trim((string) ($line['product_id'] ?? ''));
            $unitId = trim((string) ($line['unit_id'] ?? ''));
            $quantity = self::quantity($line['quantity'] ?? null);
            $supplierId = self::nullableText(isset($line['selected_supplier_id']) ? (string) $line['selected_supplier_id'] : null, 36, 'Supplier');
            $lineNote = self::nullableText(isset($line['note']) ? (string) $line['note'] : null, 500, 'Line note');
            if ($productId === '' || $unitId === '') {
                throw new CodedInvalidArgumentException('requisition.error.product_unit_required', 'Product and unit are required.');
            }
            if (isset($seenProducts[$productId])) {
                throw new CodedInvalidArgumentException('requisition.error.duplicate_product', 'A requisition cannot contain the same product twice.');
            }
            $seenProducts[$productId] = true;
            $normalized[] = [
                'product_id' => $productId, 'unit_id' => $unitId,
                'quantity' => $quantity, 'supplier_id' => $supplierId, 'note' => $lineNote,
            ];
        }

        $db = Database::connection();
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        try {
            $this->assertActiveLocation($db, $organizationId, $locationId);
            foreach ($normalized as $line) {
                $this->lockDemandKey($db, $organizationId, $locationId, $line['product_id']);
                $this->validateLineReferences($db, $organizationId, $line);
                $duplicate = $db->prepare(
                    'SELECT ri.id, ri.requested_quantity, ri.selected_supplier_id, ri.status,
                            r.request_number, r.requested_at
                     FROM requisition_items ri
                     INNER JOIN requisitions r
                       ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                     WHERE ri.organization_id = :organization_id
                       AND r.location_id = :location_id
                       AND ri.product_id = :product_id
                       AND ri.status IN (\'requested\', \'ordered_pending_delivery\', \'on_hold\')
                     ORDER BY r.requested_at DESC
                     LIMIT 1 FOR UPDATE'
                );
                $duplicate->execute([
                    'organization_id' => $organizationId,
                    'location_id' => $locationId,
                    'product_id' => $line['product_id'],
                ]);
                $existing = $duplicate->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    throw new DuplicateDemandException($existing);
                }
            }

            $requisitionId = self::uuid();
            $requestNumber = 'REQ-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $db->prepare(
                'INSERT INTO requisitions
                 (id, organization_id, location_id, requested_by_membership_id, request_number, requested_at, note, created_at, updated_at)
                 VALUES (:id, :org, :location, :member, :number, UTC_TIMESTAMP(), :note, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([
                'id' => $requisitionId, 'org' => $organizationId, 'location' => $locationId,
                'member' => $membershipId, 'number' => $requestNumber, 'note' => $note,
            ]);

            $itemIds = [];
            $insert = $db->prepare(
                'INSERT INTO requisition_items
                 (id, organization_id, requisition_id, product_id, requested_quantity, unit_id,
                  selected_supplier_id, status, note, created_at, updated_at)
                 VALUES (:id, :org, :requisition, :product, :quantity, :unit, :supplier,
                         \'requested\', :note, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            foreach ($normalized as $line) {
                $itemId = self::uuid();
                $insert->execute([
                    'id' => $itemId, 'org' => $organizationId, 'requisition' => $requisitionId,
                    'product' => $line['product_id'], 'quantity' => $line['quantity'],
                    'unit' => $line['unit_id'], 'supplier' => $line['supplier_id'], 'note' => $line['note'],
                ]);
                $db->prepare(
                    'INSERT INTO requisition_status_history
                     (id, organization_id, requisition_item_id, from_status, to_status,
                      changed_by_membership_id, changed_at)
                     VALUES (:id, :org, :item, NULL, \'requested\', :member, UTC_TIMESTAMP())'
                )->execute(['id' => self::uuid(), 'org' => $organizationId, 'item' => $itemId, 'member' => $membershipId]);
                $itemIds[] = $itemId;
            }

            AuditLogger::record($organizationId, $membershipId, 'requisition.created', 'requisition',
                $requisitionId, null, ['request_number' => $requestNumber, 'location_id' => $locationId, 'line_count' => count($itemIds)]);
            $db->commit();
            return ['requisition_id' => $requisitionId, 'request_number' => $requestNumber, 'item_ids' => $itemIds];
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            if (Database::isRetryableTransactionError($exception) && $this->deadlockRetryDepth < 2) {
                $this->deadlockRetryDepth++;
                Database::pauseBeforeTransactionRetry($this->deadlockRetryDepth);
                try {
                    return $this->create($membershipId, $organizationId, $locationId, $lines, $note);
                } finally {
                    $this->deadlockRetryDepth--;
                }
            }
            throw $exception;
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function listVisible(string $membershipId, string $organizationId, ?string $locationId = null): array
    {
        $own = Authorization::allows($membershipId, $organizationId, 'requisition.view_own');
        $locationView = Authorization::allows($membershipId, $organizationId, 'requisition.view_location');
        if (!$own && !$locationView) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to view requisitions.');
        }
        if ($locationId !== null && !Authorization::canAccessLocation($membershipId, $organizationId, $locationId)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this location.');
        }
        $sql = 'SELECT r.id AS requisition_id, r.request_number, r.location_id, l.name AS location_name,
                       r.requested_by_membership_id, r.requested_at, r.note AS requisition_note,
                       ri.id AS item_id, ri.product_id, p.sku, p.name AS product_name,
                       ri.requested_quantity, ri.unit_id, u.symbol AS unit_symbol,
                       ri.selected_supplier_id, s.name AS supplier_name, ri.status, ri.hold_reason_code, ri.hold_note, ri.note
                FROM requisitions r
                INNER JOIN locations l ON l.id = r.location_id AND l.organization_id = r.organization_id
                INNER JOIN requisition_items ri ON ri.requisition_id = r.id AND ri.organization_id = r.organization_id
                INNER JOIN products p ON p.id = ri.product_id AND p.organization_id = ri.organization_id
                INNER JOIN units_of_measure u ON u.id = ri.unit_id
                LEFT JOIN suppliers s ON s.id = ri.selected_supplier_id AND s.organization_id = ri.organization_id
                WHERE r.organization_id = :org';
        $params = ['org' => $organizationId];
        if ($locationId !== null) {
            $sql .= ' AND r.location_id = :location';
            $params['location'] = $locationId;
        } elseif (!$locationView) {
            $sql .= ' AND r.requested_by_membership_id = :member';
            $params['member'] = $membershipId;
        } else {
            $sql .= ' AND (
                        EXISTS (SELECT 1 FROM memberships scope_membership
                                WHERE scope_membership.id = :scope_member
                                  AND scope_membership.organization_id = r.organization_id
                                  AND scope_membership.status = "active"
                                  AND scope_membership.location_access_scope = "all")
                        OR EXISTS (SELECT 1 FROM membership_location_access mla
                                   WHERE mla.organization_id = r.organization_id
                                     AND mla.membership_id = :assigned_member
                                     AND mla.location_id = r.location_id)
                      )';
            $params['scope_member'] = $membershipId;
            $params['assigned_member'] = $membershipId;
        }
        $sql .= ' ORDER BY r.requested_at DESC, r.request_number DESC, p.name ASC';
        $query = Database::connection()->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Procurement worklist: active demand across every location assigned to
     * this membership. One row per requisition line; the UI can aggregate
     * product totals without losing the source location and demand reference.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listProcurementWorklist(string $membershipId, string $organizationId): array
    {
        if (!Authorization::allows($membershipId, $organizationId, 'requisition.view_location')
            || !Authorization::allows($membershipId, $organizationId, 'purchase_order.manage')) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized to view the procurement worklist.');
        }

        $query = Database::connection()->prepare(
            'SELECT ri.id AS item_id, r.id AS requisition_id, r.request_number,
                    r.requested_at, r.note AS requisition_note,
                    l.id AS location_id, l.name AS location_name,
                    p.id AS product_id, p.sku, p.name AS product_name,
                    ri.requested_quantity, ri.unit_id, u.symbol AS unit_symbol,
                    COALESCE(ri.selected_supplier_id, mapped.supplier_id) AS selected_supplier_id,
                    s.name AS selected_supplier_name,
                    CASE WHEN ri.selected_supplier_id IS NOT NULL THEN \'explicit\'
                         WHEN mapped.supplier_id IS NOT NULL THEN \'product_mapping\'
                         WHEN COALESCE(mapped.active_mapping_count, 0) > 1 THEN \'ambiguous\'
                         ELSE \'unassigned\' END AS supplier_selection_source,
                    ri.status, ri.hold_reason_code, ri.hold_note, ri.note AS item_note,
                    COALESCE(alloc.draft_quantity, 0) AS draft_quantity,
                    COALESCE(alloc.ordered_quantity, 0) AS ordered_quantity,
                    CAST(ri.requested_quantity - COALESCE(alloc.allocated_quantity, 0) AS DECIMAL(18,4)) AS remaining_quantity,
                    COALESCE(received.received_quantity, 0) AS received_quantity
             FROM requisition_items ri
             INNER JOIN requisitions r
               ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
             INNER JOIN locations l
               ON l.id = r.location_id AND l.organization_id = r.organization_id
             INNER JOIN products p
               ON p.id = ri.product_id AND p.organization_id = ri.organization_id
             INNER JOIN units_of_measure u ON u.id = ri.unit_id
             LEFT JOIN (
                 SELECT ps.product_id, ps.organization_id, COUNT(*) AS active_mapping_count,
                        CASE
                          WHEN SUM(CASE WHEN ps.is_preferred = 1 THEN 1 ELSE 0 END) = 1
                            THEN MAX(CASE WHEN ps.is_preferred = 1 THEN ps.supplier_id ELSE NULL END)
                          WHEN COUNT(*) = 1 THEN MAX(ps.supplier_id)
                          ELSE NULL
                        END AS supplier_id
                 FROM product_suppliers ps
                 INNER JOIN suppliers active_supplier
                   ON active_supplier.id = ps.supplier_id
                  AND active_supplier.organization_id = ps.organization_id
                  AND active_supplier.is_active = 1
                 WHERE ps.is_active = 1
                 GROUP BY ps.organization_id, ps.product_id
             ) mapped
               ON mapped.product_id = ri.product_id
              AND mapped.organization_id = ri.organization_id
             LEFT JOIN suppliers s
               ON s.id = COALESCE(ri.selected_supplier_id, mapped.supplier_id)
              AND s.organization_id = ri.organization_id
             LEFT JOIN (
                 SELECT poa.requisition_item_id, poa.organization_id,
                        SUM(CASE WHEN po.status = \'draft\' THEN poa.allocated_quantity ELSE 0 END) AS draft_quantity,
                        SUM(CASE WHEN po.status IN (\'ordered\', \'partially_received\', \'received\') THEN poa.allocated_quantity ELSE 0 END) AS ordered_quantity,
                        SUM(CASE WHEN po.status <> \'cancelled\' THEN poa.allocated_quantity ELSE 0 END) AS allocated_quantity
                 FROM purchase_order_allocations poa
                 INNER JOIN purchase_order_items poi
                   ON poi.id = poa.purchase_order_item_id AND poi.organization_id = poa.organization_id
                 INNER JOIN purchase_orders po
                   ON po.id = poi.purchase_order_id AND po.organization_id = poi.organization_id
                 GROUP BY poa.requisition_item_id, poa.organization_id
             ) alloc ON alloc.requisition_item_id = ri.id AND alloc.organization_id = ri.organization_id
             LEFT JOIN (
                 SELECT requisition_item_id, organization_id,
                        SUM(allocated_received_quantity) AS received_quantity
                 FROM delivery_allocations
                 GROUP BY requisition_item_id, organization_id
             ) received ON received.requisition_item_id = ri.id AND received.organization_id = ri.organization_id
             WHERE ri.organization_id = :org
               AND ri.status IN (\'requested\', \'ordered_pending_delivery\', \'on_hold\', \'delivered\')
               AND (
                   EXISTS (
                       SELECT 1 FROM memberships scope_membership
                       WHERE scope_membership.id = :scope_member
                         AND scope_membership.organization_id = r.organization_id
                         AND scope_membership.status = \'active\'
                         AND scope_membership.location_access_scope = \'all\'
                   )
                   OR EXISTS (
                       SELECT 1 FROM membership_location_access mla
                       WHERE mla.organization_id = r.organization_id
                         AND mla.membership_id = :assigned_member
                         AND mla.location_id = r.location_id
                   )
               )
             ORDER BY p.name ASC, r.requested_at ASC, l.name ASC'
        );
        $query->execute(['org' => $organizationId, 'scope_member' => $membershipId, 'assigned_member' => $membershipId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Request an increase against an existing active line. Approval is a
     * separate action by a different membership with dedicated permission.
     */
    public function requestAdditionalQuantity(
        string $requesterMembershipId,
        string $organizationId,
        string $itemId,
        string|int $increment,
        string $reason
    ): string {
        $this->authorize($requesterMembershipId, $organizationId, 'requisition.create');
        $increment = self::quantity($increment);
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) {
            throw new CodedInvalidArgumentException('requisition.error.reason_required', 'A reason of 1 to 500 characters is required.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT ri.requested_quantity, ri.status, r.location_id
                 FROM requisition_items ri
                 INNER JOIN requisitions r ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                 WHERE ri.id = :item AND ri.organization_id = :org FOR UPDATE'
            );
            $find->execute(['item' => $itemId, 'org' => $organizationId]);
            $line = $find->fetch(PDO::FETCH_ASSOC);
            if (!$line || !in_array($line['status'], self::ACTIVE_STATUSES, true)) {
                throw new CodedInvalidArgumentException('requisition.error.increase_active_only', 'Only active requisition lines can be increased.');
            }
            if (!Authorization::canAccessLocation($requesterMembershipId, $organizationId, (string) $line['location_id'])) {
                throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this location.');
            }

            $pending = $db->prepare(
                'SELECT id FROM requisition_quantity_adjustments
                 WHERE requisition_item_id = :item AND organization_id = :org AND status = \'pending\'
                 LIMIT 1 FOR UPDATE'
            );
            $pending->execute(['item' => $itemId, 'org' => $organizationId]);
            if ($pending->fetchColumn() !== false) {
                throw new CodedInvalidArgumentException('requisition.error.increase_pending', 'A quantity increase is already awaiting approval.');
            }

            $previous = (string) $line['requested_quantity'];
            $resulting = self::addQuantities($previous, $increment);
            $adjustmentId = self::uuid();
            $db->prepare(
                'INSERT INTO requisition_quantity_adjustments
                 (id, organization_id, requisition_item_id, requested_by_membership_id,
                  approved_by_membership_id, previous_quantity, increment_quantity,
                  resulting_quantity, status, reason, created_at)
                 VALUES (:id, :org, :item, :requester, NULL, :previous, :increment,
                         :resulting, \'pending\', :reason, UTC_TIMESTAMP())'
            )->execute([
                'id' => $adjustmentId, 'org' => $organizationId, 'item' => $itemId,
                'requester' => $requesterMembershipId, 'previous' => $previous,
                'increment' => $increment, 'resulting' => $resulting, 'reason' => $reason,
            ]);
            AuditLogger::record($organizationId, $requesterMembershipId,
                'requisition.quantity_increase.requested', 'requisition_item', $itemId,
                ['requested_quantity' => $previous],
                ['adjustment_id' => $adjustmentId, 'increment' => $increment, 'resulting_quantity' => $resulting, 'reason' => $reason]);
            $db->commit();
            return $adjustmentId;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    public function approveAdditionalQuantity(
        string $approverMembershipId,
        string $organizationId,
        string $adjustmentId
    ): void {
        $this->decideAdditionalQuantity($approverMembershipId, $organizationId, $adjustmentId, true);
    }

    public function rejectAdditionalQuantity(
        string $approverMembershipId,
        string $organizationId,
        string $adjustmentId,
        string $reason
    ): void {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) {
            throw new CodedInvalidArgumentException('requisition.error.rejection_reason', 'A rejection reason of 1 to 500 characters is required.');
        }
        $this->decideAdditionalQuantity($approverMembershipId, $organizationId, $adjustmentId, false, $reason);
    }

    private function decideAdditionalQuantity(
        string $approverMembershipId,
        string $organizationId,
        string $adjustmentId,
        bool $approve,
        ?string $decisionReason = null
    ): void {
        $this->authorize($approverMembershipId, $organizationId, 'requisition.quantity_override');
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT a.*, ri.requested_quantity AS current_quantity, ri.status AS item_status,
                        r.location_id
                 FROM requisition_quantity_adjustments a
                 INNER JOIN requisition_items ri
                   ON ri.id = a.requisition_item_id AND ri.organization_id = a.organization_id
                 INNER JOIN requisitions r
                   ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                 WHERE a.id = :id AND a.organization_id = :org FOR UPDATE'
            );
            $find->execute(['id' => $adjustmentId, 'org' => $organizationId]);
            $adjustment = $find->fetch(PDO::FETCH_ASSOC);
            if (!$adjustment || $adjustment['status'] !== 'pending') {
                throw new CodedInvalidArgumentException('requisition.error.adjustment_not_found', 'Pending quantity adjustment not found.');
            }
            if ($adjustment['requested_by_membership_id'] === $approverMembershipId) {
                throw new CodedRuntimeException('requisition.error.self_approval', 'The requester cannot approve their own quantity increase.');
            }
            if (!Authorization::canAccessLocation($approverMembershipId, $organizationId, (string) $adjustment['location_id'])) {
                throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this location.');
            }

            if ($approve) {
                if (!in_array($adjustment['item_status'], self::ACTIVE_STATUSES, true)
                    || (string) $adjustment['current_quantity'] !== (string) $adjustment['previous_quantity']) {
                    throw new CodedInvalidArgumentException('requisition.error.line_changed', 'The requisition line changed; submit a new quantity request.');
                }
                $db->prepare(
                    'UPDATE requisition_items SET requested_quantity = :quantity, updated_at = UTC_TIMESTAMP()
                     WHERE id = :item AND organization_id = :org'
                )->execute([
                    'quantity' => $adjustment['resulting_quantity'],
                    'item' => $adjustment['requisition_item_id'], 'org' => $organizationId,
                ]);
                $status = 'approved';
                $action = 'requisition.quantity_increase.approved';
            } else {
                $status = 'rejected';
                $action = 'requisition.quantity_increase.rejected';
            }

            $db->prepare(
                'UPDATE requisition_quantity_adjustments
                 SET status = :status, approved_by_membership_id = :approver, approved_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :org AND status = \'pending\''
            )->execute([
                'status' => $status, 'approver' => $approverMembershipId,
                'id' => $adjustmentId, 'org' => $organizationId,
            ]);
            AuditLogger::record($organizationId, $approverMembershipId, $action,
                'requisition_item', (string) $adjustment['requisition_item_id'],
                ['requested_quantity' => $adjustment['previous_quantity']],
                [
                    'adjustment_id' => $adjustmentId, 'status' => $status,
                    'requested_by' => $adjustment['requested_by_membership_id'],
                    'approved_by' => $approverMembershipId,
                    'increment' => $adjustment['increment_quantity'],
                    'resulting_quantity' => $adjustment['resulting_quantity'],
                    'reason' => $adjustment['reason'],
                    'decision_reason' => $decisionReason,
                ]);
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    private static function addQuantities(string $left, string $right): string
    {
        return Decimal::add($left, $right);
    }

    public function placeOnHold(
        string $membershipId,
        string $organizationId,
        string $itemId,
        string $reasonCode,
        string $note
    ): void {
        $this->changeHoldState($membershipId, $organizationId, $itemId, 'on_hold', $reasonCode, $note);
    }

    public function releaseHold(string $membershipId, string $organizationId, string $itemId): void
    {
        $this->changeHoldState($membershipId, $organizationId, $itemId, 'requested', null, null);
    }

    private function changeHoldState(
        string $membershipId, string $organizationId, string $itemId,
        string $target, ?string $reasonCode, ?string $note
    ): void {
        $this->authorize($membershipId, $organizationId, 'requisition.manage_location');
        if ($target === 'on_hold') {
            $reasonCode = trim((string) $reasonCode);
            $note = self::nullableText($note, 500, 'Hold note');
            if ($reasonCode === '' || strlen($reasonCode) > 60 || $note === null) {
                throw new CodedInvalidArgumentException('requisition.error.hold_reason_required', 'A hold reason code and explanatory note are required.');
            }
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                'SELECT ri.id, ri.status, ri.hold_reason_code, ri.hold_note, r.location_id
                 FROM requisition_items ri
                 INNER JOIN requisitions r ON r.id = ri.requisition_id AND r.organization_id = ri.organization_id
                 WHERE ri.id = :item AND ri.organization_id = :org FOR UPDATE'
            );
            $find->execute(['item' => $itemId, 'org' => $organizationId]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            if (!$row) { throw new CodedInvalidArgumentException('requisition.error.item_not_found', 'Requisition item not found.'); }
            if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $row['location_id'])) {
                throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this location.');
            }
            if ($target === 'on_hold' && $row['status'] !== 'requested') {
                throw new CodedInvalidArgumentException('requisition.error.hold_requested_only', 'Only requested items can be put on hold.');
            }
            if ($target === 'requested' && $row['status'] !== 'on_hold') {
                throw new CodedInvalidArgumentException('requisition.error.release_on_hold_only', 'Only on-hold items can be released.');
            }
            $db->prepare(
                'UPDATE requisition_items SET status = :status, hold_reason_code = :reason,
                 hold_note = :note, updated_at = UTC_TIMESTAMP()
                 WHERE id = :item AND organization_id = :org'
            )->execute(['status' => $target, 'reason' => $reasonCode, 'note' => $note, 'item' => $itemId, 'org' => $organizationId]);
            $db->prepare(
                'INSERT INTO requisition_status_history
                 (id, organization_id, requisition_item_id, from_status, to_status, reason_code, note, changed_by_membership_id, changed_at)
                 VALUES (:id, :org, :item, :from_status, :to_status, :reason, :note, :member, UTC_TIMESTAMP())'
            )->execute([
                'id' => self::uuid(), 'org' => $organizationId, 'item' => $itemId,
                'from_status' => $row['status'], 'to_status' => $target, 'reason' => $reasonCode,
                'note' => $note, 'member' => $membershipId,
            ]);
            AuditLogger::record($organizationId, $membershipId, 'requisition.status.changed', 'requisition_item',
                $itemId, ['status' => $row['status']], ['status' => $target, 'reason_code' => $reasonCode, 'note' => $note]);
            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $exception;
        }
    }

    private function validateLineReferences(PDO $db, string $organizationId, array $line): void
    {
        $product = $db->prepare(
            'SELECT base_unit_id FROM products WHERE id = :id AND organization_id = :org AND is_active = 1'
        );
        $product->execute(['id' => $line['product_id'], 'org' => $organizationId]);
        $baseUnit = $product->fetchColumn();
        if ($baseUnit === false) { throw new CodedInvalidArgumentException('common.error.product_inactive', 'Product is not active in this organization.'); }
        if (!hash_equals((string) $baseUnit, $line['unit_id'])) {
            throw new CodedInvalidArgumentException('requisition.error.base_unit_mismatch', 'Requisition unit must match the product base unit.');
        }
        if ($line['supplier_id'] !== null) {
            $supplier = $db->prepare('SELECT id FROM suppliers WHERE id = :id AND organization_id = :org AND is_active = 1');
            $supplier->execute(['id' => $line['supplier_id'], 'org' => $organizationId]);
            if ($supplier->fetchColumn() === false) { throw new CodedInvalidArgumentException('import.error.supplier_inactive', 'Selected supplier is not active in this organization.'); }
        }
    }

    private function lockDemandKey(PDO $db, string $organizationId, string $locationId, string $productId): void
    {
        $db->prepare(
            'INSERT IGNORE INTO requisition_demand_locks (organization_id, location_id, product_id, created_at)
             VALUES (:org, :location, :product, UTC_TIMESTAMP())'
        )->execute(['org' => $organizationId, 'location' => $locationId, 'product' => $productId]);
        $lock = $db->prepare(
            'SELECT product_id FROM requisition_demand_locks
             WHERE organization_id = :org AND location_id = :location AND product_id = :product FOR UPDATE'
        );
        $lock->execute(['org' => $organizationId, 'location' => $locationId, 'product' => $productId]);
        if ($lock->fetchColumn() === false) { throw new CodedRuntimeException('common.error.generic', 'Could not lock requisition demand key.'); }
    }

    private function assertActiveLocation(PDO $db, string $organizationId, string $locationId): void
    {
        $query = $db->prepare('SELECT id FROM locations WHERE id = :id AND organization_id = :org AND is_active = 1');
        $query->execute(['id' => $locationId, 'org' => $organizationId]);
        if ($query->fetchColumn() === false) { throw new CodedInvalidArgumentException('common.error.location_inactive', 'Location is not active in this organization.'); }
    }

    private function authorize(string $membershipId, string $organizationId, string $permission): void
    {
        if (!Authorization::allows($membershipId, $organizationId, $permission)) {
            throw new CodedRuntimeException('common.error.forbidden', 'You are not authorized for this requisition operation.');
        }
    }

    private static function quantity(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new CodedInvalidArgumentException('common.error.quantity_numeric', 'Quantity must be numeric.');
        }
        $raw = trim((string) $value);
        if (!preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,4})?$/', $raw) || !Decimal::isPositive($raw)) {
            throw new CodedInvalidArgumentException('common.error.quantity_precision', 'Quantity must be greater than zero with at most four decimal places.');
        }
        return Decimal::format(Decimal::normalize($raw));
    }

    private static function nullableText(?string $value, int $max, string $label): ?string
    {
        if ($value === null) { return null; }
        $value = trim($value);
        if ($value === '') { return null; }
        if (strlen($value) > $max) { throw new CodedInvalidArgumentException('common.error.validation', $label . ' is too long.'); }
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
