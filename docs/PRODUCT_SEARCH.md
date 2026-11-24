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

This is schema support only. It does not by itself implement normalization, transliteration, alias CRUD, permissions, indexing strategy in application code or the picker UI. Those must be implemented and tested before this feature is considered delivered.

## Data and security rules

- An alias belongs to exactly one product in the same organization.
- Duplicate normalized aliases for the same product in one organization are rejected by the database constraint.
- Alias creation, update and removal must be authorized and audited.
- Search results must be constrained by the authenticated organization before matching.
- Do not add an external AI or network dependency to the initial search implementation.
