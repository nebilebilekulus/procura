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
4. **Production readiness:** complete the independent security review, backup/restore rehearsal, performance checks and deployment rehearsal. No production deployment has been performed.

A passing CI run confirms the tested code paths, not production readiness or real-world acceptance.
