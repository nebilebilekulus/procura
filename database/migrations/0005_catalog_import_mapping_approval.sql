-- Explicit per-row reference resolution and version-bound approval.
ALTER TABLE catalog_import_batches
  ADD COLUMN approved_by_membership_id CHAR(36) NULL AFTER approved_at,
  ADD COLUMN approved_version INT UNSIGNED NULL AFTER approved_by_membership_id,
  ADD CONSTRAINT fk_cib_approved_member
    FOREIGN KEY (approved_by_membership_id, organization_id)
    REFERENCES memberships(id, organization_id);

ALTER TABLE catalog_import_rows
  ADD COLUMN mapped_category_id CHAR(36) NULL AFTER normalized_data,
  ADD COLUMN category_resolved TINYINT(1) NOT NULL DEFAULT 0 AFTER mapped_category_id,
  ADD COLUMN mapped_unit_id CHAR(36) NULL AFTER category_resolved,
  ADD COLUMN mapped_supplier_id CHAR(36) NULL AFTER mapped_unit_id,
  ADD COLUMN supplier_resolution VARCHAR(24) NOT NULL DEFAULT 'unresolved' AFTER mapped_supplier_id,
  ADD COLUMN resolved_active TINYINT(1) NULL AFTER supplier_resolution,
  ADD COLUMN mapping_confirmed TINYINT(1) NOT NULL DEFAULT 0 AFTER resolved_active,
  ADD COLUMN applied_product_id CHAR(36) NULL AFTER mapping_confirmed,
  ADD CONSTRAINT fk_cir_mapped_category
    FOREIGN KEY (mapped_category_id, organization_id)
    REFERENCES product_categories(id, organization_id),
  ADD CONSTRAINT fk_cir_mapped_unit
    FOREIGN KEY (mapped_unit_id) REFERENCES units_of_measure(id),
  ADD CONSTRAINT fk_cir_mapped_supplier
    FOREIGN KEY (mapped_supplier_id, organization_id)
    REFERENCES suppliers(id, organization_id),
  ADD CONSTRAINT fk_cir_applied_product
    FOREIGN KEY (applied_product_id, organization_id)
    REFERENCES products(id, organization_id),
  ADD KEY ix_cir_applied_product (applied_product_id);
