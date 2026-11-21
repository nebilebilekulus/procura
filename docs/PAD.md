# PROCURA — Product Architecture Document (PAD)

**Version:** 0.1  
**Status:** Working baseline; business rules require pilot validation.

## Product vision

A modular, multi-tenant procurement platform managing demand from locations through central purchasing, supplier orders and receiving. Be Well is the first pilot; the product must not be hard-coded to one company or industry.

## Pilot organization

Initial locations:
- Be Well Zvezdara
- Be Well Voždovac
- Be Well Zemun

The organization hierarchy and permissions must support additional business units, locations and departments without code changes.

## MVP modules

1. Organization and locations
2. Users, memberships, roles and location access
3. Product catalog and units of measure
4. Supplier directory and product-supplier mapping
5. Requisitions and duplicate-demand control
6. Central procurement dashboard
7. Purchase orders and allocations
8. Delivery and receiving, including partial receipts
9. Audit history
10. Basic operational reports

## Requisition line statuses

The pilot's four operational statuses:
- Trebovano
- Poručeno – Čeka isporuku
- Na čekanju
- Isporučeno

These statuses apply to requisition lines, not merely the requisition header.

A hold requires a reason. Initial reason codes:
- Supplier has no stock
- Logistics issue
- Supplier delay
- Awaiting supplier confirmation
- Payment/documentation
- Other (comment required)

Cancellation/withdrawal is a separate lifecycle decision and must not be silently forced into one of the four operational statuses. The exact cancellation workflow remains to be confirmed.

## Requisition and ordering rules

- Duplicate detection is scoped by organization + location + product + active demand.
- Duplicate detection is independent of supplier.
- Show existing requested quantity, supplier and status before allowing an additional request.
- Any approved additional quantity must be explicit and auditable.
- One purchase order belongs to one supplier.
- A purchase order can consolidate multiple requisition lines and locations.
- A requisition line may be fulfilled through multiple purchase order allocations when necessary.
- Allocated quantities must be validated transactionally to prevent over-allocation.
- A purchase order may have multiple deliveries.
- Each receipt records ordered and received quantities, destination and receiver.
- Partial receipt remains open until the requested quantity is fulfilled or the outstanding quantity is explicitly placed on hold.

## Supplier and delivery complexity

Source operational records show supplier-specific ordering cutoffs, delivery schedules, minimum orders, surcharges, availability changes, logistics delays, urgent off-cycle requests, split deliveries and inter-location allocation.

MVP should record supplier notes and expected delivery dates. Configurable ordering calendars, minimum-order validation, hub receiving and inter-location transfers are candidates for a later release unless pilot testing proves they are essential.

## Roles (initial proposal)

- Employee
- Procurement
- Location Manager
- Organization Admin
- Platform Admin

Permissions must be configurable and enforced server-side. Role names and exact permission matrices are working assumptions, not final user-approved policy.

## MVP exclusions

- Automated supplier order sending
- Accounting/ERP integration
- Full automated stock control
- Forecasting and advanced AI
- Native mobile application
- SaaS billing and subscription management

## Acceptance criteria

- Employees can submit requests from a phone browser.
- Duplicate active demand is detected reliably.
- Procurement can consolidate demand into supplier orders.
- Users see only authorized organizations/locations.
- Hold reasons are recorded.
- Receipts can be entered per delivery document.
- Partial receipts do not falsely close outstanding demand.
- Material changes are auditable.
- Cross-tenant access tests prove isolation.

## Open decisions

- Exact cancellation/withdrawal workflow.
- Approval thresholds and who approves which requests.
- Whether procurement may change requested quantities and how changes are approved.
- Whether initial receiving is directly at each location or sometimes at a central hub.
- Canonical units and supplier pack/conversion rules.
- Whether supplier calendars/minimum order rules are mandatory for MVP.
- Data cleanup and validation rules for the imported Excel catalog.

## Data migration from source workbooks

Source workbooks are reference inputs, not clean master data. Product units, supplier mappings and supplier contact fields require validation. Supplier portal passwords or other secrets must never be imported into the supplier master or repository.
