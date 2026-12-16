# ADR-0006: Release packaging

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). The release build is Phase 5. Phase 0 defines the plan and `.distignore`. The open questions below are deferred to Phase 5.
- Date: 2026-12-16

## Decision

- The release zip is built from a clean checkout:
  1. `npm ci && npm run build`
  2. `composer install --no-dev --optimize-autoloader --classmap-authoritative`
  3. Copy the files allowed by `.distignore` into `webhook-craft/` and zip it.
- The zip contains `webhook-craft.php`, `src/`, `vendor/` (production autoloader only, since there are no runtime Composer dependencies today), `assets/build/`, `schema/`, `languages/` (when added), `readme.txt` and `LICENSE` (Phase 5).
- The zip excludes `node_modules`, `admin/` sources, tests, docs, CI and toolchain configuration.
- The release gate is to install the zip on a clean WordPress at the floor version, without Node or Composer. Run Plugin Check and document its warnings (§17.4).
- `assets/build/` is git-ignored and generated in CI. If the bundle or autoloader is missing, a checkout shows an admin notice instead of a fatal error.
- Action Scheduler (Phase 2) will be a production Composer dependency, loaded through its documented version-negotiation mechanism.

## Open questions

- Whether to commit built assets to a release branch, or only attach the zip to tagged releases.
- Adding the full GPL-2.0 `LICENSE` text and a WordPress.org `readme.txt` (Phase 5, after the slug is cleared).
