-- Delivery confirmation is a separate, auditable step after physical quantities are recorded.
ALTER TABLE organizations
    ADD COLUMN delivery_communication_channel VARCHAR(80) NOT NULL DEFAULT 'Slack'
    AFTER timezone;

ALTER TABLE deliveries
    ADD COLUMN communication_notified TINYINT(1) NOT NULL DEFAULT 0 AFTER note,
    ADD COLUMN invoice_entry_mode ENUM('entered', 'delegated') NULL AFTER communication_notified,
    ADD COLUMN confirmed_by_membership_id CHAR(36) NULL AFTER invoice_entry_mode,
    ADD COLUMN confirmed_at DATETIME NULL AFTER confirmed_by_membership_id,
    ADD KEY ix_deliveries_confirmation (organization_id, confirmed_at),
    ADD CONSTRAINT fk_deliveries_confirmed_by
        FOREIGN KEY (confirmed_by_membership_id, organization_id)
        REFERENCES memberships(id, organization_id);

CREATE TABLE product_search_aliases (
    id CHAR(36) NOT NULL,
    organization_id CHAR(36) NOT NULL,
    product_id CHAR(36) NOT NULL,
    alias VARCHAR(190) NOT NULL,
    normalized_alias VARCHAR(190) NOT NULL,
    created_by_membership_id CHAR(36) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_product_search_alias (organization_id, normalized_alias, product_id),
    KEY ix_product_search_alias_lookup (organization_id, normalized_alias),
    CONSTRAINT fk_psa_product
        FOREIGN KEY (product_id, organization_id) REFERENCES products(id, organization_id),
    CONSTRAINT fk_psa_creator
        FOREIGN KEY (created_by_membership_id, organization_id) REFERENCES memberships(id, organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
