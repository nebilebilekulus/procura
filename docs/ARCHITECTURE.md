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

## Identity and authorization

- Invite-only account creation for the pilot.
- Users belong to organizations through memberships.
- Roles are configurable; permissions are enforced server-side.
- Location access is explicit and checked on every relevant operation.
- Platform administration is separate from tenant administration.

## Data and migrations

- Use UUIDs for application-level identifiers where practical.
- Store schema changes as ordered, immutable migration files.
- Never edit an already-applied migration; add a new one.
- Keep seed data separate from schema migrations.
- Use transactions for multi-record business operations.
- Use explicit decimal types for quantities and money; never floating point for financial values.
- Store timestamps consistently in UTC and render in the organization/user timezone.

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
