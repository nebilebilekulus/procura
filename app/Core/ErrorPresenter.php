<?php
declare(strict_types=1);

namespace Procura\Core;

use InvalidArgumentException;
use Procura\Requisitions\DuplicateDemandException;
use Throwable;

/**
 * Converts internal exceptions to safe, localized user messages.
 * Exception details are retained in server logs and never sent to the browser.
 */
final class ErrorPresenter
{
    private const MESSAGE_KEYS = [
        "Izričito izaberite da li je artikal aktivan." => "common.error.validation",
        "Izričito izaberite kategoriju ili bez kategorije." => "common.error.validation",
        "Izaberite XLSX fajl i proverite da li je upload uspešno završen." => "common.error.validation",
        "Maksimalna veličina fajla je 10 MB." => "common.error.validation",
        "Aktivan proizvod nije pronađen." => "common.error.not_found",
        "Nedostaje identifikator porudžbenice." => "common.error.validation",
        "Izaberite porudžbenicu, mesto prijema i najmanje jednu stavku." => "common.error.validation",
        "Porudžbenica nije dostupna za prijem." => "common.error.not_found",
        "Izabrana stavka nije validna ili je ponovljena." => "common.error.validation",
        "Izaberite dobavljača i najmanje jednu stavku." => "common.error.validation",
        "Izabrana stavka nije dostupna ili je ponovljena. Osvežite pregled." => "common.error.validation",
        "Stavka na čekanju ne može biti poručena." => "common.error.validation",
        "Nedostaje stavka trebovanja." => "common.error.validation",
        "Nepoznata promena statusa." => "common.error.validation",
        "Proverite stavke trebovanja." => "common.error.validation",
        "Neispravan izbor lokacija." => "common.error.validation",
        "Neispravan izbor privilegija." => "common.error.validation",
        "Neispravan izbor pravila lozinke." => "common.error.validation",
        "Izabrani jezik nije podržan." => "common.error.validation",
        "Neispravan izbor lokacija." => "common.error.validation",
        "Neispravan izbor privilegija." => "common.error.validation",
        "Neispravan izbor pravila lozinke." => "common.error.validation",
        "A requisition must contain between 1 and 100 lines." => "requisition.error.line_count",
        "Product and unit are required." => "requisition.error.product_unit_required",
        "A requisition cannot contain the same product twice." => "requisition.error.duplicate_product",
        "Only active requisition lines can be increased." => "requisition.error.increase_active_only",
        "A quantity increase is already awaiting approval." => "requisition.error.increase_pending",
        "A rejection reason of 1 to 500 characters is required." => "requisition.error.rejection_reason",
        "Pending quantity adjustment not found." => "requisition.error.adjustment_not_found",
        "The requester cannot approve their own quantity increase." => "requisition.error.self_approval",
        "The requisition line changed; submit a new quantity request." => "requisition.error.line_changed",
        "A hold reason code and explanatory note are required." => "requisition.error.hold_reason_required",
        "Only requested items can be put on hold." => "requisition.error.hold_requested_only",
        "Only on-hold items can be released." => "requisition.error.release_on_hold_only",
        "Quantity must be numeric." => "common.error.quantity_numeric",
        "Quantity must be greater than zero with at most four decimal places." => "common.error.quantity_precision",
        "A purchase order must contain between 1 and 100 lines." => "purchase_order.error.line_count",
        "Supplier is not active in this organization." => "purchase_order.error.supplier_inactive",
        "Each purchase order line needs a product, unit and at least one demand allocation." => "purchase_order.error.line_incomplete",
        "Product is not active in this organization." => "common.error.product_inactive",
        "Invalid unit price." => "purchase_order.error.unit_price_invalid",
        "Unit price must be a non-negative decimal with at most four decimal places." => "purchase_order.error.unit_price_precision",
        "Each demand line may appear only once per purchase order line." => "purchase_order.error.duplicate_allocation",
        "Allocation must match an active requisition line with the same product and base unit." => "purchase_order.error.allocation_mismatch",
        "Allocation exceeds the unallocated requested quantity." => "purchase_order.error.allocation_exceeded",
        "Purchase order line quantity must equal the sum of its demand allocations." => "purchase_order.error.allocation_total_mismatch",
        "Only a draft purchase order can be marked as ordered." => "purchase_order.error.order_draft_only",
        "A purchase order without demand allocations cannot be ordered." => "purchase_order.error.no_allocations",
        "A linked requisition line is no longer eligible for ordering." => "purchase_order.error.requisition_ineligible",
        "Only draft or sent purchase orders without recorded receipts can be cancelled." => "purchase_order.error.cancel_state",
        "Only the draft creator, procurement, finance or an organization admin may cancel this purchase order." => "purchase_order.error.cancel_forbidden",
        "Expected delivery must use YYYY-MM-DD HH:MM:SS." => "purchase_order.error.expected_delivery_format",
        "A delivery must contain between 1 and 100 purchase-order lines." => "delivery.error.line_count",
        "Purchase order was not found in this organization." => "delivery.error.order_not_found",
        "This idempotency key was already used with different delivery data." => "delivery.error.idempotency_conflict",
        "Only an ordered or partially received purchase order can be received." => "delivery.error.order_state",
        "Each delivery line needs a purchase-order item, unit and demand allocations." => "delivery.error.line_incomplete",
        "A purchase-order item may appear only once on a delivery note." => "delivery.error.duplicate_order_item",
        "Delivery line must reference a purchase-order item with the same unit." => "delivery.error.unit_mismatch",
        "Received quantity exceeds the outstanding purchase-order quantity." => "delivery.error.quantity_exceeds_order",
        "A requisition line may appear only once per delivery item." => "delivery.error.duplicate_requisition_line",
        "Received quantity must map to an ordered requisition line with the same product and unit." => "delivery.error.requisition_mapping",
        "Received quantity is not allocated to this requisition line on the selected purchase order." => "delivery.error.not_allocated",
        "Received allocation exceeds the quantity ordered for this requisition line." => "delivery.error.allocation_exceeds_order",
        "The sum of received allocations must equal the received quantity." => "delivery.error.allocation_total_mismatch",
        "Total received quantity exceeds the requisition quantity." => "delivery.error.requisition_quantity_exceeded",
        "Received-at must use YYYY-MM-DD HH:MM:SS." => "delivery.error.received_at_format",
        'Requisition unit must match the product base unit.' => 'requisition.error.base_unit_mismatch',
        'Base unit cannot be changed after the product has been used in a requisition or purchase order.' => 'products.error.base_unit_locked',
        'An active requisition already exists for this product and location.' => 'requisition.error.duplicate_demand',
    ];

    private const ALLOWED_CODES = [
        "requisition.error.line_count",
        "requisition.error.product_unit_required",
        "requisition.error.duplicate_product",
        "requisition.error.increase_active_only",
        "requisition.error.increase_pending",
        "requisition.error.rejection_reason",
        "requisition.error.adjustment_not_found",
        "requisition.error.self_approval",
        "requisition.error.line_changed",
        "requisition.error.hold_reason_required",
        "requisition.error.hold_requested_only",
        "requisition.error.release_on_hold_only",
        "common.error.quantity_numeric",
        "common.error.quantity_precision",
        "purchase_order.error.line_count",
        "purchase_order.error.supplier_inactive",
        "purchase_order.error.line_incomplete",
        "common.error.product_inactive",
        "purchase_order.error.unit_price_invalid",
        "purchase_order.error.unit_price_precision",
        "purchase_order.error.duplicate_allocation",
        "purchase_order.error.allocation_mismatch",
        "purchase_order.error.allocation_exceeded",
        "purchase_order.error.allocation_total_mismatch",
        "purchase_order.error.order_draft_only",
        "purchase_order.error.no_allocations",
        "purchase_order.error.requisition_ineligible",
        "purchase_order.error.cancel_state",
        "purchase_order.error.cancel_forbidden",
        "purchase_order.error.expected_delivery_format",
        "delivery.error.line_count",
        "delivery.error.order_not_found",
        "delivery.error.idempotency_conflict",
        "delivery.error.order_state",
        "delivery.error.line_incomplete",
        "delivery.error.duplicate_order_item",
        "delivery.error.unit_mismatch",
        "delivery.error.quantity_exceeds_order",
        "delivery.error.duplicate_requisition_line",
        "delivery.error.requisition_mapping",
        "delivery.error.not_allocated",
        "delivery.error.allocation_exceeds_order",
        "delivery.error.allocation_total_mismatch",
        "delivery.error.requisition_quantity_exceeded",
        "delivery.error.received_at_format",
        'common.error.generic',
        'common.error.validation',
        'common.error.forbidden',
        'common.error.not_found',
        'requisition.error.base_unit_mismatch',
        'products.error.base_unit_locked',
        'requisition.error.duplicate_demand',
    ];

    public static function code(Throwable $exception): string
    {
        error_log(sprintf(
            '[PROCURA] %s: %s',
            $exception::class,
            $exception->getMessage()
        ));

        $key = self::MESSAGE_KEYS[$exception->getMessage()] ?? null;
        if ($key !== null) {
            return $key;
        }
        if ($exception instanceof InvalidArgumentException) {
            return 'common.error.validation';
        }
        if ($exception instanceof DuplicateDemandException) {
            return 'requisition.error.duplicate_demand';
        }
        $detail = strtolower($exception->getMessage());
        foreach (['not authorized', 'nemate dozvolu', 'nemate pristup', 'only an organization admin', 'samo administrator organizacije', 'cannot approve their own'] as $permissionPhrase) {
            if (str_contains($detail, $permissionPhrase)) {
                return 'common.error.forbidden';
            }
        }
        return 'common.error.generic';
    }

    public static function message(Throwable $exception): string
    {
        return self::messageForCode(self::code($exception));
    }

    public static function messageForCode(string $code): string
    {
        if (!in_array($code, self::ALLOWED_CODES, true)) {
            $code = 'common.error.generic';
        }
        return Translator::instance()->translate($code);
    }
}
