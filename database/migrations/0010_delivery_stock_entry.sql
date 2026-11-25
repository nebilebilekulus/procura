-- Delivery stock-entry completion fields.
-- Purchase-order lifecycle statuses already exist in the purchasing schema and
-- are updated by PurchaseOrderService and DeliveryService. This migration only
-- separates physical receipt confirmation from the subsequent stock entry.
ALTER TABLE deliveries
    CHANGE COLUMN invoice_entry_mode stock_entry_status ENUM('entered', 'delegated') NULL
        AFTER communication_notified,
    ADD COLUMN stock_entered_at DATETIME NULL AFTER stock_entry_status,
    ADD COLUMN stock_entered_by_membership_id CHAR(36) NULL AFTER stock_entered_at,
    ADD COLUMN stock_entry_reference VARCHAR(120) NULL AFTER stock_entered_by_membership_id,
    ADD COLUMN stock_delegated_to_membership_id CHAR(36) NULL AFTER stock_entry_reference,
    ADD CONSTRAINT fk_deliveries_stock_entered_by
        FOREIGN KEY (stock_entered_by_membership_id, organization_id)
        REFERENCES memberships(id, organization_id),
    ADD CONSTRAINT fk_deliveries_stock_delegated_to
        FOREIGN KEY (stock_delegated_to_membership_id, organization_id)
        REFERENCES memberships(id, organization_id);
