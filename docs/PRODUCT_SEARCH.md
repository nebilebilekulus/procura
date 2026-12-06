# Product search and aliases

## Intended behavior

The catalog contains products entered under an organization's preferred naming convention, while staff may search using supplier names, colloquial names, abbreviations or alternative spellings. Search must therefore support organization-maintained aliases rather than relying only on the canonical product name.

The target search experience should:

- match canonical product name, SKU and barcode;
- match aliases maintained by authorized organization users;
- normalize case, whitespace and punctuation;
- support Serbian Latin/Cyrillic and diacritic-insensitive matching;
- support common transliterations and spelling variants where explicitly represented by aliases;
- remain tenant-scoped and avoid exposing another organization's product names or aliases;
- work quickly in a requisition picker with keyboard navigation and a usable empty/no-results state.

## Current implementation status

Migration 0009 creates `product_search_aliases` with:

- organization and product references;
- original `alias` and `normalized_alias` values;
- optional creator membership and creation timestamp;
- tenant-scoped uniqueness for normalized alias/product combinations and an organization/normalized-alias lookup index.

`ProductSearchService` now normalizes case, punctuation, whitespace, Latin diacritics and Serbian Cyrillic to a common search form. The catalog and procurement worklist use the same tenant-scoped filter; aliases are loaded only from the active organization. Alias CRUD is permission-checked and audited. The current implementation filters the organization-scoped result set in PHP, which is appropriate for the current pilot catalog size; a database-native indexed search can replace it if catalog scale warrants it.

## Data and security rules

- An alias belongs to exactly one product in the same organization.
- Duplicate normalized aliases for the same product in one organization are rejected by the database constraint.
- Alias creation, update and removal must be authorized and audited.
- Search results must be constrained by the authenticated organization before matching.
- Do not add an external AI or network dependency to the initial search implementation.


## Implemented behavior

- Canonical product name, SKU, barcode and category are searchable.
- Procurement worklist also retains location, request number and selected supplier search.
- Every query token must match at least one normalized searchable field.
- Serbian Cyrillic and Latin input converge for the supported Serbian alphabet; diacritics and punctuation are normalized.
- Aliases are stored per organization/product and are created/deleted only with `catalog.manage`; changes are audited.
- No external service or AI dependency is used.
- The catalog search implementation currently normalizes organization-scoped rows in application memory. It does not provide a live typeahead API or a dedicated alias editor in the catalog screen. This statement is specific to the catalog search/alias UI; it does not negate the separate requisition-picker suggestions described in [Organization, roles and access](ORGANIZATION_AND_ACCESS.md). Supplier/product mapping typeahead is a separate outstanding requirement tracked in Issue #18.
