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
