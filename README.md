# PROCURA

Modular procurement management platform. The first pilot is planned for Be Well (Zvezdara, Voždovac and Zemun), with a multi-tenant SaaS architecture as the long-term product direction.

## Current development target

MVP runtime: PHP 8.5 + MariaDB 10.11 on the existing hosting account.

Planned evolution: Next.js + PostgreSQL when budget and operational requirements justify the migration.

The application must remain modular and API-first so business rules and the data model are not coupled to the initial hosting stack.

## Repository status

The repository contains the initial schema and seed, PHP bootstrap, secure-session and CSRF primitives, login/logout and organization-selection routes, authentication and authorization services, and initial tests. It has not been deployed or integrated against the pilot database.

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
- [Deployment](docs/DEPLOYMENT.md)
- [Testing](docs/TESTING.md)
- [Catalog import policy](docs/CATALOG_IMPORT.md)

Never commit passwords, API keys, database dumps, customer data, or real supplier credentials. Use environment configuration for secrets.
