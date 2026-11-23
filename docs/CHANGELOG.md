# PROCURA — project timeline

This file records material repository, release and pilot milestones. A merged change, a production deployment and a user-accepted workflow are tracked as separate events.

## 2026-11-23

- **PR #1 merged:** procurement worklist hold/release actions and location-separated procurement export. Merge commit: `9d2b502aef095b26ca1d69d7444d2ef6b2a71a54`.
- **Production deployment:** deployed the PR #1 application entry-point change by replacing `public/index.php` only. Preserved the previous file as `public/index.php.pre-PR1`; left `.env`, database, `storage`, `vendor` and `.htaccess` untouched.
- **Production smoke test:** authenticated procurement worklist loaded and displayed existing requisition demand.
- **Production functional test:** placed the ARO Asepsolik 1 l line on hold. The application confirmed the status update, and the worklist displayed the line as `Na čekanju` with a release action. This test also identified a missing user-facing display of the hold explanation and insufficiently differentiated lifecycle stages.
- **Next increment opened:** `feature/procurement-status-visibility`. Scope: expose the hold reason, distinguish draft allocations from orders actually sent to suppliers, show partial/full receipt stages, and retain completed lines in a dedicated filter. No database migration is planned for this display-only increment.

## Release discipline

- CI success is recorded against the exact commit or pull request that ran it.
- Production deployment is recorded only after files have actually been installed on the hosting account.
- Functional acceptance is recorded only after the corresponding live workflow has been exercised.
- Do not mark roadmap items complete solely because code has been written.
