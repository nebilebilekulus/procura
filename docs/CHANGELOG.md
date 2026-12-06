# PROCURA — project timeline

This file records material repository, release, product-scope and pilot milestones. A merged change, a production deployment and a user-accepted workflow are tracked as separate events.

## 2026-11-24 to 2026-11-29 — PR #7 receiving and administration foundation

- **PR #7 merged:** receiving, procurement and organization administration were merged to main on 2026-11-29. The increment includes delivery confirmation, product search/aliases, location-scope controls, limited individual financial grants and purchase-order cancellation. Its code is part of the production baseline deployed on 2026-12-06; see the deployment record below.
- **Migration 0009 — receiving confirmation and product aliases** (`5d15349`): adds the organization-level communication-channel setting, delivery confirmation/notification fields and tenant-scoped `product_search_aliases`.
- **Migration 0010 — delivery stock-entry state** (current PR head): replaces the superseded financial/integration migration with delivery stock-entry fields only. Supplier invoices, accounting postings, payments and integration schemas are excluded from this release; integrations remain future work.
- **Schema integration checks:** current CI asserts that the deferred financial/integration tables are absent and validates the delivery stock-entry columns.
- **Delivery confirmation:** implements the separate confirmation event, configurable organization communication channel, stock-entry state (`entered` / `delegated`) and audit trail. Delegation remains open until a separately authorized member completes the stock entry; no individual assignee is selected.
- **Route/service wiring corrections:** intermediate CI runs exposed namespace/reference errors. These were corrected in the service, integration test and front controller. The syntax and migration/seed/security stages then passed.
- **Integration test failure and correction:** run `45506515596` failed in the delivery-confirmation scenario with `Nemate dozvolu za potvrdu otpremnice.` The fixture creates a custom `integration_a` role, not one of the four seeded pilot roles, and had not granted it `delivery.confirm`. Commit `43f23e2` grants that exact permission to the test role; the authorization check in the application was not weakened.
- **CI verification after the fixture correction:** run `45507344818` passed both PHP 8.4 and 8.5. The subsequent documentation commits `497731b` and `f16a3d7` also passed CI on both PHP versions (runs `45507684439` and `45507712176` respectively). Earlier failed runs remain in Actions history as debugging history; the latest branch head is green.
- **Documentation expanded:** `docs/PRODUCT_SEARCH.md`, `docs/DELIVERY_CONFIRMATION.md`, `docs/ADMIN.md` and access-control documentation describe the current implemented scope. Removed README links to deferred financial/integration documents.
- **Current implementation boundary:** product search, supplier resolution, organization membership administration, individual financial permission grants, delivery confirmation and delegated stock-entry completion are implemented and covered by current CI. Invoice capture, accounting postings, payments and connector API/adapters are not part of this release. Production acceptance and independent security review remain outstanding.
- **Verification:** CI #207 passed on PHP 8.4 and 8.5, including migrations, integration tests and HTTP smoke checks; the PHP 8.5 deployment artifact was produced. Merge, production deployment and user acceptance are recorded as separate events.

## 2026-11-23 — MVP scope decisions

- **Delivery priority:** prioritize a usable first operational release over advanced administration. Complete and verify the end-to-end requisition, procurement, purchase-order and receiving workflow; deploy early enough to learn from real use at the pilot locations.
- **Master Admin:** preserve an extensible platform-level authorization foundation, separate from organization roles. Defer the Master Admin page, global user-management UI and configurable role builder until after the first operational release. The future role builder may compose permissions the application already implements; new technical capabilities still require application development.
- **Roles and scope:** the intended model distinguishes café/location managers from functional/system managers, with employees limited to their own requests and procurement retaining central purchasing authority. Functional organizational units are a separate scope dimension from physical locations. The exact visibility scope of functional/system managers remains an open business decision and must be confirmed before implementing that access rule.
- **Product catalog media:** include optional product image and optional external product/reference URL in the near-term catalog scope, alongside the existing note. Product media belongs to the product record, not a supplier mapping. The image should be uploaded and stored as a managed private file; the database stores its reference/path. The URL is an external reference, not an automatically trusted image source.
- **No premature expansion:** do not build the Master Admin interface, inventory, supplier automation or other later-stage modules as part of the first release unless pilot evidence makes them essential.

## 2026-11-23 — repository and release history

- **PR #1 merged:** procurement worklist hold/release actions and location-separated procurement export. Merge commit: `9d2b502aef095b26ca1d69d7444d2ef6b2a71a54`.
- **Production deployment:** deployed the PR #1 application entry-point change by replacing `public/index.php` only. Preserved the previous file as `public/index.php.pre-PR1`; left `.env`, database, `storage`, `vendor` and `.htaccess` untouched.
- **Production smoke test:** authenticated procurement worklist loaded and displayed existing requisition demand.
- **Production functional test:** placed the ARO Asepsolik 1 l line on hold. The application confirmed the status update, and the worklist displayed the line as `Na čekanju` with a release action. This test also identified a missing user-facing display of the hold explanation and insufficiently differentiated lifecycle stages.
- **PR #2 merged:** procurement worklist now exposes hold reasons and derived lifecycle stages for draft allocation, sent orders, partial/full receipt and completed lines. CI passed on PHP 8.4 and 8.5. Merge commit: `f3a8bb7a806beef4def77a9af4a5e50be9231cd2`.
- **Deployment status:** PR #2 was merged but was not separately recorded as a standalone deployment. Its code is included in the later production baseline deployed on 2026-12-06; individual workflow acceptance remains subject to operational testing.

## Release discipline

- CI success is recorded against the exact commit or pull request that ran.
- Production deployment is recorded only after files have actually been installed on the hosting account.
- Functional acceptance is recorded only after the corresponding live workflow has been exercised.
- Do not mark roadmap items complete solely because code has been written.


## 2026-11-25 — Product search implementation

- Added `ProductSearchService` for Serbian Latin/Cyrillic normalization, diacritic and punctuation handling, SKU/barcode matching, and organization-maintained aliases.
- Connected the normalized search to the catalog and procurement worklist while preserving organization scoping and non-product worklist terms.
- Added permission-checked and audited alias create/list/delete operations.
- Added integration assertions for Latin diacritics, Cyrillic transliteration and whitespace/punctuation normalization.
- CI validation pending for this commit.


## 2026-11-25 — Basic organization Admin panel

- Added `AdminService` for organization-scoped member listing, role selection, location assignment, account attachment/creation and membership activation/deactivation.
- Added `/admin` UI for user management and dashboard navigation gated by `users.manage`.
- Existing global user accounts can be attached to another organization without changing their global account or other memberships.
- Deactivation affects only the selected organization membership; it never disables the global user account.
- Only an existing `org_admin` can grant or modify an `org_admin` membership. The last active organization administrator cannot be removed or demoted.
- Added integration coverage for membership creation, role/location assignment, deactivation/reactivation and cross-tenant denial.
- Platform Master Admin, generic role builder and additional privilege UI remain outside this basic Admin scope.
- CI validation pending for the current branch head.

## 2026-11-25 — Supplier selection and duplicate mapping review

- Confirmed and encoded supplier resolution precedence in the procurement worklist: explicit requisition selection first; otherwise one active product-supplier mapping; otherwise the preferred active mapping when multiple mappings exist.
- Multiple active mappings without a preferred supplier are treated as ambiguous rather than guessed. The worklist and location-separated export now tell the procurement user that a choice is required; no active mapping is labelled separately.
- Expanded integration coverage for the single non-preferred mapping, ambiguous multiple mappings, preferred mapping resolution and duplicate mapping rejection.
- The supplier administration route already surfaces the duplicate-link validation message and leaves the existing mapping available for editing; no duplicate row is created.
- Changes are on the open draft PR #7. CI and production acceptance are pending for this increment.


## 2026-11-25 — Individual financial privileges (implementation in progress)

- Added migration 0012 with organization-scoped individual membership grants for financial review, invoice management, posting and payment management.
- Extended authorization to resolve permissions from either the membership's assigned role or an individual grant, while retaining active-account and tenant checks.
- Added organization-admin-only grant/revoke methods and an Admin panel control for each membership.
- Grant-set changes are audited with before/after permission codes; current grant rows retain who granted each privilege and when.
- Added integration coverage for grant, revocation, granting administrator attribution and cross-organization isolation.
- CI validation pending. Financial invoice, posting and payment services must enforce their respective write permissions when implemented.


## 2026-11-25 — Documentation alignment for individual financial privileges

- Updated `docs/ADMIN.md` to define the four organization-scoped financial grants, the organization-admin-only grant boundary and the distinction between view and write capabilities.
- Updated `docs/ORGANIZATION_AND_ACCESS.md` and `docs/ARCHITECTURE.md` to distinguish role-derived permissions from individual membership grants and to preserve tenant isolation.
- Updated `docs/AUDIT.md` with the `admin.membership_permissions.updated` event and grant attribution semantics.
- Updated `docs/TESTING.md` with migration, grant/revoke, inactive-context, cross-tenant, audit-atomicity and permission-separation checks.
- Updated `docs/PAD.md` and `docs/ROADMAP.md` to distinguish the financial grants from the still-unimplemented `requisition.view_organization` privilege and the deferred platform Master Admin/role builder.
- Updated README documentation links. These are documentation changes only; they do not indicate CI verification, merge or deployment.


## Purchase-order cancellation — 2026-11-25

- Draft cancellation: permitted to the draft creator, Procurement, Finance and organization Admin.
- Sent (`ordered`) cancellation: restricted to Procurement, Finance and organization Admin; ordinary users cannot cancel sent orders.
- Partially or fully received orders cannot be cancelled. Cancelling a sent order releases requisition demand only if no other active order allocation remains.
- Organization communication-channel settings remain future work in the Admin panel and are not included in this release.


## 2026-11-27 — Location scope and purchase-order cancellation corrections (PR #7)

- Added migration 0013 with explicit membership location scope. Existing Procurement memberships are migrated to organization-wide scope; other memberships remain assigned-location scope.
- Added Admin controls to grant/revoke all-location scope independently of role assignment. New Procurement memberships default to all locations; Admin can restrict them to selected locations. Scope changes are included in membership audit snapshots.
- Authorization now enforces all-location scope server-side while retaining active membership, active user, active organization, active location and tenant checks.
- Replaced hard-coded cancellation role checks with dedicated purchase_order.cancel_any permission assigned to Procurement, Finance and organization Admin.
- Corrected draft cancellation so an active creator can cancel their own draft without requiring purchase_order.manage; scope checks still apply to all allocated locations. Sent orders remain restricted to the explicit cancellation permission.
- Privileged members with purchase_order.cancel_any (Procurement, Finance and organization Admin) bypass per-location scope checks for cancellation while retaining active-membership and organization/tenant checks. This permits central Finance/Admin to cancel a sent order spanning locations they are not individually assigned to.
- Added integration coverage for assigned vs organization-wide location scope, creator cancellation without purchase-order management permission, and Finance cancellation of a sent order allocated to a different active location outside the actor's assigned scope.
- CI #229 passed on PHP 8.4 and 8.5, including migrations, security checks, database integration checks and HTTP smoke tests. The PHP 8.5 deployment package build/upload steps also passed. This is CI verification only; no merge or production deployment is recorded.



## 2026-12-03 — Supplier registry, Octopus import and location-manager catalog access (PR #12)

- Added supplier legal registry attributes and organization-scoped supplier import staging through migrations 0015 and 0016.
- Added reviewed Octopus XLSX matching and import flow: valid PIB, then registration number; ambiguous, name-only and placeholder-identifier cases require explicit resolution; excluded source rows are not automatically created.
- Preserved matched supplier IDs and existing product-supplier mappings. Supplier deactivation disables mappings without deleting them; reactivation does not silently restore mappings.
- Limited supplier import batches to 500 data rows to match the preview limit.
- Granted `catalog.manage` to location managers through the seed and migration 0017 across existing organizations. This permission covers product/category maintenance but does not grant supplier-registry or supplier-mapping administration.
- Added integration coverage for supplier staging/matching/manual resolution/approval/apply, data preservation, lifecycle behavior and manager catalog permissions.
- PR #12 was subsequently merged to main on 2026-12-06. The reviewed PR head was bbd3d187a344def7aca1bc6330c844ee515df872; merge commit: e13880a281e8043b5b8bbacf9da35cd28f70b17b. Exact-commit CI run #429 passed on PHP 8.4 and 8.5. See the 2026-12-06 release entry below.
- Production deployment and migration state are recorded separately below. The merge/deployment does not mean that the staged Octopus supplier batch was imported into live supplier records.


## 2026-12-04 — Receiving idempotency and transaction reliability

- Added per-form idempotency keys and payload fingerprints for delivery receipts. Identical retries return the original delivery; reusing a key with changed data is rejected.
- Added bounded full-transaction retries for InnoDB deadlocks and lock-wait timeouts to requisition creation, purchase-order draft creation/confirmation/cancellation and delivery receiving.
- Added two-process concurrency coverage for duplicate requisition creation, plus integration checks for idempotent delivery replay and retryable database error classification.
- Added migration `0018_delivery_idempotency.sql`; existing delivery rows remain compatible with nullable request keys.

## 2026-12-06 — PR #12 merged and production deployment

- **Merge:** PR #12 (supplier legal registry, staged Octopus XLSX import, location-manager catalog permission and receiving reliability) was merged to main. Reviewed PR head: bbd3d187a344def7aca1bc6330c844ee515df872; merge commit: e13880a281e8043b5b8bbacf9da35cd28f70b17b.
- **Exact-commit CI:** GitHub Actions run [#429](https://github.com/nebilebilekulus/procura/actions/runs/47592829179) passed both PHP 8.4 and PHP 8.5 quality jobs. Both jobs passed Composer validation/install, PHP syntax checks, schema migrations, Be Well reference seed, security unit checks, MariaDB integration tests and HTTP smoke tests. The PHP 8.5 job also built and uploaded the production deployment package.
- **Receiving reliability:** bounded full-transaction retries handle retryable InnoDB deadlocks and lock-wait timeouts in requisition creation, purchase-order draft creation/confirmation/cancellation and delivery receiving. Concurrency tests cover duplicate requisition creation, cancellation/reservation interactions and receiving.
- **Delivery idempotency:** migration 0018 adds per-organization / purchase-order / receiving-member idempotency keys and request fingerprints. Identical request retries return the original delivery; changed payloads using the same key are rejected.
- **Supplier registry:** migrations 0015–0016 add legal registry fields and staged import tables. Import matching and apply require explicit review for ambiguous or name-only matches; existing supplier IDs and product-supplier mappings are preserved by design.
- **Location-manager permissions:** migration 0017 grants catalog.manage to location-manager roles. It does not grant supplier.manage.
- **Production deployment:** the operator confirmed that the application package was deployed on 2026-12-06 and that the production migration ledger records migrations 0001–0018, including 0015–0018. The SQL migrations were applied through phpMyAdmin and their checksums recorded in schema_migrations. This is an operator-confirmed record, not an independent live-server audit.
- **Post-deployment operation:** the operator reported that the application returned to service after a temporary HTTP 503 and that the separate 249-product catalog import completed successfully. This catalog import is not the staged Octopus supplier import.
- **Not claimed as complete:** no live Octopus supplier import is recorded; no completed backup-restore rehearsal, independent security review or formal acceptance at all three pilot locations is claimed.
