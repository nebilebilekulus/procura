# Release and documentation synchronization standard

**Status:** Mandatory project release rule.

## Governing rule

Every PROCURA version/release must have documentation synchronized with the actual code, database changes, tests, package contents and deployment state.

Documentation synchronization is a release requirement, not optional cleanup:

1. **Before deployment:** update and review documentation for the exact release candidate and include those changes in the reviewed release/PR whenever the scope is known.
2. **Immediately after deployment:** record the actual deployment result and reconcile differences between the intended release and what was installed. Complete this in the same deployment work session, immediately after technical verification; do not defer it to a later documentation task.
3. If a change or deviation is discovered only during deployment, record it immediately after deployment and before the release is marked complete.
4. A release is not documentation-complete while its change list, migration state, package identity, deployment status or verification status is stale or ambiguous.

For each release, the release owner must identify affected documents, update them, and verify that links, migration references, status labels and instructions agree. A documentation-only correction must not imply that code, migrations or production behavior changed.

## Required release change list

Every release record must include:
- user-visible functionality and workflow changes;
- permissions, roles, tenant/location scope and authorization changes;
- data model changes, migration identifiers and whether each migration is pending, applied in test, or verified in production;
- imports, exports, integrations and operational behavior;
- security, privacy, audit and data-retention implications;
- bug fixes, known limitations, regressions and deferred items;
- tests executed, exact commit SHA, CI run/result and supported PHP/runtime versions;
- package/artifact identity and checksum where a deployment package is produced;
- deployment date/operator/environment and actual result;
- post-deployment smoke/acceptance checks and unresolved defects;
- backup, rollback and data-preservation notes where relevant.

Do not list planned work as implemented. Do not treat passing CI as production verification or a merged PR as a deployed release.

## Status vocabulary

Use explicit states:
- **RECORDED** — requirement/change is captured.
- **SCOPED** — acceptance criteria and affected areas are defined.
- **IMPLEMENTED** — code or documentation change exists.
- **AUTOMATED TESTED** — relevant automated tests pass.
- **CI VERIFIED** — CI passes for the exact commit SHA.
- **MERGED** — change is on the target branch.
- **PACKAGE VERIFIED** — exact release artifact has been inspected/validated.
- **DEPLOYED** — files/code have actually been installed in the target environment.
- **PRODUCTION VERIFIED** — production checks and relevant workflow acceptance pass.
- **DOCUMENTATION VERIFIED** — all affected documentation matches the release and its actual state.

A stage may be marked complete only with evidence. Where evidence is unavailable, state **UNKNOWN / NOT VERIFIED**; do not infer from source files, merge status or CI.

## Documents to review

Select all documents affected by the change; this is a minimum review map:
- `README.md` — current project/repository state and documentation index.
- `docs/CHANGELOG.md` — dated change list, PR/commit/CI evidence, deployment and acceptance milestones.
- `docs/ROADMAP.md` — implementation state and remaining work; distinguish service, UI and production completion.
- `docs/ARCHITECTURE.md` — domain model, relationships, boundaries and invariants.
- `docs/ORGANIZATION_AND_ACCESS.md`, `docs/ADMIN.md`, `docs/SECURITY_REVIEW.md` — permissions, roles, access, controls and risks.
- Feature documents such as `docs/REQUISITIONS.md`, `docs/PRODUCT_SEARCH.md`, `docs/SUPPLIER_REGISTRY.md`, `docs/DELIVERY_CONFIRMATION.md`, `docs/CATALOG_IMPORT.md` and `docs/AUDIT.md`.
- `docs/TESTING.md` — test instructions, coverage, known gaps and exact evidence.
- `docs/DEPLOYMENT.md`, `database/migrations/README.md` and `database/manual-deploy/README.md` — release steps, migration order, hosting limitations, backup/rollback and live migration state.

If a document is unaffected, leave it unchanged. If documentation is intentionally deferred until immediately after deployment, the release record must name the exact post-deployment update owner/task; the release cannot be marked complete before that update.

## Migration and production-data safeguards

- Never infer production migration state from repository files or branch history. Inspect the live `schema_migrations` ledger and verify expected schema objects.
- Apply only migrations proven pending for the target database. Never replay an already-recorded migration; never edit an applied migration file.
- A failed manual DDL import may partially change schema without writing the migration ledger. Stop, inspect and reconcile before retrying.
- Back up the database and required private files before any production change. Verify the backup is usable.
- Preserve production `.env`, `APP_KEY`, private storage, uploads, imports, product images, product IDs, supplier IDs, mappings and transaction/audit history unless a separately reviewed change explicitly requires otherwise.
- Product catalog data and product images receive the highest preservation protection. No release procedure may overwrite or delete them as a side effect of deploying code.

## Shared-hosting release record

The current cPanel workflow has no SSH, terminal or cron access and no separate staging host. Use isolated disposable test databases for checks where available; do not describe them as a deployed staging environment.

For each shared-hosting release, record:
1. approved PR and exact merge/release SHA;
2. exact successful CI run and PHP matrix;
3. exact ZIP artifact and checksum;
4. verified database and private-file backups;
5. migration ledger before and after, with each migration classified;
6. preserved configuration/private data confirmation;
7. deployment action/date and previous release retained for rollback;
8. HTTP smoke checks and relevant authenticated workflow checks;
9. unresolved issues and explicit production acceptance status;
10. documentation synchronization completion.

## Release completion checklist

- [ ] Release change list is complete and matches the code diff.
- [ ] Affected feature, architecture, access/security and testing documents are updated.
- [ ] Migration instructions match the exact release and never direct operators to replay applied migrations.
- [ ] README, roadmap and changelog show correct merge/CI/package/deployment states.
- [ ] Exact commit SHA and CI evidence are recorded.
- [ ] Package identity/checksum is recorded when an artifact exists.
- [ ] Backup and rollback requirements are documented and completed where applicable.
- [ ] Post-deployment state and verification are recorded immediately after deployment.
- [ ] Documentation links and cross-references are checked.
- [ ] `DOCUMENTATION VERIFIED` is recorded before the release is declared complete.

This rule applies to every subsequent PROCURA version, including hotfixes, documentation-only releases, schema-only changes and emergency deployments.
