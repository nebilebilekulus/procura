# Requirement traceability and release acceptance

This document defines the mandatory workflow for every user-visible PROCURA change. Its purpose is to prevent requirements from being omitted between discussion, implementation, tests, packaging and production acceptance.

## 1. One source of truth for each requirement

- Every confirmed request must be recorded in a GitHub Issue before implementation.
- Keep confirmed requirements separate from proposals, assumptions, open questions and deferred scope.
- Give each requirement a stable ID (for example `SUP-DEL-01`) and write an observable acceptance criterion.
- Split broad requests into independently verifiable criteria. Avoid vague statements such as "supplier management completed".
- Record the expected user role, organization/location scope, UI entry point, API/service behavior, language requirements and data impact where relevant.
- When the user changes or clarifies scope, update the existing Issue and note the change. Do not rely on chat history as the only record.

## 2. Requirement-to-evidence traceability

For every acceptance criterion, maintain this chain:

`Requirement ID → UI/API/service implementation → automated test → CI result → package inclusion → production verification`

A criterion is not complete if any link is missing. Use a table in the Issue or PR:

| ID | Acceptance criterion | Implementation | Automated test | CI result | Package | Production |
|---|---|---|---|---|---|---|
| SUP-DEL-01 | Deactivate supplier without deleting history | file/method/route | test name | run + SHA | ZIP path/hash | tested account + result |

Use explicit values such as `NOT STARTED`, `PASS`, `FAIL`, `BLOCKED`, `NOT APPLICABLE (reason)`. Never infer PASS from a merged PR.

## 3. Mandatory discovery before coding

Before editing:
- Inspect current `main`, relevant services, routes/controllers, templates/UI, translations, authorization, database schema/constraints, audit behavior and existing tests.
- Search for existing or partial implementations. Determine whether a feature is missing, inaccessible due to permissions, omitted from the package, or broken only in production.
- Read deployment instructions and inspect the actual artifact composition. Do not guess which files are deployed.
- Identify data preservation requirements, dependencies, irreversible actions and rollback limits.
- Record findings and proposed implementation scope in the Issue before coding.

## 4. Definition of implemented

A requirement is **implemented** only when:
- the complete UI entry point and all expected actions exist;
- server-side authorization protects every route/API/service action (not just hidden buttons);
- the correct organization and location boundaries are enforced;
- success, validation, empty, denied, conflict and failure states are handled;
- all user-facing text uses the central translation system, in every supported language;
- data relationships, audit events and transaction boundaries are correct;
- the acceptance criteria have corresponding automated tests.

For destructive or data-sensitive work, include tests for preservation of IDs, foreign keys, history, counts and relationships. For catalog/products/images, apply the highest data-protection standard and never use destructive replacement as a shortcut.

## 5. Test strategy

Tests must map to requirements, not merely exercise code paths. Include where applicable:
- happy path for every action;
- negative validation and unauthorized direct HTTP/API calls;
- cross-organization and cross-location isolation;
- role matrix (allowed and denied actors);
- empty state, duplicate action, stale form/version and retry behavior;
- dependency and referential-integrity cases;
- transaction rollback after an induced mid-operation failure;
- concurrent requests/race conditions for locks, stock, reservations and destructive actions;
- Latin and Cyrillic / all supported locales;
- desktop and mobile UI acceptance;
- regression tests for existing workflows affected by the change.

Run CI on PHP 8.4 and 8.5. The successful run must correspond to the exact PR head SHA being reviewed/merged. Record run URL and SHA. A green CI run proves only the checks it actually ran.

## 6. PR review and merge gate

Every PR must:
- link the source Issue and list each requirement ID;
- show the requirement-to-test traceability table;
- list changed files and explain any schema/migration changes;
- state whether existing migrations were left immutable and new migrations are forward-only;
- document security/authorization and data-preservation considerations;
- show the exact CI run and commit SHA;
- explain deployment impact, package contents and preserved production data;
- state what remains unverified.

Do not merge while any mandatory criterion is FAIL, BLOCKED or untested. If a criterion is deliberately deferred, the user must explicitly accept the deferral and the Issue must remain open or link a separate tracked Issue. PR approval is not production acceptance.

## 7. Package gate (separate from CI and merge)

For each release artifact:
- use the artifact generated by CI for the approved exact commit SHA;
- record workflow run, artifact name, size and SHA-256 digest;
- inspect ZIP contents and compare them with the release manifest;
- validate required application, vendor, language, migration, public and deployment files;
- verify that private `.env`, credentials and secrets are absent;
- identify mutable/private storage directories and confirm they will be preserved, not overwritten;
- confirm that the package preflight passes against the extracted ZIP, not only the source checkout;
- verify migration list and deployment instructions for this exact release.

Never say "included in the package" without checking the actual artifact. Never reconstruct a package file list from memory.

## 8. Production deployment and acceptance gate

Production deployment is a separate state, not an automatic consequence of merge or artifact creation.

Before deployment:
- confirm explicit release approval;
- take fresh database and private-file backups and verify they are non-empty/readable;
- preserve production `.env`, `APP_KEY`, uploads, imports and product images;
- compare current migration ledger to the release; stop on unexpected differences;
- apply only reviewed migrations through the approved hosting mechanism;
- retain the previous code release for rollback.

After deployment, test the actual production UI/API using representative accounts for every affected role and organization. Verify:
- expected menu/card/action is visible to the correct role;
- each action succeeds on valid data;
- forbidden actions are rejected server-side;
- records and relationships remain intact;
- audit events are written;
- both languages and key mobile layouts work where relevant;
- critical adjacent workflows still work.

Record deployed commit SHA, artifact digest, migration ledger, test account role (never credentials), exact test results, operator and timestamp. Only then mark a requirement `PRODUCTION VERIFIED`.

## 9. Status vocabulary — never collapse stages

Use separate statuses:
1. `RECORDED` — requirement is written and understood.
2. `SCOPED` — acceptance criteria and dependencies are defined.
3. `IMPLEMENTED` — code/UI/API is present.
4. `AUTOMATED TESTED` — mapped tests pass.
5. `CI VERIFIED` — exact SHA passes required CI.
6. `MERGED` — PR merged to main.
7. `PACKAGE VERIFIED` — exact release artifact inspected and validated.
8. `DEPLOYED` — exact release installed in production.
9. `PRODUCTION VERIFIED` — real workflows and permissions checked after deployment.

Never use "done", "complete" or "delivered" without stating which stage is confirmed. If production access is unavailable, state that production verification remains pending.

## 10. Stop conditions

Stop and investigate instead of continuing when:
- acceptance criteria are ambiguous or missing;
- the code, artifact and production version cannot be tied to exact SHAs;
- required CI or package checks fail;
- migration ledger differs from expectation;
- backup is missing or cannot be verified;
- a destructive action has unreviewed dependencies;
- a required UI action is absent despite code existing;
- tests cover only service methods but not the user-visible route/permissions;
- deployment instructions are stale or contradict known production state.

## 11. First corrective application

Issue #18 is the first use case: supplier deactivation, deletion only when no dependent or historical records exist, and explicit supplier replacement were expected in the previous supplier-registry package. Determine separately whether each function exists in source, is included in the exact deployment artifact, is exposed to the correct role in UI, and works in production. Do not move this work to a future version merely because it was missed. If missing, create a corrective PR for the current release.

## 12. Limits

This process materially reduces omission risk but cannot mathematically guarantee zero defects. Its practical guarantee is that no requirement may be called delivered without a recorded criterion and evidence for each applicable stage.
