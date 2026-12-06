<?php
declare(strict_types=1);

namespace Procura\Admin;

use PDO;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\CodedRuntimeException;
use Procura\Core\Database;

/**
 * Organization-scoped removal of test procurement documents.
 *
 * Catalog, categories, suppliers, supplier mappings, demand locks and audit
 * history are intentionally retained.
 */
final class OperationalDataCleanupService
{
    private const TABLES = [
        'requisitions' => 'requisitions',
        'requisition_items' => 'requisition_items',
        'requisition_status_history' => 'requisition_status_history',
        'requisition_quantity_adjustments' => 'requisition_quantity_adjustments',
        'purchase_orders' => 'purchase_orders',
        'purchase_order_items' => 'purchase_order_items',
        'purchase_order_allocations' => 'purchase_order_allocations',
        'deliveries' => 'deliveries',
        'delivery_items' => 'delivery_items',
        'delivery_allocations' => 'delivery_allocations',
    ];

    public static function canManage(string $membershipId, string $organizationId): bool
    {
        if (!Authorization::isActiveMembership($membershipId, $organizationId)) {
            return false;
        }

        $query = Database::connection()->prepare(
            'SELECT 1
             FROM membership_roles mr
             INNER JOIN roles r
               ON r.id = mr.role_id AND r.organization_id = mr.organization_id
             WHERE mr.membership_id = :membership_id
               AND mr.organization_id = :organization_id
               AND r.code = "org_admin"
             LIMIT 1'
        );
        $query->execute([
            'membership_id' => $membershipId,
            'organization_id' => $organizationId,
        ]);

        return $query->fetchColumn() !== false;
    }

    /**
     * Counts all operational records in the active organization.
     *
     * @return array<string,int>
     */
    public function preview(string $membershipId, string $organizationId): array
    {
        $this->authorize($membershipId, $organizationId);

        $counts = [];
        foreach (self::TABLES as $key => $table) {
            $query = Database::connection()->prepare(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE organization_id = :organization_id'
            );
            $query->execute(['organization_id' => $organizationId]);
            $counts[$key] = (int) $query->fetchColumn();
        }

        return $counts;
    }

    /**
     * Permanently removes operational procurement documents in one transaction.
     * Append-only audit history is written after the dependent rows are removed.
     *
     * @return array<string,int> Counts captured immediately before deletion.
     */
    public function purge(
        string $membershipId,
        string $organizationId,
        string $confirmation
    ): array {
        $this->authorize($membershipId, $organizationId);

        if (!hash_equals('OBRISI NABAVNE PODATKE', trim($confirmation))) {
            throw new CodedRuntimeException(
                'admin.cleanup.confirmation_invalid',
                'Potvrda nije ispravna. Unesite tačno: OBRISI NABAVNE PODATKE.'
            );
        }

        $db = Database::connection();
        $db->beginTransaction();

        try {
            $organization = $db->prepare(
                'SELECT id FROM organizations WHERE id = :organization_id FOR UPDATE'
            );
            $organization->execute(['organization_id' => $organizationId]);
            if ($organization->fetchColumn() === false) {
                throw new CodedRuntimeException('common.error.forbidden', 'Organizacija nije dostupna.');
            }

            $counts = [];
            foreach (self::TABLES as $key => $table) {
                $query = $db->prepare(
                    'SELECT COUNT(*) FROM ' . $table . ' WHERE organization_id = :organization_id'
                );
                $query->execute(['organization_id' => $organizationId]);
                $counts[$key] = (int) $query->fetchColumn();
            }

            // Remove children first; every statement is organization-scoped.
            $deleteOrder = [
                'delivery_allocations',
                'delivery_items',
                'deliveries',
                'purchase_order_allocations',
                'purchase_order_items',
                'purchase_orders',
                'requisition_quantity_adjustments',
                'requisition_status_history',
                'requisition_items',
                'requisitions',
            ];

            foreach ($deleteOrder as $table) {
                $delete = $db->prepare(
                    'DELETE FROM ' . $table . ' WHERE organization_id = :organization_id'
                );
                $delete->execute(['organization_id' => $organizationId]);
            }

            AuditLogger::record(
                $organizationId,
                $membershipId,
                'admin.operational_data.purged',
                'organization',
                $organizationId,
                $counts,
                [
                    'scope' => 'procurement_operational_documents',
                    'catalog_preserved' => true,
                    'suppliers_preserved' => true,
                    'audit_history_preserved' => true,
                ]
            );

            $db->commit();
            return $counts;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private function authorize(string $membershipId, string $organizationId): void
    {
        if (!self::canManage($membershipId, $organizationId)) {
            throw new CodedRuntimeException(
                'common.error.forbidden',
                'Samo administrator organizacije može da očisti operativne nabavne podatke.'
            );
        }
    }
}
