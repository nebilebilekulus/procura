# PROCURA — Development roadmap

## Delivery principle

The immediate objective is to put a reliable, usable first release into live operation as soon as practical, observe real workflows at the pilot locations, and fix the issues that appear. Avoid expanding scope with administration screens or speculative features before the operational procurement flow works end to end.

Keep the architecture extensible where this prevents expensive rework (identity, authorization, organizational scope, media storage and migrations), but defer non-essential UI and advanced administration.

A feature is not complete merely because code exists: distinguish implementation, CI verification, production deployment and user acceptance.

## Stage 0 — Foundation
- [x] Repository and documentation
- [x] Runtime/bootstrap and configuration
- [x] Database connection and migration runner
- [x] Health check without exposing secrets
- [x] Automated test harness
- [x] Deployment and backup procedure (documented; rehearsal pending)

## Stage 1 — Identity and organization
- [x] Login/logout routes and secure session foundation (integration test pending)
- [x] Organization membership lookup and organization selection
- [x] Server-side permission and location-scope query services
- [x] CSRF protection and failed-login throttling foundation
- [x] CLI administrator provisioning and initial role/permission seed
- [ ] End-to-end authentication and tenant-isolation tests (DB integration and authenticated HTTP execution pending)
- [x] Anonymous HTTP smoke test script with route, cookie and CSRF checks (execution pending)
- [x] Audit log schema and append-only application writer (integration tests pending)
- [x] Implement explicit physical-location scope for Procurement (organization-wide by default; Admin can restrict/change it) and permission-based purchase-order cancellation; privileged central cancellation is not blocked by an actor's assigned-location list, while tenant/activity checks remain enforced. Full functional-unit matrix remains future work
- [ ] Add functional organizational units/departments as a scope dimension alongside locations, where required by the approved pilot rules
- [ ] Preserve a platform-level Master Admin capability in the authorization model, separate from organization roles; defer its administration UI until after the first operational release
- [ ] Later: Master Admin user overview, role/permission assignment and configurable role builder; not MVP launch blockers

## Approved authorization and organizational-scope decisions

The following rule is approved for the role/scope design; implementation and the complete pilot matrix are still pending.

- A user's job title is descriptive only. It must never grant permissions by itself.
- Keep **role**, **organizational scope** and **additional privileges** as separate concepts:
  - Role defines the actions a user may perform.
  - Organizational scope defines the locations and/or functional organizational units to which those actions apply.
  - Additional privileges grant narrowly defined capabilities beyond the default scope and must be explicitly assigned.
- A functional/system manager sees requisitions from their assigned functional organizational unit(s) by default, across physical locations where those units operate.
- An authorized organization administrator may additionally grant that manager organization-wide requisition visibility. This is an explicit read-scope privilege, not an automatic consequence of a title or role.
- Organization-wide visibility does **not** grant permission to edit/manage requisitions, administer the catalog or suppliers, create/confirm central purchase orders, receive deliveries, or view restricted purchasing/financial data. Those actions require their own permissions.
- Café/location managers retain their separate location-based operational authority, including the agreed ability to administer requisitions/orders within their authorized location scope.
- Ordinary users can create requisitions and view only their own requisitions, subject to tenant and applicable organizational constraints.
- Each requisition must retain both its physical destination location and its functional organizational unit, as well as its submitting user. This allows functional managers to follow their unit across locations without merging or losing location-level allocation.
- The Admin panel must support explicit assignment/revocation of approved additional privileges and show who granted them. PR #7 brings forward the limited financial grant controls; this does not implement the separate `requisition.view_organization` grant. Never simulate either capability through job titles or broad role defaults.
- Authorization must be enforced server-side in service/query layers, not only by hiding UI controls. Tests must cover default functional scope, explicitly granted organization-wide read scope, cross-tenant isolation, and the separation between read visibility and management actions.

Suggested permission key for the future narrow privilege: `requisition.view_organization`. Treat this as a design identifier, not an implemented permission until it is added with migration/seed, service enforcement and tests.

## Stage 2 — Catalog and suppliers
- [x] Initial tenant-scoped category and product service (database integration tests pending)
- [x] Unit-of-measure reference lookup
- [x] Supplier directory and product-supplier mappings (database integration tests pending)
- [x] Supplier and product-mapping administration screen (create suppliers, map/edit/deactivate product links; verification pending)
- [x] Preferred supplier mapping replacement is transactional and audited
- [x] Product and supplier deactivation with audit history (integration execution pending)
- [x] Product and supplier edit workflows (audited service operations; integration execution pending)
- [x] Product replacement lineage schema and expanded canonical units (migration authored; DB execution pending)
- [x] Product replacement service (atomic create-new + retire-old, linked lineage and audit; integration execution pending)
- [x] Initial product catalog web screen (list, search, create, edit, deactivate, inactive history; HTTP/DB verification pending)
- [x] Category edit and safe deactivation service (integration execution pending)
- [x] Category administration screen (create, edit, safe deactivation; verification pending)
- [ ] Unit-of-measure administration screen (requires platform-wide reference-data governance)
- [x] XLSX upload, private source preservation, checksum and tenant-scoped staging (migration authored; runtime verification pending)
- [x] Initial row validation and batch preview (unit/category/duplicate checks; runtime verification pending)
- [x] Explicit row mapping, version-bound approval and transactional live apply (runtime verification pending)
- [ ] MariaDB integration tests for catalog permissions, tenant isolation, uniqueness and unit conversions
- [x] Add optional product image and optional external product/reference URL, retaining the existing product note (implemented in PR #5 and included in the deployed baseline)
- [x] Validate uploaded image type/size, store files privately (outside public web root where possible), and serve through an authorized application route; store only the managed file reference/path in the database (implemented in PR #5; production configuration still requires review)
- [x] Validate external URL scheme and render it safely; do not fetch remote images automatically or make the URL a trusted source (implemented in PR #5)

## Stage 3 — Requisitions
- [x] Domain rules documented in docs/REQUISITIONS.md (line-level statuses, duplicate key, quantity exception, authorization and audit)
- [x] Requisition service and tenant/location-scoped reads (CI integration and HTTP checks passed)
- [ ] Mobile-friendly request entry
- [x] Concurrency-safe duplicate-demand protection (CI integration checks passed)
- [x] Explicit additional-quantity approval and immutable adjustment history (CI integration checks passed)
- [x] Requisition line state machine and hold/release reasons (CI integration checks passed)
- [x] Initial procurement worklist (aggregated active demand, location traceability, status/search filters; CI passed and production smoke test completed after PR #1)
- [x] Procurement lifecycle visibility (draft allocation, sent order, partial/full receipt stages, visible hold reason; implemented in PR #2 and included in the 2026-12-06 production baseline; workflow-specific acceptance remains pending)

## Stage 4 — Orders and receiving
- [x] Supplier purchase-order draft and confirmation service (CI integration checks passed; UI pending)
- [x] Purchase-order statuses: `draft` → `ordered` → `partially_received` → `received`, with cancellation from `draft` or `ordered` under the role, creator and location-scope rules documented below. Partial or full receipt blocks cancellation.
- [x] Demand allocations across requisition lines and locations (CI integration checks passed)
- [x] Delivery-note receiving service and audit trail (MariaDB integration checks passed on PHP 8.4 and 8.5)
- [x] Partial receipt and discrepancy handling (MariaDB integration checks passed on PHP 8.4 and 8.5)
- [x] Shared exact DECIMAL(18,4) arithmetic across requisitions, purchasing, receiving and procurement UI; boundary tests passed on PHP 8.4 and 8.5
- [x] Initial receiving screen: outstanding orders, delivery-note metadata, partial quantities, allocation to original requisitions and discrepancy notes (CI run 84 passed on PHP 8.4 and 8.5)
- [ ] Audit trail and basic reports
- [ ] End-to-end operational verification of requisition → procurement → order → partial/full receiving → closure

## Stage 5 — First operational release and pilot hardening
- [x] Deploy merged procurement lifecycle/hold-reason code (included in 2026-12-06 production baseline); [ ] complete role-based workflow acceptance
- [ ] Complete remaining blocking UI and authorization gaps identified by the role/scope review
- [ ] Verify catalog image and URL workflows against production storage/configuration and intended user roles
- [ ] Security review (initial receiving review documented; exact DECIMAL(18,4) arithmetic remediation passed CI on PHP 8.4 and 8.5; independent review and acceptance remain)
- [ ] Backup/restore rehearsal
- [ ] Performance checks
- [ ] User acceptance testing at all three pilot locations
- [ ] Operational documentation and short staff instructions
- [ ] Record pilot defects and prioritize fixes from actual usage


## Next version — Responsive UI/UX

- [ ] Rework and validate the interface for desktop and mobile, including the Admin page’s forms, location controls and member table. Improve spacing, alignment, labels and touch-friendly controls, and verify key workflows at both viewport sizes.

## Next version — User account management

- [ ] Add an authorized administrator workflow to set/reset a user's password, with safe handling and audit logging.
- [ ] Clarify the Serbian password-change acknowledgement; use: “Razumem da će nova lozinka važiti za ovaj nalog u svim organizacijama u kojima je član.”
- [ ] Make organization membership activation/deactivation clear and easy to use; document that deactivation removes access to this organization only.
- [ ] Define and implement safe account deletion rules, distinguishing removal of one organization's membership from deletion of a global account shared across organizations; preserve referential integrity and audit history.

## Later release — Administration and expansion
- [ ] Master Admin interface for global user overview and account lifecycle
- [ ] Master Admin role/permission assignment UI
- [ ] Configurable role builder using permissions already supported by the application
- [ ] Further organization-wide reporting and administration, based on pilot needs

## Future evolution
- Supplier calendars and minimum order rules
- Hub receiving and inter-location transfers
- Inventory module
- Integrations and automation
- Next.js + PostgreSQL migration
- Multi-tenant SaaS commercialization

## Release gate

The first operational release is ready only when the critical workflow can be completed by the intended roles, tenant/location/functional scopes are enforced server-side, no critical security or data-integrity issue remains, and the workflow has been exercised in production with pilot users.


## Basic organization Admin panel (PR #7)

The user-facing scope was brought forward for the current pilot: organization administrators with `users.manage` can create or attach a user membership, assign one existing pilot role, assign one or more active locations, and activate/deactivate the membership. This does not include platform Master Admin, generic role/permission builder, password reset, invitations/email delivery or the additional organization-wide requisition visibility privilege.


## Pilot review findings — procurement and suppliers (2026-11-25)

- [x] Supplier resolution in the procurement worklist: an explicit supplier selected on the requisition takes precedence; otherwise a single active product-supplier mapping is selected even if it is not marked preferred; when multiple active mappings exist, the preferred mapping is selected; multiple active mappings without a preferred mapping remain unresolved and are explicitly labelled as requiring a choice. No supplier mapping is not conflated with an ambiguous mapping.
- [x] Duplicate product-supplier mapping response: the service rejects an already-active duplicate with a clear “već povezan” message; the supplier screen displays the error and retains the existing mapping in the list with an edit action, rather than creating a second link.
- [x] Procurement overview and export distinguish an ambiguous supplier choice (“Više povezanih dobavljača — potreban izbor”) from a product with no active supplier mapping (“Dobavljač nije povezan”).


## Individual financial privileges — implemented and CI-verified (2026-11-25)

- [x] Add organization-scoped individual grants keyed by membership and permission; the granting administrator is recorded on each current grant.
- [x] Extend server-side authorization to accept either role permissions or individual membership grants while still validating active membership, user and organization.
- [x] Restrict grant administration to an active organization administrator and whitelist the four financial capabilities; do not expose user, role, organization or platform administration permissions as individual grants.
- [x] Add Admin panel controls to grant/revoke financial review, invoice, posting and payment capabilities per membership.
- [x] Record every effective grant-set change in the organization audit log with before/after permission codes.
- [x] Validate migration 0012, grant/revoke behavior, audit and tenant isolation in CI on PHP 8.4 and 8.5 (CI #207).
- [ ] Enforce the distinct financial write permissions in the invoice, posting and payment services as those workflows are implemented; UI controls do not substitute for service-level authorization.


## Delivery confirmation alignment — 2026-11-25

- [x] Remove individual assignee selection from delivery confirmation; delegation is a functional handoff to procurement, management, finance or another authorized person.
- [x] Allow any active member with `delivery.confirm` and receiving-location access to complete the delegated stock entry; retain actor/time audit on completion.
- [x] Keep the legacy assignee column unused and NULL for compatibility; do not rewrite applied migration history.


## Current scope clarification — 2026-11-25

- Purchase-order transitions include `draft` → `ordered` → `partially_received` → `received`, plus cancellation from `draft` or `ordered`. A draft may be cancelled by its creator (with active membership and access to every allocated location) or by a member with `purchase_order.cancel_any`. A sent order (`ordered`) may be cancelled only by a member with `purchase_order.cancel_any` (assigned to Procurement, Finance and organization Admin); this central permission is not constrained by the actor's assigned-location list. Tenant and active-membership checks remain mandatory. Orders with partial or full receipts cannot be cancelled. Cancelling a sent order releases requisition demand only when no other active purchase-order allocation remains.
- The organization communication channel is currently stored per organization but has no application setting UI. Add its management to the Admin panel in a future version; do not add it to this release.
- Supplier invoices, accounting postings, payments and external-system integration schemas/services are not part of the current release. Integrations remain future work.
- The organization Admin panel and individual financial permission controls were implemented in PR #7, merged on 2026-11-29 and included in the production baseline deployed on 2026-12-06. Workflow-specific user acceptance remains separate.



## Supplier registry and location-manager catalog maintenance — PR #12

**Merged to main and deployed on 2026-12-06.** The exact merge commit, CI evidence and operator-confirmed migration state are recorded in the production baseline snapshot below.

- [x] Add legal registry fields for suppliers: PIB, registration number, JBKJS, VAT status, customer and supplier flags (migration 0015).
- [x] Add organization-scoped supplier import staging and match-reason tracking (migration 0016).
- [x] Implement staged XLSX supplier matching, explicit manual resolution, approval and transactional apply.
- [x] Preserve matched supplier IDs and existing product-supplier mappings during import.
- [x] Make supplier deactivation disable mappings without deleting them; do not automatically reactivate mappings when the supplier is reactivated.
- [x] Align import batch maximum with preview capacity: 500 data rows.
- [x] Grant location managers `catalog.manage` for product and category maintenance across existing organizations (migration 0017 and seed).
- [x] Keep `catalog.manage` separate from `supplier.manage`.
- [x] Add integration assertions for the new import and permission paths; recorded branch CI passed on PHP 8.4 and 8.5.

### Remaining operational assurance and acceptance

- [ ] Re-check all changed route-level permission, tenant and CSRF boundaries.
- [ ] Complete source-level functional audit of catalog, supplier, requisition, purchase-order, receiving and report workflows.
- [ ] Verify actual production category assignments (including the previously reported “Higijena” mapping) against a safe database export; source code alone cannot prove live data is corrected.
- [ ] Establish and document a repeatable supported migration execution procedure for future cPanel releases; the 2026-12-06 migrations were applied manually through phpMyAdmin and checksums were recorded.
- [ ] Complete backup/restore rehearsal and production migration rehearsal.
- [ ] Complete independent security review and user acceptance.
- [x] PR #12 merged and production deployment separately confirmed on 2026-12-06 (see docs/DEPLOYMENT.md).

Do not mark these remaining gates complete based on CI success alone.

## Production baseline snapshot — 2026-12-06

The following release state supersedes older notes that describe PR #7 or PR #12 as open/unmerged:

- PR #7 was merged on 2026-11-29. Its receiving, procurement, catalog-search/alias and organization-administration functionality is part of the deployed baseline.
- PR #12 was merged on 2026-12-06 and deployed to production, as confirmed by the operator. Merge commit: e13880a281e8043b5b8bbacf9da35cd28f70b17b.
- The operator confirmed the production migration ledger through 0018. Migrations 0015–0018 are recorded as applied.
- Exact-commit CI run #429 passed PHP 8.4 and PHP 8.5 quality jobs, including migrations, seed, security checks, MariaDB integration and HTTP smoke tests. The PHP 8.5 deployment package was built and uploaded.
- The Octopus supplier import is implemented and deployed as a capability; no live supplier-import batch is confirmed as applied.
- Backup/restore rehearsal, independent security review and formal acceptance at all three pilot locations remain open.

The checkbox lists above track implementation scope and may include items whose operational verification is still pending. Do not interpret [x] as proof of production deployment or acceptance; use the release-state evidence above and the deployment/change log.
