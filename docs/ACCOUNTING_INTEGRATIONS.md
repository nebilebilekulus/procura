# Vendor-neutral accounting integration model

PROCURA remains the operational source of truth for requisitions, purchase orders,
physical deliveries, stock-entry confirmation, supplier invoices and payment
tracking. Accounting applications are external systems connected through adapters.

## Stable integration contract

- Internal UUIDs remain stable and are never replaced by provider identifiers.
- Provider-specific IDs and codes are stored in `integration_entity_mappings`.
- A connection identifies a provider and external tenant, but does not dictate
  business workflow or add provider-specific columns to procurement tables.
- Credentials are not stored in `config_json`. `secret_reference` points to a
  deployment secret store or environment-managed secret. A future credential
  vault must encrypt secrets at rest and rotate them independently.
- Every synchronization run has a direction, entity type, idempotency key,
  counters, timestamps and a bounded error summary.
- Posting attempts and payments are recorded independently; retries must not
  duplicate an accounting document or a payment.

## Document relationships

- One purchase order can have multiple delivery notes.
- One supplier invoice can cover multiple delivery notes, and a delivery note
  can be invoiced in parts.
- Invoice lines can be reconciled to multiple received delivery lines through
  an explicit quantity-matching table.
- An invoice can have multiple partial payments and multiple posting attempts.

## First integration sequence

1. Export master data and documents using stable internal IDs and a documented
   neutral CSV/XLSX contract.
2. Add inbound/outbound API adapters for providers with supported APIs.
3. Add provider-specific mapping and validation without changing the core model.
4. Use idempotency keys and external mappings on every write to prevent duplicate
   posting after timeouts or retries.

No provider is considered integrated merely because the schema supports it.
Each connector must be implemented and tested against that provider's current
API, authentication model and document semantics.
