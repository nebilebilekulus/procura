# Catalog import — Be Well pilot

## Source workbook

The first import source is `BeWell_Trebovanje_Prototype_v3(1).xlsx`.

The `ARTIKLI` sheet currently has these columns:

1. `ID artikla`
2. `Naziv artikla (latinica)`
3. `Kategorija`
4. `Dobavljač iz izvora`
5. `Jedinica mere`
6. `Aktivan`
7. `Napomena za proveru`

The `DOBAVLJACI` sheet contains supplier identifiers, names, category/commodity notes, contact/address, telephone, payment notes, currency, email, portal/email address and notes.

## Import policy

The source workbook is a reference dataset, not an approved production import. It must never be loaded directly into `products` or `suppliers`.

Import must follow four separate steps:

1. **Read and normalize** — preserve the source sheet, row number and source ID; trim whitespace without silently rewriting product names.
2. **Stage** — store a versioned snapshot of each row, linked to an import batch and the user who uploaded it. Staging must not change the live catalog.
3. **Validate and preview** — report missing names, unknown units, unknown categories, unresolved supplier names, duplicate source IDs, duplicate names/SKUs/barcodes, and conflicts with existing tenant records. Distinguish blocking errors from warnings. Do not infer a unit or supplier match from a similar name.
4. **Approve and apply** — only an authorized catalog manager can approve a specific validated batch. Apply all accepted rows in a transaction, write audit events, and retain the original staged rows and validation results.

## Known source-data limitation

In the inspected workbook, the `Jedinica mere` cells in the initial `ARTIKLI` rows are empty. This is a blocking data-quality issue: the application requires a base unit for every product. No unit may be guessed from the product name (for example, a package size embedded in a name is not necessarily the stock or requisition unit).

Supplier names in `Dobavljač iz izvora` must be matched explicitly to the supplier directory. Supplier text may describe a source or purchasing channel rather than a legally distinct supplier, so automatic creation of supplier records from those strings is unsafe.

## Approval report requirements

A preview must include:

- source file name and checksum;
- import batch ID, uploader and timestamp;
- row counts: total, valid, warning, blocked, duplicate;
- per-row source sheet and row number;
- normalized values beside original values;
- exact validation messages and proposed explicit mappings;
- a clear statement that no live records have been changed.

The approval action must bind to the exact staged batch version and validation result. Any edit or re-upload invalidates prior approval.

## Explicitly out of scope for the first catalog import

- importing purchase history or requisitions;
- guessing base units;
- automatic supplier creation or fuzzy matching;
- changing existing product units;
- overwriting existing catalog records without a reviewed update decision.
