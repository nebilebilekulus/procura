# PROCURA — Architecture baseline

**Status:** Initial architecture baseline; subject to revision through documented decisions.

## Deployment stages

### Pilot
- PHP 8.5
- MariaDB 10.11
- Existing cPanel hosting
- Browser application at nabavka.pantic.rs

### Future SaaS platform
- Next.js frontend
- PostgreSQL database
- Independently deployable backend/API
- Hosting selected based on cost, operational needs, data residency and support

The future stack is a planned evolution, not automatic portability. MariaDB and PostgreSQL differ in SQL behavior, types, indexes and constraints. Portability will be protected through explicit migrations, conservative SQL, tests and a documented migration rehearsal.

## Architectural boundaries

- HTTP layer: routing, request parsing and response formatting.
- Application layer: use cases and orchestration.
- Domain layer: procurement rules and state transitions.
- Infrastructure layer: database access, sessions, email and file storage.
- Modules: organization, identity/access, catalog, suppliers, requisitions, purchase orders, receiving and audit.

Domain rules must not depend on MariaDB-specific syntax or be embedded in templates/controllers.

## API-first

The browser UI calls application services through controlled interfaces intended for a versioned HTTP API. Initial API prefix: /api/v1. External integrations are not part of MVP unless approved.

## Tenant isolation

Every tenant-owned record must carry an organization scope directly or through a rigorously enforced parent relationship. Every read and write derives tenant scope from authenticated membership, never from an organization ID supplied by the browser. Tenant isolation must be tested with at least two organizations before SaaS release.

## Identity, roles and authorization

- Invite-only account creation for the pilot.
- Users belong to organizations through memberships.
- A role is a reusable set of permissions; a permission represents an application capability; a membership is assigned a role; and organizational scope limits where the permission applies.
- A membership may also receive narrowly whitelisted individual permission grants within one organization. Effective authorization is the union of role permissions and individual grants, but both remain subject to active user, membership, organization and applicable scope checks.
- Individual grants are tenant-bound to `organization_id` + `membership_id`; they never transfer with a global user account to another organization. Grant administration is restricted to authorized organization administrators and is audited.
- Permissions are enforced server-side on every relevant read and write. Hiding a UI control is not authorization.
- Location access is explicit and checked on every relevant operation.
- Functional organizational units/departments must be modeled separately from physical locations when functional managers need cross-location visibility. A requisition may therefore need both a physical destination location and a functional owner/unit, in addition to its requesting membership.
- Platform-level Master Admin is distinct from organization-level administrator roles. Keep platform-level authority and tenant-level permissions separate so a future Master Admin console can be added without rewriting the authorization model.
- The initial release implements only the user/role/scope administration necessary for safe operation. The PR #7 pilot increment adds a narrowly scoped Admin control for four individual financial grants (`financial.view`, `financial.invoice.manage`, `financial.posting.manage`, `financial.payment.manage`). Global user overview, arbitrary privilege assignment and configurable role builder remain deferred. The future role builder can combine permissions already implemented; it cannot create new technical capabilities without code.
- Never infer broad visibility for functional managers. Enforce only the explicitly approved scope.

## Catalog media and external references

- Product image and external reference URL are optional product-level attributes.
- Store uploaded image files in managed private storage, preferably outside the public web root. Persist only a generated storage key/path and metadata in MariaDB; do not store image binary data in the product row.
- Validate file size and actual image content (not just filename/MIME supplied by the browser); allow a deliberately small set of raster formats and generate safe server-side filenames.
- Serve images through an application-controlled, authorization-aware route where practical. Do not accept arbitrary filesystem paths from the client.
- Validate external URLs (allow only http/https) and escape them when rendered. Treat them as untrusted external references; do not fetch remote content or use remote URLs as uploaded images.
- Keep file replacement/deletion lifecycle explicit so product edits do not orphan files. A missing image must never prevent catalog listing or product use.

## Data and migrations

- Use UUIDs for application-level identifiers where practical.
- Store schema changes as ordered, immutable migration files.
- Never edit an already-applied migration; add a new one.
- Keep seed data separate from schema migrations.
- Use transactions for multi-record business operations.
- Use explicit decimal types for quantities and money; never floating point for financial values.
- Store timestamps consistently in UTC and render in the organization/user timezone.
- Keep new columns nullable/optional when the business field is optional; preserve compatibility with existing product records and deployments.

## Audit and security

- Audit actor, tenant, action, entity, timestamp and relevant before/after metadata for material changes.
- Hash passwords using PHP password_hash/password_verify.
- Use prepared statements, CSRF protection for browser state changes, secure cookies, output escaping and authentication rate limits.
- Secrets live outside the repository.
- Uploaded files must be validated, stored outside the public web root where possible, and served through authorization checks.

## Procurement invariants

- A purchase order belongs to one supplier.
- A purchase order may consolidate demand from multiple locations/requisition lines.
- One purchase order may be fulfilled by multiple deliveries.
- Allocations must not exceed requested quantities without an explicit, audited exception.
- Partial receipt does not silently close a requisition line.
- Requisition status and purchase-order lifecycle are separate state machines.

## Migration strategy

1. Freeze and document the MariaDB schema.
2. Create PostgreSQL migrations from the canonical data model.
3. Export and transform data using deterministic scripts.
4. Validate row counts, foreign keys, quantities, statuses and audit history.
5. Run the same acceptance tests against both database implementations.
6. Perform a rehearsal migration and rollback test.
7. Cut over only after a verified backup and defined downtime window.

No production cutover without a tested rollback plan.



## Supplier registry and controlled import

The supplier record carries legal identity and classification attributes (PIB, registration number, JBKJS, VAT registration, customer/supplier flags) alongside operational contact and commercial information. Supplier identity is organization-scoped.

Supplier workbook imports use a staging-and-approval workflow. Matching uses valid legal identifiers before names; ambiguous or placeholder identifiers require an explicit human decision. A source row can be linked to an existing supplier, create a new supplier or be excluded, subject to validation. Applying a batch is version/approval checked and transactional.

Existing supplier primary keys and foreign-key references must be preserved when a legal record is matched or corrected. Product-supplier mappings are independent business relationships: import must not delete them. Deactivation disables related mappings and preferred status without deleting the mapping rows; reactivation does not automatically reactivate those relationships.

Supplier administration and import require `supplier.manage`. The `catalog.manage` permission granted to location managers is intentionally narrower and does not imply supplier administration.


## Product–supplier relationship cardinality and invariants

The product/supplier relationship is many-to-many and is represented by the organization-scoped `product_suppliers` mapping entity, not by a single supplier field on the product:

- One product may have multiple active supplier mappings; one supplier may map to multiple products.
- The same product/supplier pair must not have duplicate active mappings within an organization.
- A product may have at most one active preferred supplier mapping at a time. Replacing the preferred supplier must be transactional and audited.
- Mapping-specific attributes (for example supplier SKU/name, order unit, conversion, price or commercial terms where supported) belong to the mapping, not the product or supplier master record.
- Deactivating one mapping must not delete other mappings or historical order/receipt references. Supplier deactivation disables related mappings without deleting their history; reactivation requires deliberate review rather than silently reactivating mappings.
- Imports and cleanup operations must preserve supplier/product identifiers, valid foreign keys, product images and audit history.

These are domain invariants. The completeness of the current manual supplier/mapping UI is tracked separately in [Supplier registry](SUPPLIER_REGISTRY.md) and Issue #18.
