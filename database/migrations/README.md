# Database migrations

## Rules

- Migration files are ordered and immutable after application.
- Run schema changes only against the dedicated PROCURA database, never the WordPress database.
- Take and verify a database backup before schema changes.
- The migration runner records applied migrations and checksums in schema_migrations.
- Review every migration and its data impact before production use.
- Apply only pending migrations, in numeric order. Never replay an already-recorded migration.
- Correct an applied migration only with a new forward migration; do not edit its historical SQL file.
- Seeds are not a substitute for migrations and must not be blindly rerun against an existing production tenant.

## Migration inventory

| Version | File | Purpose |
|---|---|---|
| 0001–0008 | See individual files | Initial schema, identity, catalog/import and product media foundations |
| 0009 | 0009_delivery_confirmation_and_product_aliases.sql | Delivery confirmation and organization-scoped product aliases |
| 0010 | 0010_delivery_stock_entry_state.sql | Delivery stock-entry state |
| 0011 | 0011_product_replacement_lineage_and_units.sql | Product replacement lineage and canonical units |
| 0012 | 0012_individual_financial_permissions.sql | Organization-scoped individual financial permission grants |
| 0013 | 0013_membership_location_scope.sql | Explicit membership location scope |
| 0014 | 0014_organization_password_policy.sql | Per-organization password policy |
| 0015 | 0015_supplier_legal_registry.sql | Supplier PIB, registration number, JBKJS, VAT and customer/supplier classification fields and indexes |
| 0016 | 0016_supplier_import_staging.sql | Organization-scoped supplier-import staging and review structures |
| 0017 | 0017_location_manager_catalog_management.sql | Grants catalog.manage to existing location-manager roles; does not grant supplier.manage |
| 0018 | 0018_delivery_idempotency.sql | Delivery idempotency key and SHA-256 request fingerprint |

For detailed behavior and data-handling rules, see [Supplier registry and Octopus import](../../docs/SUPPLIER_REGISTRY.md), [Delivery confirmation](../../docs/DELIVERY_CONFIRMATION.md) and [Deployment](../../docs/DEPLOYMENT.md).

## Production record — 2026-12-06

The operator confirmed that the production migration ledger contains versions 0001–0018. Migrations 0015–0018 were applied and recorded during the 2026-12-06 deployment. The operator applied the reviewed SQL through phpMyAdmin and recorded the corresponding migration checksums in schema_migrations.

This is an operator-confirmed deployment record, not a live database query performed by CI or this repository. Before any subsequent production change, take a fresh backup and inspect the live ledger directly.

## Migration runner and cPanel execution

The repository migration runner (database/migrate.php) is CLI-only. The 2026-12-06 production operation used phpMyAdmin as a manually executed, reviewed procedure with explicit checksum-ledger recording. That one-time operation must not be interpreted as blanket approval to paste arbitrary migration SQL into phpMyAdmin.

For future manual execution where the hosting account cannot run the CLI migration runner:
1. Review the exact migration file and its prerequisites.
2. Confirm a fresh, downloadable backup of the dedicated PROCURA database.
3. Inspect schema_migrations and schema state; identify only pending migrations.
4. Use a separately reviewed execution checklist that preserves transaction boundaries and exact migration checksums.
5. Execute only the pending SQL in order.
6. Verify expected columns, tables, indexes, foreign keys and migration checksum records.
7. Record release SHA, migration versions, operator, timestamp and outcome.
8. Stop if the SQL client splits statements, truncates input, or reports any partial failure. Do not rerun blindly.

The manual procedure above records the controls required; it does not replace the runner's automated behavior or authorize unsafe partial execution.

## Data preservation

- Preserve existing organization, user, membership, supplier, product and historical transaction identifiers.
- Preserve supplier-to-product mapping rows unless an explicitly reviewed business operation changes their active/preferred state.
- Never import the obsolete initial SQL dump into an existing production database.
- Never drop/recreate production tables to resolve a migration discrepancy.
