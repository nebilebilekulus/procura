-- Shared-hosting manual bundle for database/migrations/0015_supplier_legal_registry.sql
-- Before running, confirm this migration is absent from schema_migrations.
-- Run only against the dedicated PROCURA database, one migration file at a time.
-- If any statement fails, STOP and inspect the schema; do not rerun blindly.
-- Octopus legal identifiers and counterparty roles.
-- Existing supplier rows are preserved; new identifiers remain NULL until explicitly imported.
ALTER TABLE suppliers
  ADD COLUMN pib VARCHAR(9) NULL AFTER code,
  ADD COLUMN registration_number VARCHAR(8) NULL AFTER pib,
  ADD COLUMN jbkjs VARCHAR(20) NULL AFTER registration_number,
  ADD COLUMN vat_registered TINYINT(1) NULL AFTER jbkjs,
  ADD COLUMN is_customer TINYINT(1) NOT NULL DEFAULT 0 AFTER vat_registered,
  ADD COLUMN is_supplier TINYINT(1) NOT NULL DEFAULT 1 AFTER is_customer,
  ADD KEY ix_suppliers_org_pib (organization_id, pib),
  ADD KEY ix_suppliers_org_registration (organization_id, registration_number),
  ADD KEY ix_suppliers_org_jbkjs (organization_id, jbkjs);

-- RECORD MIGRATION ONLY AFTER ALL DDL ABOVE SUCCEEDED.
INSERT INTO schema_migrations (migration, checksum, applied_at)
VALUES ('0015_supplier_legal_registry.sql', '89a39505cddf748ef4f55172cc2a9ed49632df7c6aab2b0b9ff46e3966982de6', UTC_TIMESTAMP());
