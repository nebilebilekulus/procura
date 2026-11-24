# PROCURA — project timeline

This file records material repository, release, product-scope and pilot milestones. A merged change, a production deployment and a user-accepted workflow are tracked as separate events.

## 2026-11-24 — PR #7 receiving and financial foundation (in progress)

- **PR #7 opened as draft:** `[WIP] Receiving, admin and financial workflows`. The work is on `feature/receiving-admin-product-search`; it is not merged or released.
- **Delivery confirmation foundation:** migrations add an organization-configurable communication-channel label and per-delivery notification/confirmation fields. A separate service records confirmation actor/time and distinguishes completed stock entry from delegated, still-open stock entry. Completing a delegated entry is a separate audited action.
- **Product search foundation:** migration 0009 adds tenant-scoped `product_search_aliases` to support organization-maintained alternative product names. Search UX, normalization and alias management are not yet complete.
- **Financial/integration schema foundation:** migration 0010 adds supplier invoices, invoice-to-delivery links, invoice lines, invoice-line/delivery-line quantity matching, append-only posting attempts, partial payments, vendor-neutral connection/mapping/sync-run records. This is a data-model foundation, not a working accounting connector or complete financial-review screen.
- **Authorization:** migration 0011 introduces `delivery.confirm` and assigns receiving/confirmation permissions to the four pilot roles when those roles already exist. The clean-install seed order exposed a test-fixture permission gap; the fixture was corrected in commit `43f23e219b3d3b34a19de727867118d93d4727b7` by granting the custom integration role the exact permission required by the scenario. The next CI run is pending.
- **Not yet complete:** searchable product picker and alias CRUD; admin user/membership UI; financial lifecycle service and review UI; invoice capture/posting/payment workflows; connector API/adapters; full acceptance/security testing.
- **Release state:** PR #7 remains draft. No merge, production deployment or production acceptance is implied by these repository changes.

## 2026-11-23 — MVP scope decisions

- **Delivery priority:** prioritize a usable first operational release over advanced administration. Complete and verify the end-to-end requisition, procurement, purchase-order and receiving workflow; deploy early enough to learn from real use at the pilot locations.
- **Master Admin:** preserve an extensible platform-level authorization foundation, separate from organization roles. Defer the Master Admin page, global user-management UI and configurable role builder until after the first operational release. The future role builder may compose permissions the application already implements; new technical capabilities still require application development.
- **Roles and scope:** the intended model distinguishes café/location managers from functional/system managers, with employees limited to their own requests and procurement retaining central purchasing authority. Functional organizational units are a separate scope dimension from physical locations. The exact visibility scope of functional/system managers remains an open business decision and must be confirmed before implementing that access rule.
- **Product catalog media:** include optional product image and optional external product/reference URL in the near-term catalog scope, alongside the existing note. Product media belongs to the product record, not a supplier mapping. The image should be uploaded and stored as a managed private file; the database stores its reference/path. The URL is an external reference, not an automatically trusted image source.
- **No premature expansion:** do not build the Master Admin interface, inventory, supplier automation or other later-stage modules as part of the first release unless pilot evidence makes them essential.

## 2026-11-23 — repository and release history

- **PR #1 merged:** procurement worklist hold/release actions and location-separated procurement export. Merge commit: `9d2b502aef095b26ca1d69d7444d2ef6b2a71a54`.
- **Production deployment:** deployed the PR #1 application entry-point change by replacing `public/index.php` only. Preserved the previous file as `public/index.php.pre-PR1`; left `.env`, database, `storage`, `vendor` and `.htaccess` untouched.
- **Production smoke test:** authenticated procurement worklist loaded and displayed existing requisition demand.
- **Production functional test:** placed the ARO Asepsolik 1 l line on hold. The application confirmed the status update, and the worklist displayed the line as `Na čekanju` with a release action. This test also identified a missing user-facing display of the hold explanation and insufficiently differentiated lifecycle stages.
- **PR #2 merged:** procurement worklist now exposes hold reasons and derived lifecycle stages for draft allocation, sent orders, partial/full receipt and completed lines. CI passed on PHP 8.4 and 8.5. Merge commit: `f3a8bb7a806beef4def77a9af4a5e50be9231cd2`.
- **Deployment status:** PR #2 has not yet been deployed to production; its live behavior remains unverified.

## Release discipline

- CI success is recorded against the exact commit or pull request that ran.
- Production deployment is recorded only after files have actually been installed on the hosting account.
- Functional acceptance is recorded only after the corresponding live workflow has been exercised.
- Do not mark roadmap items complete solely because code has been written.
