<?php
declare(strict_types=1);

namespace Procura\Receiving;

use InvalidArgumentException;
use PDO;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Database;
use RuntimeException;
use Throwable;

/**
 * Delivery-note confirmation is deliberately separate from physical receipt.
 * A delegated stock entry remains outstanding until a person records completion.
 */
final class DeliveryConfirmationService
{
    public function confirm(
        string $membershipId,
        string $organizationId,
        string $deliveryId,
        bool $communicationNotified,
        string $stockEntryStatus,
        ?string $delegatedToMembershipId = null,
        ?string $stockEntryReference = null
    ): array {
        $this->authorize($membershipId, $organizationId);
        if (!$communicationNotified) {
            throw new InvalidArgumentException('Potvrdite da je obaveštenje poslato na kanal organizacije.');
        }
        if (!in_array($stockEntryStatus, ['entered', 'delegated'], true)) {
            throw new InvalidArgumentException('Izaberite da li je roba uneta ili je unos delegiran.');
        }
        $delegatedToMembershipId = trim((string) $delegatedToMembershipId) ?: null;
        $stockEntryReference = trim((string) $stockEntryReference) ?: null;
        if ($stockEntryReference !== null && strlen($stockEntryReference) > 120) {
            throw new InvalidArgumentException('Referenca knjiženja je predugačka.');
        }
        if ($stockEntryStatus === 'delegated' && $delegatedToMembershipId === null) {
            throw new InvalidArgumentException('Za delegirani unos izaberite odgovornu osobu.');
        }
        if ($stockEntryStatus === 'entered' && $delegatedToMembershipId !== null) {
            throw new InvalidArgumentException('Odgovorna osoba se bira samo kada se unos delegira.');
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $query = $db->prepare(
                'SELECT d.id, d.received_at, d.confirmed_at, d.stock_entry_status,
                        d.received_at_location_id, o.delivery_communication_channel
                 FROM deliveries d
                 INNER JOIN organizations o ON o.id = d.organization_id
                 WHERE d.id = :delivery AND d.organization_id = :org
                 FOR UPDATE'
            );
            $query->execute(['delivery' => $deliveryId, 'org' => $organizationId]);
            $delivery = $query->fetch(PDO::FETCH_ASSOC);
            if (!$delivery) {
                throw new InvalidArgumentException('Otpremnica nije pronađena u ovoj organizaciji.');
            }
            if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $delivery['received_at_location_id'])) {
                throw new RuntimeException('Nemate pristup lokaciji prijema ove otpremnice.');
            }
            if ($delivery['confirmed_at'] !== null) {
                throw new InvalidArgumentException('Potvrda otpremnice već postoji. Za završetak delegiranog unosa koristite posebnu akciju.');
            }
            if ($stockEntryStatus === 'delegated') {
                $assignee = $db->prepare(
                    'SELECT 1 FROM memberships m
                     INNER JOIN users u ON u.id = m.user_id
                     WHERE m.id = :member AND m.organization_id = :org
                       AND m.status = \'active\' AND u.is_active = 1'
                );
                $assignee->execute(['member' => $delegatedToMembershipId, 'org' => $organizationId]);
                if ($assignee->fetchColumn() === false) {
                    throw new InvalidArgumentException('Izabrana odgovorna osoba nije aktivan član ove organizacije.');
                }
            }

            $entered = $stockEntryStatus === 'entered';
            $update = $db->prepare(
                'UPDATE deliveries
                 SET communication_notified = 1,
                     stock_entry_status = :status,
                     stock_entered_at = ' . ($entered ? 'UTC_TIMESTAMP()' : 'NULL') . ',
                     stock_entered_by_membership_id = :entered_by,
                     stock_entry_reference = :reference,
                     stock_delegated_to_membership_id = :delegated_to,
                     confirmed_by_membership_id = :confirmed_by,
                     confirmed_at = UTC_TIMESTAMP()
                 WHERE id = :delivery AND organization_id = :org'
            );
            $update->execute([
                'status' => $stockEntryStatus,
                'entered_by' => $entered ? $membershipId : null,
                'reference' => $stockEntryReference,
                'delegated_to' => $delegatedToMembershipId,
                'confirmed_by' => $membershipId,
                'delivery' => $deliveryId,
                'org' => $organizationId,
            ]);
            AuditLogger::record(
                $organizationId,
                $membershipId,
                'delivery.confirmed',
                'delivery',
                $deliveryId,
                ['confirmed_at' => null, 'stock_entry_status' => $delivery['stock_entry_status']],
                [
                    'communication_notified' => true,
                    'communication_channel' => $delivery['delivery_communication_channel'],
                    'stock_entry_status' => $stockEntryStatus,
                    'delegated_to_membership_id' => $delegatedToMembershipId,
                    'stock_entry_reference' => $stockEntryReference,
                ]
            );
            $db->commit();
            return [
                'delivery_id' => $deliveryId,
                'communication_channel' => $delivery['delivery_communication_channel'],
                'stock_entry_status' => $stockEntryStatus,
                'confirmed_at' => gmdate('Y-m-d H:i:s'),
            ];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function markStockEntered(
        string $membershipId,
        string $organizationId,
        string $deliveryId,
        ?string $reference = null
    ): void {
        $this->authorize($membershipId, $organizationId);
        $reference = trim((string) $reference) ?: null;
        if ($reference !== null && strlen($reference) > 120) {
            throw new InvalidArgumentException('Referenca knjiženja je predugačka.');
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $query = $db->prepare(
                'SELECT stock_entry_status, stock_entered_at, received_at_location_id, stock_delegated_to_membership_id
                 FROM deliveries WHERE id = :delivery AND organization_id = :org FOR UPDATE'
            );
            $query->execute(['delivery' => $deliveryId, 'org' => $organizationId]);
            $delivery = $query->fetch(PDO::FETCH_ASSOC);
            if (!$delivery) {
                throw new InvalidArgumentException('Otpremnica nije pronađena u ovoj organizaciji.');
            }
            if (!Authorization::canAccessLocation($membershipId, $organizationId, (string) $delivery['received_at_location_id'])) {
                throw new RuntimeException('Nemate pristup lokaciji prijema ove otpremnice.');
            }
            if ($delivery['stock_entry_status'] !== 'delegated' || $delivery['stock_entered_at'] !== null) {
                throw new InvalidArgumentException('Samo delegirani, još nezavršeni unos može biti potvrđen.');
            }
            if (!is_string($delivery['stock_delegated_to_membership_id'] ?? null)
                || !hash_equals((string) $delivery['stock_delegated_to_membership_id'], $membershipId)) {
                throw new RuntimeException('Ova otpremnica je delegirana drugoj osobi. Samo zadužena osoba može potvrditi unos na stanje.');
            }
            $db->prepare(
                'UPDATE deliveries
                 SET stock_entry_status = \'entered\',
                     stock_entered_at = UTC_TIMESTAMP(),
                     stock_entered_by_membership_id = :member,
                     stock_entry_reference = COALESCE(:reference, stock_entry_reference),
                     stock_delegated_to_membership_id = NULL
                 WHERE id = :delivery AND organization_id = :org'
            )->execute([
                'member' => $membershipId, 'reference' => $reference,
                'delivery' => $deliveryId, 'org' => $organizationId,
            ]);
            AuditLogger::record(
                $organizationId,
                $membershipId,
                'delivery.stock_entry_completed',
                'delivery',
                $deliveryId,
                [
                    'stock_entry_status' => 'delegated',
                    'delegated_to_membership_id' => $delivery['stock_delegated_to_membership_id'],
                ],
                [
                    'stock_entry_status' => 'entered',
                    'delegated_to_membership_id' => null,
                    'stock_entered_by_membership_id' => $membershipId,
                    'stock_entry_reference' => $reference,
                ]
            );
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private function authorize(string $membershipId, string $organizationId): void
    {
        if (!Authorization::allows($membershipId, $organizationId, 'delivery.confirm')) {
            throw new RuntimeException('Nemate dozvolu za potvrdu otpremnice.');
        }
    }
}
