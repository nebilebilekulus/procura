-- Financial documents and accounting integration foundation.
-- Keep the operational model vendor-neutral. Provider-specific identifiers live
-- in integration_entity_mappings; credentials are referenced, never stored here.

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

CREATE TABLE supplier_invoices (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_id CHAR(36) NOT NULL,
    invoice_number VARCHAR(100) NOT NULL,
    issue_date DATE NULL,
    received_at DATETIME NULL,
    due_date DATE NULL,
    currency CHAR(3) NOT NULL DEFAULT 'RSD',
    net_amount DECIMAL(18,4) NULL,
    tax_amount DECIMAL(18,4) NULL,
    gross_amount DECIMAL(18,4) NOT NULL,
    note TEXT NULL,
    created_by_membership_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_invoice_id_org (id, organization_id),
    UNIQUE KEY uq_supplier_invoice_number (organization_id, supplier_id, invoice_number),
    KEY ix_supplier_invoice_dates (organization_id, received_at, due_date),
    CONSTRAINT fk_supplier_invoice_supplier
        FOREIGN KEY (supplier_id, organization_id) REFERENCES suppliers(id, organization_id),
    CONSTRAINT fk_supplier_invoice_creator
        FOREIGN KEY (created_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An invoice may cover multiple delivery notes; a delivery may be invoiced
-- in parts. This is intentionally many-to-many.
CREATE TABLE supplier_invoice_deliveries (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_invoice_id CHAR(36) NOT NULL,
    delivery_id CHAR(36) NOT NULL,
    linked_by_membership_id CHAR(36) NOT NULL,
    linked_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoice_delivery_link (organization_id, supplier_invoice_id, delivery_id),
    KEY ix_invoice_delivery_delivery (organization_id, delivery_id),
    CONSTRAINT fk_sid_invoice
        FOREIGN KEY (supplier_invoice_id, organization_id) REFERENCES supplier_invoices(id, organization_id),
    CONSTRAINT fk_sid_delivery
        FOREIGN KEY (delivery_id, organization_id) REFERENCES deliveries(id, organization_id),
    CONSTRAINT fk_sid_member
        FOREIGN KEY (linked_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supplier_invoice_items (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_invoice_id CHAR(36) NOT NULL,
    product_id CHAR(36) NULL,
    purchase_order_item_id CHAR(36) NULL,
    description VARCHAR(500) NOT NULL,
    quantity DECIMAL(18,4) NULL,
    unit_id CHAR(36) NULL,
    unit_price DECIMAL(18,4) NULL,
    tax_rate DECIMAL(7,4) NULL,
    net_amount DECIMAL(18,4) NULL,
    tax_amount DECIMAL(18,4) NULL,
    gross_amount DECIMAL(18,4) NULL,
    line_number INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_invoice_item_id_org (id, organization_id),
    UNIQUE KEY uq_supplier_invoice_line_number (organization_id, supplier_invoice_id, line_number),
    CONSTRAINT fk_sii_invoice
        FOREIGN KEY (supplier_invoice_id, organization_id) REFERENCES supplier_invoices(id, organization_id),
    CONSTRAINT fk_sii_product
        FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id),
    CONSTRAINT fk_sii_po_item
        FOREIGN KEY (purchase_order_item_id, organization_id) REFERENCES purchase_order_items(id, organization_id),
    CONSTRAINT fk_sii_unit FOREIGN KEY (unit_id) REFERENCES units_of_measure(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Explicit item matching makes quantity/price reconciliation possible even
-- when one invoice line spans several delivery lines or vice versa.
CREATE TABLE supplier_invoice_item_deliveries (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_invoice_item_id CHAR(36) NOT NULL,
    delivery_item_id CHAR(36) NOT NULL,
    matched_quantity DECIMAL(18,4) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoice_item_delivery (organization_id, supplier_invoice_item_id, delivery_item_id),
    CONSTRAINT fk_siid_invoice_item
        FOREIGN KEY (supplier_invoice_item_id, organization_id) REFERENCES supplier_invoice_items(id, organization_id),
    CONSTRAINT fk_siid_delivery_item
        FOREIGN KEY (delivery_item_id, organization_id) REFERENCES delivery_items(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Posting attempts are append-only records. Rejected/failed attempts remain
-- visible and a retry gets a new idempotency key.
CREATE TABLE supplier_invoice_postings (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_invoice_id CHAR(36) NOT NULL,
    status ENUM('pending', 'posted', 'rejected', 'failed') NOT NULL DEFAULT 'pending',
    posted_at DATETIME NULL,
    posted_by_membership_id CHAR(36) NULL,
    journal_reference VARCHAR(190) NULL,
    external_system_key VARCHAR(80) NULL,
    external_document_id VARCHAR(190) NULL,
    idempotency_key VARCHAR(190) NOT NULL,
    response_summary VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoice_posting_id_org (id, organization_id),
    UNIQUE KEY uq_invoice_posting_idempotency (organization_id, idempotency_key),
    KEY ix_invoice_posting_status (organization_id, status, posted_at),
    CONSTRAINT fk_sip_invoice
        FOREIGN KEY (supplier_invoice_id, organization_id) REFERENCES supplier_invoices(id, organization_id),
    CONSTRAINT fk_sip_member
        FOREIGN KEY (posted_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supplier_invoice_payments (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    supplier_invoice_id CHAR(36) NOT NULL,
    payment_date DATE NOT NULL,
    amount DECIMAL(18,4) NOT NULL,
    currency CHAR(3) NOT NULL,
    payment_reference VARCHAR(190) NULL,
    external_payment_id VARCHAR(190) NULL,
    note VARCHAR(500) NULL,
    recorded_by_membership_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supplier_invoice_payment_id_org (id, organization_id),
    KEY ix_supplier_invoice_payment_date (organization_id, payment_date),
    CONSTRAINT fk_sipayment_invoice
        FOREIGN KEY (supplier_invoice_id, organization_id) REFERENCES supplier_invoices(id, organization_id),
    CONSTRAINT fk_sipayment_member
        FOREIGN KEY (recorded_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE integration_connections (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    provider_key VARCHAR(80) NOT NULL,
    display_name VARCHAR(190) NOT NULL,
    status ENUM('disabled', 'configured', 'active', 'error') NOT NULL DEFAULT 'disabled',
    external_tenant_id VARCHAR(190) NULL,
    config_json LONGTEXT NULL,
    secret_reference VARCHAR(190) NULL,
    last_sync_at DATETIME NULL,
    created_by_membership_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_integration_connection_id_org (id, organization_id),
    UNIQUE KEY uq_integration_provider_org (organization_id, provider_key, external_tenant_id),
    CONSTRAINT fk_integration_connection_creator
        FOREIGN KEY (created_by_membership_id, organization_id) REFERENCES memberships(id, organization_id),
    CONSTRAINT chk_integration_config_json
        CHECK (config_json IS NULL OR JSON_VALID(config_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Generic mapping: no accounting-vendor columns are added to business tables.
CREATE TABLE integration_entity_mappings (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    integration_connection_id CHAR(36) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    internal_entity_id CHAR(36) NOT NULL,
    external_entity_id VARCHAR(190) NOT NULL,
    external_code VARCHAR(190) NULL,
    last_synced_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_integration_internal_mapping
        (organization_id, integration_connection_id, entity_type, internal_entity_id),
    UNIQUE KEY uq_integration_external_mapping
        (organization_id, integration_connection_id, entity_type, external_entity_id),
    CONSTRAINT fk_iem_connection
        FOREIGN KEY (integration_connection_id, organization_id) REFERENCES integration_connections(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE integration_sync_runs (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    integration_connection_id CHAR(36) NOT NULL,
    direction ENUM('inbound', 'outbound') NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    status ENUM('queued', 'running', 'succeeded', 'partial', 'failed') NOT NULL DEFAULT 'queued',
    idempotency_key VARCHAR(190) NOT NULL,
    records_total INT UNSIGNED NOT NULL DEFAULT 0,
    records_succeeded INT UNSIGNED NOT NULL DEFAULT 0,
    records_failed INT UNSIGNED NOT NULL DEFAULT 0,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    error_summary VARCHAR(2000) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_integration_sync_run_id_org (id, organization_id),
    UNIQUE KEY uq_integration_sync_idempotency (organization_id, integration_connection_id, idempotency_key),
    KEY ix_integration_sync_status (organization_id, status, created_at),
    CONSTRAINT fk_isr_connection
        FOREIGN KEY (integration_connection_id, organization_id) REFERENCES integration_connections(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
