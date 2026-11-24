# Goods and financial lifecycle review

## Purpose

The financial review is intended to provide one chronological view from requisition through order, physical receipt, stock entry, supplier invoice, accounting posting and payment. It must retain open and completed records rather than showing only outstanding work.

## Lifecycle events and source records

1. **Demand:** requisition date, requester, destination location, product and requested quantity.
2. **Purchase order:** order date/number, supplier, ordered quantity and value.
3. **Physical receipt:** delivery date/note number, location, actually received quantity and receiving member. A purchase order may have multiple delivery notes.
4. **Stock/goods entry:** entered/delegated state, entry date, entered quantity/reference and responsible member. Delegation is not completion.
5. **Supplier invoice:** invoice number, issue date, received date, due date, supplier, currency, net/tax/gross totals and invoice lines.
6. **Accounting posting:** each posting attempt, status, posting date/member, journal reference and external document reference.
7. **Payment:** one or more partial payments with date, amount, currency and payment reference; outstanding balance is derived from invoice gross amount and recorded payments.

## Required relationships

- One purchase order may have multiple delivery notes.
- One invoice may cover multiple deliveries.
- One delivery may be invoiced in parts.
- Invoice lines must be matchable to delivery lines with explicit matched quantities.
- An invoice may have multiple posting attempts and partial payments.

The database foundation for invoices, invoice/delivery links, invoice lines, line matching, posting attempts and payments is introduced in migration 0010. The model is designed to preserve the many-to-many relationships; it must not assume one invoice equals one delivery.

## Review indicators

The planned review should calculate issue states from recorded events, not from a manually selected overall status:

- **Red:** physical delivery exists but stock entry is not complete; invoice has been received but not posted.
- **Orange:** delivery is recorded but no invoice has been received; order/delivery/invoice quantity or amount mismatch exists; invoice is overdue and unpaid.
- **Green:** stock entry and financial posting are complete, with payment state shown separately where an invoice remains unpaid or partially paid.

A delivery marked delegated remains an open stock-entry issue. An invoice marked posted is not necessarily paid; payment completion is a separate state.

## First-version scope

The first version is intended to support manual invoice receipt, invoice data/line entry, delivery matching, posting-status recording and partial payment recording. It does not claim automatic bookkeeping, bank reconciliation, tax validation or integration with an accounting provider.

## Integration boundary

The schema foundation uses stable internal identifiers, provider mappings, connection records, secret references, idempotency keys and sync-run history. Credentials must not be stored in ordinary configuration JSON. A provider is not considered integrated until a specific adapter has been implemented and tested against its current API and authentication rules.

## Implementation status

As of PR #7's current draft, this document describes the approved target workflow and the schema foundation. A complete financial lifecycle service, review UI, discrepancy calculations, overdue logic, posting/payment actions, exports and connector adapters remain to be implemented and tested.
