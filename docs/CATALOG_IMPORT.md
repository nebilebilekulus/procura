# Catalog import — Be Well pilot

## Source workbook
The first source is the Be Well prototype workbook. The ARTIKLI sheet columns are source ID, Latin product name, category, source supplier, unit of measure, active flag and review note.

## Safe import lifecycle
1. Upload an XLSX workbook to private storage, never the public document root.
2. Parse the configured ARTIKLI worksheet and preserve original row values, sheet and row number.
3. Stage a versioned batch and row snapshots. Staging never writes to products or suppliers.
4. Validate required names, source IDs, units, categories, supplier text and duplicates. Exact reference matching only; no fuzzy guesses.
5. Resolve reference mappings and review warnings/errors.
6. Approve the exact validated version, then apply in one transaction with audit records.

The first implementation delivers upload, immutable row staging, checksum, source provenance and an initial validation report. Reference mapping, approval and live apply remain separate release gates.

## Data policy
- Never guess a unit from a product name or package size.
- Supplier source strings may be purchasing channels, not legal suppliers. Never create suppliers automatically.
- Do not overwrite an existing product by name or source ID without explicit reviewed mapping.
- Duplicate source IDs and duplicate normalized product names are blocking until reviewed.
- Preserve the source row and original values; normalization only trims surrounding whitespace.
- An uploaded or edited batch cannot inherit an earlier approval.

## Report
Each batch stores source filename, SHA-256, uploader, timestamp, worksheet, row counts, source row, original/normalized values and validation messages. The UI must clearly state that staging did not change the live catalog.

## Deployment prerequisites
Install Composer dependencies with composer install --no-dev --optimize-autoloader. Ensure PHP extensions required by PhpSpreadsheet (including zip, xml, xmlreader, dom, and mbstring) are enabled. Keep storage/imports outside the public document root and writable only by the application account.
