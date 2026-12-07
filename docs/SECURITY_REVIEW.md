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
4. **Production readiness:** complete the independent security review, backup/restore rehearsal, performance checks and deployment rehearsal for the release under review. PR #1 was deployed to the pilot; this does not establish deployment or acceptance of later increments.

A passing CI run confirms the tested code paths, not production readiness or real-world acceptance.



## Supplier registry, XLSX import and catalog permission review — PR #12

### Controls implemented in PR #12 (merged 2026-12-06)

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
- Complete independent security review and production acceptance. Production deployment, production migration state for 0015–0017 and live Octopus import status are not verified by this repository record.

The CI success recorded for the feature branch is evidence only for the automated paths exercised by that run; it is not a substitute for the checks above.


## Release documentation control

Documentation synchronization is part of the release security/operational gate. Before deployment, confirm that migration instructions, data-preservation notes, permissions, known limitations and rollback guidance match the exact release. If deployment reveals a difference, record it immediately after deployment before closing the release. See [Release and documentation synchronization standard](RELEASE_DOCUMENTATION_STANDARD.md).
