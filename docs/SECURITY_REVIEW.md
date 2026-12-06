# PROCURA — security and hardening review

## Receiving workflow review — 2026-11-21

### Verified in code and CI

- Protected receiving routes require an authenticated, active membership and the `delivery.receive` permission.
- POST receiving is protected by CSRF validation.
- The service checks organization ownership of the purchase order and purchase-order lines.
- Receiving users only see orders when they can access every location represented by the order's requisition allocations.
- The receiving location must be accessible to the active membership.
- The service locks the purchase order and relevant rows in a transaction, rejects over-receipt, and requires received quantity to equal the sum allocated to original requisition lines.
- Delivery, requisition status changes, history and audit events are committed transactionally.
- CI run 84 passed on PHP 8.4 and PHP 8.5, including MariaDB integration tests and HTTP smoke tests.

### Remaining hardening items

1. **Decimal arithmetic:** replaced float/scaled-integer quantity arithmetic with a shared string-based exact DECIMAL(18,4) helper across requisitions, purchasing, receiving and procurement UI grouping. The helper rejects binary-float inputs and checks overflow. Boundary tests cover maximum values, addition, subtraction, comparison, overflow and excess precision. The change passed CI on PHP 8.4 and 8.5 (runs 101–104). Add boundary tests.
2. **Receiving workflow acceptance:** run authenticated user-acceptance tests at each pilot location, including partial deliveries, split allocations, multiple delivery notes, and users with access to only a subset of locations.
3. **Operational traceability:** add a delivery history screen/report so staff can retrieve prior delivery notes and discrepancies without relying only on audit records.
4. **Production readiness:** complete the independent security review, backup/restore rehearsal, performance checks and future deployment rehearsal. The 2026-12-06 production deployment is recorded in docs/DEPLOYMENT.md; deployment does not close these assurance gates.

A passing CI run confirms the tested code paths, not production readiness or real-world acceptance.



## Supplier registry, XLSX import and catalog permission review — PR #12

### Controls implemented on the feature branch

- Supplier registry and import operations are protected by the supplier-specific `supplier.manage` permission; catalog management is not treated as supplier administration.
- Import is staged and reviewed before apply. Matching reasons are retained; ambiguous/name-only and placeholder identifier cases require human resolution rather than an automatic legal-entity merge.
- Apply is approval/version checked, uses transaction and row-locking protections, and validates identity conflicts before changing supplier records.
- Matched suppliers retain their existing IDs. Existing product-supplier mappings are preserved; deactivation disables mappings rather than deleting them, and reactivation does not silently restore them.
- Batch size is capped at 500 data rows, consistent with the preview limit.
- The location-manager catalog grant is limited to `catalog.manage`; it does not include `supplier.manage`.

### Required verification / residual risks

- Review every supplier route and mutation endpoint for active membership, tenant scope, permission and CSRF enforcement; UI visibility alone is not a security boundary.
- Run the XLSX parser and import tests against malformed, oversized and adversarial workbooks on the production PHP version.
- Verify legal identifiers against authoritative source documentation before approving ambiguous matches; the workbook itself is not proof of legal identity.
- Test concurrent apply attempts and stale approvals against MariaDB.
- Verify the live database backup can be restored before migration or import.
- Review production storage, uploaded workbook retention and access controls; imported source files may contain business contact information.
- Confirm production migration 0017 has been applied before relying on the manager permission grant.
- Complete independent security review and production acceptance. PR #12 was merged and deployed on 2026-12-06; the staged Octopus import has not been confirmed as applied to live supplier records.

The CI success recorded for the feature branch is evidence only for the automated paths exercised by that run; it is not a substitute for the checks above.

## Production release evidence — 2026-12-06

- PR #12 merge commit: e13880a281e8043b5b8bbacf9da35cd28f70b17b.
- Exact-commit CI run [#429](https://github.com/nebilebilekulus/procura/actions/runs/47592829179) passed the PHP 8.4 and PHP 8.5 quality jobs. Both passed syntax, migrations, seed, security checks, MariaDB integration and HTTP smoke checks; the PHP 8.5 job also built and uploaded the production package.
- The operator confirmed that the application package was deployed and that production migration records extend through 0018, including migrations 0015–0018. See [Deployment](DEPLOYMENT.md) and [Project timeline](CHANGELOG.md).
- This is release evidence, not an independent penetration test, live-server inspection, restore rehearsal or comprehensive production acceptance.
- A temporary HTTP 503 occurred during the deployment period and the site later returned to service. Root cause is undetermined from the available evidence.

### Residual security and operational gates

- Complete independent security review of authentication, authorization, tenant/location boundaries, supplier import and file storage.
- Perform and document a database and private-storage backup restore rehearsal.
- Verify production configuration, HTTPS/session cookie settings, permissions and non-public storage paths.
- Exercise authenticated workflows with the intended roles at Zvezdara, Voždovac and Zemun.
- Confirm supplier legal-identity decisions before any live Octopus import.
- Implement the required deployment artifact/autoload preflight in [Issue #14](https://github.com/nebilebilekulus/procura/issues/14); CI passing does not yet mean this additional release blocker has been implemented.
