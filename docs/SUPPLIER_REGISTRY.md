# Supplier registry and Octopus import

**Scope:** PR #12, branch `feat/supplier-registry-octopus`. This document describes the implemented design on that branch; it is not evidence of merge, production migration, deployment or production acceptance.

## Legal supplier registry

The supplier record supports the following legal/registry attributes in addition to the existing operational contact and commercial fields:

- `tax_id` / PIB;
- `registration_number` / matični broj;
- `jbkjs`;
- `vat_registered` / status obveznika PDV-a;
- `is_customer`;
- `is_supplier`.

The supplier import and registry are organization-scoped. Existing supplier primary keys are retained for matched records so existing purchase-order, requisition and product-supplier references remain valid.

## Octopus source workbook

The reviewed workbook contained 56 data rows:
- 54 rows marked as suppliers; all 54 were active in the source.
- 2 rows were not marked as suppliers and must not be automatically imported as suppliers.
- No duplicate PIBs were found among the 54 supplier rows.
- No duplicate registration numbers were found where supplied.
- Source completeness gaps: address missing on 1 row, phone on 44, email on 47, registration number on 3.
- The workbook contains PIB, registration number, JBKJS, name, address, phone, email, customer/supplier flags, VAT status and active status.

These are findings from the reviewed workbook, not guarantees about future files.

## Matching and review rules

1. Match by normalized PIB where it is a valid, non-placeholder identifier.
2. If PIB does not establish a match, use registration number.
3. Name similarity/exact name is a candidate for human review, not sufficient authority to merge legal entities automatically.
4. Ambiguous, incomplete or unusual identifiers require an explicit manual decision.
5. PIB `000000000` is treated as a placeholder and requires manual review; it must not be treated as a unique legal identity.
6. The two source rows not marked as suppliers are excluded from automatic supplier creation.
7. The two agricultural holding records with unusual PIB lengths require manual validation before being accepted as legal identifiers.

The staging flow records the match reason and requires resolution/approval before applying the batch. An operator can explicitly link to an existing supplier, create a new supplier, or exclude a source row, subject to the service's validation.

## Existing supplier reconciliation decisions

The reviewed nine existing supplier records are reconciled as follows:

- Arcadia Team and Octopus Arkadija refer to the same legal entity. Keep one canonical existing supplier ID; do not create a duplicate. Update references to the canonical ID before any removal of a redundant test record.
- NELT — retain and match.
- METRO — retain and match.
- Poljoprivredno gazdinstvo Bajić — retain and match.
- Jonini — user-confirmed match.
- Comp Commerce — user-confirmed match.
- Vinarija Plavinac — the existing record represents Spare Parts International; retain its existing ID and correct its identity/name.
- Uradi Sam — retain, including its two active product-supplier mappings.
- Arkadija — same legal entity as Arcadia Team; do not create a duplicate.

These are project reconciliation decisions for the reviewed database/workbook, not general matching rules.

## Data preservation and lifecycle

- Preserve existing supplier IDs and all valid foreign-key references.
- Preserve `product_suppliers` rows; do not delete mappings as part of import.
- Import updates to a matched supplier update its legal/contact attributes without replacing its primary key.
- Deactivation sets related product-supplier mappings inactive and not preferred; it does not delete them.
- Reactivating a supplier does not automatically reactivate old product-supplier mappings. Those mappings require deliberate review.
- Apply is version-aware, approval-gated, transaction-protected and checks identity conflicts before writing.
- Do not apply a batch twice or apply an approval for an outdated batch version.

## Import limits and operations

The staging/preview workflow is limited to 500 data rows per batch. The XLSX header occupies the first worksheet row, so the maximum accepted worksheet row is 501. This limit is aligned with the 500-row batch preview; larger source files must be split into separate reviewed batches.

The UI and service require the supplier-management permission (`supplier.manage`). A location manager's catalog permission does not grant supplier-registry or supplier-mapping administration.

## Database changes

- `0015_supplier_legal_registry.sql`: adds legal identity and supplier/customer/VAT attributes and supporting indexes.
- `0016_supplier_import_staging.sql`: adds staging structures for the reviewed import workflow, including match-reason metadata.
- `0017_location_manager_catalog_management.sql`: grants `catalog.manage` to existing location-manager roles across organizations; it does not grant supplier-management rights.

Migration files are immutable once applied. See [Database migrations](../database/migrations/README.md).

## Verification and release status

The branch includes integration coverage for XLSX staging, matching, manual overrides, approval/apply, identity preservation, mapping preservation, placeholder/zero-padded PIB handling, and deactivation/reactivation. The location-manager catalog permission also has an integration assertion.

The recorded branch head `b713766cb977269adc3672c6015a714b19963b95` passed CI on PHP 8.4 and PHP 8.5 (latest recorded run: [47153103603](https://github.com/nebilebilekulus/procura/actions/runs/47153103603)). CI success does not prove production data has been reconciled or that these migrations have been applied in production.

Before production use:
- verify the live supplier records and legal identifiers against the approved source;
- back up the dedicated PROCURA database;
- apply the reviewed migrations using the repository migration runner;
- verify the migration ledger and supplier/mapping row counts;
- exercise the import against a disposable database first;
- obtain explicit release approval.

No production deployment or live Octopus import is recorded for PR #12.
