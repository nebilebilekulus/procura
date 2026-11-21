# PROCURA — Development roadmap

## Stage 0 — Foundation
- Repository and documentation
- Runtime/bootstrap and configuration
- Database connection and migration runner
- Health check without exposing secrets
- Automated test harness
- Deployment and backup procedure

## Stage 1 — Identity and organization
- Organizations, locations, users and memberships
- Login/logout and secure sessions
- Server-side permissions and location scoping
- Audit foundation
- Tenant isolation tests

## Stage 2 — Catalog and suppliers
- Product categories and units
- Products and active/inactive state
- Suppliers and product-supplier mappings
- Import staging and human validation

## Stage 3 — Requisitions
- Mobile-friendly request entry
- Duplicate-demand protection
- Requisition line state machine
- Hold reasons and history
- Procurement dashboard

## Stage 4 — Orders and receiving
- Supplier purchase orders
- Demand allocations
- Delivery documents
- Partial receipt and discrepancy handling
- Audit trail and basic reports

## Stage 5 — Pilot hardening
- Security review
- Backup/restore rehearsal
- Performance checks
- User acceptance testing at all three pilot locations
- Operational documentation

## Future evolution
- Supplier calendars and minimum order rules
- Hub receiving and inter-location transfers
- Inventory module
- Integrations and automation
- Next.js + PostgreSQL migration
- Multi-tenant SaaS commercialization

A stage is complete only when its acceptance tests pass. Code written is not the same as a feature implemented, deployed or tested.
