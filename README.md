# PROCURA

Modular procurement management platform. The first pilot is planned for Be Well (Zvezdara, Voždovac and Zemun), with a multi-tenant SaaS architecture as the long-term product direction.

## Current development target

MVP runtime: PHP 8.5 + MariaDB 10.11 on the existing hosting account.

Planned evolution: Next.js + PostgreSQL when budget and operational requirements justify the migration.

The application must remain modular and API-first so business rules and the data model are not coupled to the initial hosting stack.

## Repository status

The repository contains the procurement pilot workflow from catalog and supplier setup through requisitions, purchase orders and delivery receiving, with tenant/location authorization, audit history and exact DECIMAL(18,4) quantity arithmetic. The initial procurement worklist (PR #1) is deployed to the Be Well pilot hosting and has passed an initial authenticated production smoke/hold-action test. PR #2, which adds visible hold reasons and distinct procurement lifecycle stages, is merged to `main` and passed CI on PHP 8.4 and 8.5, but has not yet been deployed or functionally verified in production. Broader user acceptance at all three locations, backup/restore rehearsal and independent security review remain open.

## Core principles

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
- [Product search and aliases](docs/PRODUCT_SEARCH.md)
- [Delivery confirmation](docs/DELIVERY_CONFIRMATION.md)
- [Goods and financial lifecycle review](docs/FINANCIAL_REVIEW.md)
- [Accounting integration model](docs/ACCOUNTING_INTEGRATIONS.md)
- [Organization, roles and access](docs/ORGANIZATION_AND_ACCESS.md)
- [Organization Admin panel](docs/ADMIN.md)
- [Audit log](docs/AUDIT.md)
- [Security review](docs/SECURITY_REVIEW.md)

Never commit passwords, API keys, database dumps, customer data, or real supplier credentials. Use environment configuration for secrets.
