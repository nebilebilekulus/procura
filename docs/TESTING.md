# Testing and release gates

## Local checks

Run from the repository root after creating a private .env file:

```bash
find app public database -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/security.php
php tests/smoke.php
bash tests/http_smoke.sh

# Only with a dedicated MariaDB test database whose name ends in _test:
php tests/integration.php
```

- `tests/security.php` checks dotenv parsing, CSRF token issuance/verification/rotation and session ID regeneration.
- `tests/smoke.php` checks bootstrap configuration, PDO MySQL availability and a basic database query.
- `tests/integration.php` creates temporary users, two organizations, memberships, roles and locations; checks authentication, tenant boundaries, membership revocation and audit snapshots; then rolls back its fixture transaction.
- `tests/http_smoke.sh` starts PHP's built-in HTTP server and checks health, anonymous redirects for protected routes, login form, security headers, session cookie flags, CSRF rejection on login/logout, POST-only logout behavior and 404 handling without requiring a database connection.

## HTTP smoke-test safety

Run `bash tests/http_smoke.sh` only from a disposable checkout. It creates a temporary `.env`, starts a local PHP server on loopback, and removes the `.env` and temporary files on exit. It refuses to run if `.env` already exists. The test does not submit valid credentials or connect to the database.

## Integration-test database safety

Create a separate, disposable MariaDB database (for example `procura_test`),
apply all canonical migrations required by the exact branch under test, and configure a private test `.env`
file to point to it. The integration runner refuses to start unless
`DB_DATABASE` ends with `_test`. Never point it at the Be Well pilot or
WordPress database. The runner uses a transaction and rolls its fixture rows
back, but the database-name guard is an additional safety barrier, not a
substitute for using an isolated database.

## Database installation checks

- Review migration SQL before execution.
- Run migrations only against the dedicated empty PROCURA database.
- Confirm all expected tables, foreign keys and indexes exist.
- Run the Be Well seed and confirm exactly one organization, three pilot locations and the reference units.
- Confirm migration 0002 created the login_attempts table.

## Catalog import checks

- Install Composer dependencies and verify the PhpSpreadsheet reader can open a representative XLSX workbook.
- Apply migration 0004 only to the dedicated PROCURA test database.
- Upload a workbook with ARTIKLI and verify source checksum, row provenance and JSON snapshots.
- Verify missing/unknown units, unknown categories, duplicate IDs/names and unresolved suppliers are reported with the correct severity.
- Verify a staged upload does not change products or suppliers.
- Verify batch and row reads are tenant-scoped and require catalog.manage.

## Required before pilot use

- Execute `tests/integration.php` against a disposable MariaDB test database and retain the output.
- Extend HTTP-level coverage to authenticated sessions, organization selection and failed-attempt throttling once a disposable MariaDB test service is available.
- Add role and location authorization tests for all seeded roles.
- Add catalog and supplier integration tests: tenant boundaries, permission denial, invalid category/unit references, duplicate product-supplier mapping, preferred-supplier replacement, deactivation and atomic audit writes.
- Expand cross-tenant isolation tests to catalog, requisition, order and receiving queries.
- Password setup/reset and administrator provisioning tests.
- Duplicate requisition concurrency tests.
- Purchase-order reservation concurrency: use two independent DB connections, hold the demand-row lock, commit a full reservation from one connection, and verify the waiting `createDraft()` rejects an additional allocation and leaves the cumulative reservation within requested quantity.
- Concurrent order cancellation must re-evaluate other active reservations after acquiring the demand-row lock; a remaining order must keep the requisition in `ordered_pending_delivery`.
- Concurrent receiving across different purchase orders must re-evaluate cumulative receipt totals after acquiring the demand-row lock so the final receipt closes the requisition.
- Allocation and partial-receipt invariants.
- Backup restore rehearsal.
- Mobile browser acceptance test at each pilot location.

A successful PHP syntax check is not proof that the application works. A successful database connection is not proof that schema installation or business workflows are correct.

## Audit log checks

Before pilot use, verify the audit writer against MariaDB:

- A valid event is inserted with the correct organization and actor membership.
- Unicode snapshots round-trip as valid JSON.
- Missing optional snapshots and request metadata are stored as NULL.
- An invalid UTF-8 snapshot fails clearly and does not insert a partial event.
- A failed audit insert rolls back the business change when both use one transaction.
- Application database credentials cannot update or delete audit rows.
- Snapshots never contain passwords, hashes, session IDs, CSRF tokens or API keys.

The audit writer is available as an application service, but it is not yet wired
into every business workflow. Each workflow must add its event in the same
transaction as the corresponding write before that workflow is considered
audited.


## Catalog import mapping and apply
- Apply migration 0005 on a disposable MariaDB test database after migrations 0001–0004.
- Resolve each staged row explicitly: category or no-category, base unit, supplier disposition, and active flag.
- Verify missing required source fields and duplicate IDs/names remain blocking.
- Verify unknown unit/category can be resolved without editing the source snapshot.
- Verify supplier-source resolution does not create a supplier product mapping or infer pack conversion.
- Change a row after approval and confirm batch version increments and approval is cleared.
- Approve only the current batch version; stale version approval must fail.
- Apply an approved batch and verify products, row links, batch status and audit events commit together.
- Force one duplicate/conflicting row during apply and verify the entire transaction rolls back.
- Verify cross-tenant batch, category, supplier and product references are rejected.
- Verify an applied batch cannot be edited or applied a second time.
- Verify preview pagination before using imports larger than 500 rows.


## Individual financial permission checks (migration 0012)

Run these checks against the isolated MariaDB `_test` database after applying migrations through `0012`:

- Apply migration 0012 on a clean schema and verify the four permission codes are present without duplicating existing permission rows when the migration is safely re-applied according to the migration runner's policy.
- Verify an active organization administrator can list, grant, replace and revoke the financial permission set for a membership in the same organization.
- Verify a non-`org_admin` actor cannot grant or revoke individual financial permissions, even if the actor otherwise has `users.manage`.
- Verify a target membership from another organization is rejected and a grant in organization A does not authorize the same global user through a membership in organization B.
- Verify inactive membership, inactive user and inactive organization contexts deny access to both role-derived and individually granted permissions.
- Verify `financial.view`, `financial.invoice.manage`, `financial.posting.manage` and `financial.payment.manage` are independent; no one grant implies another.
- Verify an empty permission set revokes all current individual grants.
- Verify each effective change writes `admin.membership_permissions.updated` with before/after permission codes in the same transaction; a failed audit insert must roll back the grant change.
- Verify current grant rows retain the granting membership and timestamp, including after the grantor later becomes inactive.
- Verify the Admin UI only exposes the four whitelisted financial capabilities and cannot be used to grant arbitrary permission codes.

Passing these grant-management checks does not verify invoice, posting or payment workflows. Each future write service must independently enforce its corresponding permission and have allow/deny tests before release.


## Purchase-order cancellation checks

- Verify the creator can cancel their own draft and an unrelated ordinary member cannot.
- Verify a draft creator without `purchase_order.cancel_any` cannot cancel when any allocated requisition location is outside their access scope, and that `canCancel()` reports the same result as `cancel()`.
- Verify Procurement, Finance and organization Admin can cancel drafts and sent (`ordered`) purchase orders.
- Verify an ordinary user cannot cancel a sent order, including by submitting the endpoint directly.
- Verify partial and fully received purchase orders cannot be cancelled.
- Verify cancellation is recorded in the audit log with actor and previous/new status.
- Verify cancelling a draft releases its draft allocation without changing requisition status.
- Verify cancelling a sent order returns a requisition line to `requested` only when no other non-cancelled purchase-order allocation remains; otherwise it stays `ordered_pending_delivery`.
- Verify cancellation remains organization-scoped; creator cancellation also requires access to every allocated location, while `purchase_order.cancel_any` grants Procurement, Finance and organization Admin cross-location cancellation within the same organization.


## Location scope and purchase-order cancellation (migration 0013)

- Verify migration adds memberships.location_access_scope, defaults existing memberships to assigned, and promotes existing Procurement memberships to all.
- Verify Authorization::canAccessLocation grants all active organization locations only when scope is all; assigned scope remains limited to explicit membership-location rows.
- Verify Admin create/update can set and revoke organization-wide scope, validates selected locations, and records before/after scope in audit data.
- Verify Procurement defaults to all locations on creation, while an administrator can explicitly restrict it.
- Verify draft creator cancellation succeeds without purchase_order.manage, sent-order cancellation requires purchase_order.cancel_any, and partially/fully received orders remain blocked.
- Verify cancellation permission is role-derived for Procurement, Finance and organization Admin, not inferred from hard-coded role names in application code.
- Verify a member with `purchase_order.cancel_any` can cancel a sent order whose allocations include another active organization location outside that member's assigned-location scope; active membership and tenant isolation must still be enforced.



## Supplier registry and Octopus import (PR #12)

Run the integration suite against a disposable MariaDB database with the canonical migrations required by the exact commit under test (currently through 0019 in the repository). Do not use the production database as a test fixture. Production migration state must never be inferred from this test schema.

Verify:
- Migrations 0015 and 0016 create the supplier legal-identity fields, indexes and import staging structures without dropping or rewriting existing supplier/product-supplier data.
- Migration 0017 grants `catalog.manage` to every existing `location_manager` role across organizations, without granting `supplier.manage`.
- The seed grants the same catalog permission to newly seeded location-manager roles.
- A location manager can create/update products, reassign a product category, create/update categories and deactivate products through authorized application paths.
- A location manager cannot access supplier-registry administration, supplier import or product-supplier mapping mutations without `supplier.manage`.
- XLSX staging accepts no more than 500 data rows (worksheet row 501 including the header) and rejects larger sheets clearly.
- The two source rows not marked as suppliers are not automatically created as suppliers.
- Matching prefers valid PIB, then registration number; name-only candidates and ambiguous/placeholder identifiers require explicit review.
- PIB `000000000` is treated as a placeholder requiring manual review; zero-padded identifiers are normalized without silently changing legal identity.
- Manual link/create/exclude decisions are validated and retained with the batch's match reason.
- Approval applies only to the current batch version; changing a staged row invalidates stale approval.
- Applying an approved batch is atomic; force a conflict and verify no partial supplier writes remain.
- A matched supplier retains its original primary key and existing references.
- Existing product-supplier mappings are not deleted by import or supplier deactivation.
- Deactivation disables related mappings and clears preferred status; reactivation does not silently reactivate mappings.
- A batch cannot be applied twice; cross-organization batch/supplier/product references are rejected.
- Audit events and business changes commit or roll back together where the service defines them as one transaction.

## PR #12 release evidence

The recorded feature-branch head `b713766cb977269adc3672c6015a714b19963b95` passed the GitHub Actions CI runs on PHP 8.4 and PHP 8.5; latest recorded run: [47153103603](https://github.com/nebilebilekulus/procura/actions/runs/47153103603). Re-check CI against the exact head SHA before merge. CI does not replace production backup/restore rehearsal, migration execution, live data reconciliation or user acceptance.

## Functional concurrency review (2026-12-04)

Verified on the feature branch with two independent PHP processes and database connections:

- Concurrent reservation: one transaction holds the requisition-item lock, another attempts a reservation, and the first commits the full quantity. The waiting reservation must reject the excess quantity.
- Concurrent cancellation: while cancellation waits on the requisition-item lock, another sent purchase order is committed. Cancellation must preserve `ordered_pending_delivery` while that other sent allocation remains active.
- Cancellation with a surviving draft: cancelling the last sent order returns demand to `requested`; a draft reservation does not count as a sent order. The draft can subsequently be marked ordered.
- Concurrent receiving: while one receipt waits on the requisition-item lock, a receipt allocated to another purchase order is committed. The waiting receipt must see the committed allocation and close demand only when total received equals requested quantity.
- Destination authorization: direct `receive()` calls must enforce access to every destination location, matching the receivable worklist filter; access to the physical receiving location alone is insufficient.

The verified integration suite reported 136 passed and 0 failed on PHP 8.4 and PHP 8.5. This does not cover every possible deadlock ordering or client retry/idempotency scenario.


## Idempotent receiving and transaction retry (migration 0018)

- Apply migration 0018 only after verifying the isolated test schema and migration ledger.
- Every receiving form submits a fresh 64-character random idempotency key. A browser/network retry of the same form must return the original delivery ID without creating a second delivery.
- Reusing the same key with changed order, location, lines, quantities, allocations, delivery number, received-at value or note must be rejected.
- Different forms/receipts use different keys; supplier delivery-note numbers are not assumed globally unique.
- InnoDB deadlocks (1213 / SQLSTATE 40001) and lock-wait timeouts (1205) roll back and retry the entire transaction at most twice after the initial attempt. All other exceptions fail immediately.
- Verify duplicate-key replay, changed-payload rejection, bounded retry classification and the two-process duplicate-requisition test against MariaDB.


## Language preferences (migration 0019)

- On a disposable test database, apply migration 0019 after the preceding required migrations and verify nullable `users.language_preference` and `organizations.default_language` columns.
- Verify locale fallback order: user preference, organization default, then system default.
- Verify unsupported locale values are rejected by application validation and existing users/organizations retain the system default when preferences are NULL.
- Verify the language preference UI and translated pages in supported locales.
- Production note: migration 0019 is already applied and multilingual functionality has been confirmed. Never replay it against production. Inspect the live ledger before any future migration action.

## Supplier UI acceptance gaps (Issue #18)

Do not mark the supplier-management UI complete based only on schema, service or XLSX import tests. End-to-end coverage is still required for:

- manual supplier creation with PIB, registration number, JBKJS, VAT registration and customer/supplier classification, plus operational contact/commercial fields;
- editing the complete supplier record and preserving supplier ID and existing references;
- a distinct supplier-mapping administration area;
- live product and supplier typeahead after 2–3 characters;
- visible indication of existing product-supplier links and current supplier(s);
- duplicate active pair handling that offers editing the existing mapping rather than creating a duplicate;
- multiple suppliers per product, one preferred supplier maximum, and preservation of other mappings/history when one mapping is changed or deactivated.

## Documentation release gate

For every release, verify that the change list, affected feature docs, architecture, permissions/security, tests, migration instructions, deployment instructions, README and roadmap match the exact release state. Synchronize before deployment or immediately after deployment if the actual result is only known then. See [Release and documentation synchronization standard](RELEASE_DOCUMENTATION_STANDARD.md).
