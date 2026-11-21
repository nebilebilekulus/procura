# Catalog import — Be Well pilot

## Source workbook
The first source is the Be Well prototype workbook. The ARTIKLI sheet columns are source ID, Latin product name, category, source supplier, unit of measure, active flag and review note.

## Safe import lifecycle
1. Upload an XLSX workbook to private storage, never the public document root.
2. Parse the configured ARTIKLI worksheet and preserve original row values, sheet and row number.
3. Stage a versioned batch and row snapshots. Staging never writes to products or suppliers.
4. Validate required names, source IDs, units, categories, supplier text and duplicates. Exact reference matching only; no fuzzy guesses.
5. Explicitly resolve the category (including an explicit no-category decision), base unit, source-supplier disposition and active flag for every row.
6. Approve the exact validated batch version; any subsequent mapping change invalidates approval.
7. Apply all products in one transaction with row-level and batch-level audit events. A single conflict rolls back the entire batch.

The implementation now includes explicit row-level mapping, version-bound approval and one-transaction live apply. The database migration and runtime verification remain release gates.

## Data policy
- Never guess a unit from a product name or package size.
- Supplier source strings may be purchasing channels, not legal suppliers. Never create suppliers automatically.
- Do not overwrite an existing product by name or source ID without explicit reviewed mapping.
- Duplicate source IDs and duplicate normalized product names are blocking until reviewed.
- Preserve the source row and original values; normalization only trims surrounding whitespace.
- An uploaded or edited batch cannot inherit an earlier approval.
- Supplier-source resolution is retained as provenance only; it does not create a supplier product mapping or assume an order pack/conversion factor. Those are configured separately in the supplier administration screen.
- The apply operation rechecks SKU/name conflicts and that mapped reference records are still active.

## Report
Each batch stores source filename, SHA-256, uploader, timestamp, worksheet, row counts, source row, original/normalized values and validation messages. The UI must clearly state that staging did not change the live catalog.

## Deployment prerequisites
Install Composer dependencies with composer install --no-dev --optimize-autoloader. Ensure PHP extensions required by PhpSpreadsheet (including zip, xml, xmlreader, dom, and mbstring) are enabled. Keep storage/imports outside the public document root and writable only by the application account.
