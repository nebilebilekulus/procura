# PROCURA

Modular procurement management platform. The first pilot is planned for Be Well (Zvezdara, Voždovac and Zemun), with a multi-tenant SaaS architecture as the long-term product direction.

## Current development target

MVP runtime: PHP 8.5 + MariaDB 10.11 on the existing hosting account.

Planned evolution: Next.js + PostgreSQL when budget and operational requirements justify the migration.

The application should remain modular and service-oriented so business rules and the data model are not coupled to the initial hosting stack. The current pilot is primarily server-rendered PHP; a complete public/versioned API is not yet implemented.

## Repository status

The current main baseline includes the procurement pilot workflow from catalog and supplier setup through requisitions, purchase orders and delivery receiving, with tenant/location authorization, audit history and exact DECIMAL(18,4) quantity arithmetic.

- PR #7 (receiving, procurement and organization administration) was merged on 2026-11-29.
- PR #12 (supplier legal registry, staged Octopus XLSX import, location-manager catalog permission and receiving idempotency/concurrency hardening) was merged on 2026-12-06. Merge commit: e13880a281e8043b5b8bbacf9da35cd28f70b17b; reviewed PR head: bbd3d187a344def7aca1bc6330c844ee515df872.
- The merged commit passed GitHub Actions run [#429](https://github.com/nebilebilekulus/procura/actions/runs/47592829179): PHP 8.4 and 8.5 quality jobs, syntax checks, migrations, seed, security checks, MariaDB integration tests and HTTP smoke tests. The PHP 8.5 job also built and uploaded the deployment package.
- The PR #12 application package and migrations 0015–0018 were subsequently deployed to the Be Well production hosting on 2026-12-06, as confirmed by the operator. The production migration ledger was reported as containing versions 0001–0018. This is an operator-confirmed deployment record, not an independent server-side verification.
- The staged supplier import is a capability of the application; this deployment record does not assert that the Octopus supplier batch was applied to live supplier records.

Deployment, automated CI verification and operational/user acceptance are separate states. Backup/restore rehearsal, independent security review and broader acceptance at all three locations remain open. See [Deployment](docs/DEPLOYMENT.md), [Project timeline](docs/CHANGELOG.md) and [Supplier registry](docs/SUPPLIER_REGISTRY.md).

- Tenant data isolation.
- Location-scoped access and permissions.
- Business rules separated from HTTP/UI code.
- Versioned database migrations.
- Secrets are never committed.
- Auditability for material procurement actions.
- Automated tests for critical workflows.

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Product Architecture Document](docs/PAD.md)
- [Development roadmap](docs/ROADMAP.md)
- [Project timeline and release notes](docs/CHANGELOG.md)
- [Deployment](docs/DEPLOYMENT.md)
- [Testing](docs/TESTING.md)
- [Catalog import policy](docs/CATALOG_IMPORT.md)
- [Supplier registry and Octopus import](docs/SUPPLIER_REGISTRY.md)
- [Product search and aliases](docs/PRODUCT_SEARCH.md)
- [Delivery confirmation](docs/DELIVERY_CONFIRMATION.md)
- [Organization, roles and access](docs/ORGANIZATION_AND_ACCESS.md)
- [Organization Admin panel](docs/ADMIN.md)
- [Audit log](docs/AUDIT.md)

Never commit passwords, API keys, database dumps, customer data, or real supplier credentials. Use environment configuration for secrets.
