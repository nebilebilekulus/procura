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
    private const ALLOWED_CODES = [
        "delivery_confirmation.error.notification_required",
        "delivery_confirmation.error.entry_status_required",
        "delivery_confirmation.error.reference_too_long",
        "delivery_confirmation.error.delivery_not_found",
        "common.error.forbidden",
        "delivery_confirmation.error.already_confirmed",
        "delivery_confirmation.error.delegated_only",
        "delivery_confirmation.error.forbidden",
        "purchase_order.error.line_invalid",
        "purchase_order.error.allocation_invalid",
        "delivery.error.line_invalid",
        "delivery.error.allocation_invalid",
        "requisition.error.line_invalid",
        "common.error.location_inactive",
        "catalog.error.product_not_found",
        "import.error.batch_not_found",
        "import.error.row_not_found",
        "import.error.source_row_invalid",
        "import.error.empty_batch",
        "import.error.source_identity_missing",
        "import.error.product_conflict",
        "import.error.category_changed",
        "import.error.unit_changed",
        "import.error.supplier_changed",
        "catalog.error.alias_length",
        "catalog.error.alias_duplicate",
        "catalog.error.alias_not_found",
        "delivery.error.idempotency_invalid",
        "requisition.error.reason_required",
        "requisition.error.item_not_found",
        "supplier_import.error.sheet_missing",
        "supplier_import.error.rows_limit",
        "supplier_import.error.no_data",
        "supplier_import.error.batch_not_found",
        "supplier_import.error.decision_invalid",
        "supplier_import.error.link_existing_only",
        "supplier_import.error.batch_not_editable",
        "supplier_import.error.row_not_found",
        "supplier_import.error.row_not_supplier",
        "supplier_import.error.identifiers_required",
        "supplier_import.error.name_required",
        "supplier_import.error.duplicate_identifier",
        "supplier_import.error.identifier_in_use",
        "supplier_import.error.supplier_not_found",
        "supplier_import.error.manual_review_pending",
        "supplier_import.error.approved_version_required",
        "supplier_import.error.empty_batch",
        "supplier_import.error.required_values",
        "supplier_import.error.zero_pib",
        "supplier_import.error.pib_required",
        "supplier_import.error.registration_required",
        "supplier_import.error.identifier_conflict",
        "supplier_import.error.identifier_length",
        "supplier_import.error.target_missing",
        "supplier_import.error.target_not_found",
        "supplier_import.error.identifier_reassigned",
        "admin.error.password_min_length",
        "admin.error.password_policy_symbol",
        "admin.error.password_policy_number",
        "admin.error.password_policy_lowercase",
        "admin.error.password_policy_uppercase",
        "admin.error.password_policy_min_length",
        "admin.error.email_invalid",
        "admin.error.name_length",
        "admin.error.initial_password_length",
        "admin.error.user_globally_inactive",
        "admin.error.already_member",
        "admin.error.membership_not_found",
        "admin.error.self_deactivation",
        "admin.error.admin_membership_protected",
        "admin.error.last_admin_required",
        "admin.error.global_password_confirmation",
        "admin.error.password_too_long",
        "admin.error.active_user_not_found",
        "admin.error.permission_not_assignable",
        "admin.error.finance_permission_forbidden",
        "admin.error.password_policy_forbidden",
        "common.error.forbidden",
        "admin.error.admin_role_assignment",
        "admin.error.role_not_found",
        "admin.error.location_required",
        "admin.error.location_invalid",
        "catalog.error.image_upload",
        "catalog.error.image_too_large",
        "catalog.error.image_format",
        "catalog.error.image_invalid",
        "catalog.error.url_invalid",
        "supplier.error.mapping_duplicate",
        "catalog.error.category_name_length",
        "catalog.error.parent_inactive",
        "catalog.error.category_self_parent",
        "catalog.error.category_not_found",
        "catalog.error.category_cycle",
        "catalog.error.category_has_children",
        "catalog.error.category_has_products",
        "catalog.error.product_name_length",
        "catalog.error.sku_length",
        "catalog.error.barcode_length",
        "catalog.error.unit_unknown",
        "catalog.error.category_inactive",
        "catalog.error.product_not_found",
        "catalog.error.replacement_name_length",
        "catalog.error.replacement_reason",
        "catalog.error.source_product_not_found",
        "catalog.error.replacement_unit_unknown",
        "catalog.error.replacement_category_inactive",
        "import.error.workbook_unreadable",
        "import.error.xlsx_only",
        "import.error.file_too_large",
        "import.error.articles_sheet_required",
        "import.error.rows_limit",
        "import.error.no_data",
        "import.error.references_unresolved",
        "import.error.batch_not_editable",
        "import.error.unit_unavailable",
        "import.error.category_inactive",
        "import.error.supplier_inactive",
        "import.error.batch_changed",
        "import.error.rows_unresolved",
        "import.error.approved_version_required",
        "import.error.batch_rows_invalid",
        "supplier.error.name_length",
        "supplier.error.code_length",
        "supplier.error.email_invalid",
        "supplier.error.currency_invalid",
        "supplier.error.units_per_order",
        "supplier.error.sku_length",
        "supplier.error.product_name_length",
        "supplier.error.order_unit_unknown",
        "supplier.error.mapping_not_found",
        "supplier.error.mapping_reference_unavailable",
        "supplier.error.contact_length",
        "supplier.error.phone_length",
        "supplier.error.address_length",
        "supplier.error.payment_terms_length",
        "supplier.error.not_found",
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
        'import.error.active_choice_required',
        'import.error.category_choice_required',
        'import.error.file_required',
        'purchase_order.error.id_required',
        'delivery.error.form_required',
        'purchase_order.error.form_required',
        'purchase_order.error.item_unavailable',
        'purchase_order.error.on_hold',
        'requisition.error.item_required',
        'requisition.error.status_invalid',
        'admin.error.location_selection_invalid',
        'admin.error.permission_selection_invalid',
        'admin.error.password_rule_selection_invalid',
        'common.error.invalid_language',
        'import.error.required_column',
        'supplier_import.error.required_column',
    ];

    public static function code(Throwable $exception): string
    {
        error_log(sprintf(
            '[PROCURA] %s: %s',
            $exception::class,
            $exception->getMessage()
        ));

        if ($exception instanceof CodedRuntimeException || $exception instanceof CodedInvalidArgumentException) {
            $code = $exception->errorCode();
            return in_array($code, self::ALLOWED_CODES, true) ? $code : 'common.error.generic';
        }

        if ($exception instanceof InvalidArgumentException) {
            return 'common.error.validation';
        }
        if ($exception instanceof DuplicateDemandException) {
            return 'requisition.error.duplicate_demand';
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
