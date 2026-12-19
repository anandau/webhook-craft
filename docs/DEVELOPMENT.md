# Development guide

## Prerequisites

- Node.js ≥ 22.22.2 and npm ≥ 10. These are required by `@wordpress/scripts` 38.
- PHP ≥ 8.1 with `mbstring`, `sodium`, `json` and `tokenizer`, plus Composer 2.
- Docker, only for `wp-env` (a clean WordPress for activation and future E2E checks).

## Setup

```sh
npm ci
composer install
npm run build
```

## Commands

| Command | What it runs |
|---|---|
| `npm run lint:js` | ESLint (WordPress rules plus Jest rules for tests) |
| `npm run typecheck` | `tsc --noEmit` (strict) |
| `npm run test:js` | Jest: AST v1 schema, synthetic fixtures, boot-data parsing |
| `npm run build` | `wp-scripts build` to `assets/build/` with `index.asset.php` |
| `npm run check` | All four above |
| `composer lint:php` | PHPCS: WordPress Coding Standards plus PHPCompatibilityWP 8.1+ |
| `composer analyse` | PHPStan level 8 with WordPress stubs |
| `composer test:php` | PHPUnit `unit` suite: pure core, no WordPress loaded |
| `composer check` | All three above |
| `composer test:integration` | PHPUnit `integration` suite (`phpunit.integration.xml.dist`): WordPress and its database in a **separate, disposable** wp-env environment (`.wp-env.integration.json`, port 8890). Start it with `npx wp-env --config=.wp-env.integration.json start`, then run `npx wp-env --config=.wp-env.integration.json run cli --env-cwd=wp-content/plugins/webhook-craft composer test:integration`. The suite creates, truncates and drops the plugin's tables, so it refuses any site that does not define `WEBHOOK_CRAFT_INTEGRATION_SITE`, including the normal development environment. It uses synthetic keys only |
| `npm run env:start` | `wp-env` at WordPress 6.6.2 and PHP 8.1 (`.wp-env.json`); override in `.wp-env.override.json` |

Tests never perform network calls and never use real customer data, credentials or endpoints. Fixtures are synthetic, and the only destination used is the fictional `example.com`.

## Test strategy by layer

- **Pure core (PHPUnit `unit`):** domain value objects, registries, definitions, the boundary rule (no platform calls in `src/Domain`), and consistency between the schema, its limits and the fixtures.
- **Shared contract (Jest + Ajv):** `schema/flow-definition.v1.schema.json` against the canonical flow and negative cases.
- **WordPress activation (CI `activation` job, wp-env):** WordPress 6.6/PHP 8.1 without WooCommerce and with WooCommerce 9.0, plus latest/PHP 8.3 with the latest WooCommerce. Each run covers activate, capability grant, deactivate/reactivate, an admin screen render, bundle scoping, and a debug.log check.
- **When CI runs (decision D44):** every pull request and push to `main`, except changes that touch only `docs/**`, `.ai/**` or Markdown files. A newer commit cancels the older run on the same branch. A push to `main` whose exact git tree already passed in its pull request run (recorded by the `tested-tree` job) skips the suite; any other push to `main` runs it in full.
- **Planned:** Playwright admin E2E with `@wordpress/e2e-test-utils-playwright` (Phase 3).

## Release packaging

See `docs/adr/0006-release-packaging.md`. `.distignore` lists what stays out of the zip.
