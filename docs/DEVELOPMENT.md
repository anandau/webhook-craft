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

`composer install` (and `composer update`) then bundles the runtime libraries listed in `composer.json` `extra.strauss` under the plugin's namespace prefix, in `vendor-prefixed/` (D54, ADR-0024). It downloads Strauss 0.32.0 once into `tools/bin/`, checks its SHA-256, and runs it. Offline, place that release's `strauss.phar` at `tools/bin/strauss-0.32.0.phar` first.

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
| `composer test:integration` | PHPUnit `integration` suite (`phpunit.integration.xml.dist`): WordPress and its database in a **separate, disposable** wp-env environment (`.wp-env.integration.json`, port 8890). Start it with `npx wp-env --config=.wp-env.integration.json start`, then run `npx wp-env --config=.wp-env.integration.json run cli --env-cwd=wp-content/plugins/webhook-craft composer test:integration`. The suite creates, truncates and drops the plugin's tables, so it refuses any site that does not define `WEBHOOK_CRAFT_INTEGRATION_SITE`, including the normal development environment. It uses synthetic keys only. Tests of the agent tools carry the PHPUnit group `abilities` and need WordPress 6.9 or later; the group `abilities-absent` checks an earlier WordPress. Run `vendor/bin/phpunit --configuration=phpunit.integration.xml.dist --exclude-group=abilities` on 6.6 to 6.8 and `--exclude-group=abilities-absent` on 6.9 and later, as CI does (`wp-env run` drops a `--`, so extra arguments do not reach PHPUnit through `composer test:integration`) |
| MCP Adapter suite | PHPUnit `mcp` suite (`phpunit.mcp.xml.dist`, ADR-0031): the agent tools through the MCP Adapter 0.7.4, installed from WordPress.org on a **separate, disposable** site (`.wp-env.mcp.json`, WordPress 6.9, port 8900) for the tests only. Start it with `npx wp-env --config=.wp-env.mcp.json start`, then run `npx wp-env --config=.wp-env.mcp.json run cli --env-cwd=wp-content/plugins/webhook-craft vendor/bin/phpunit --configuration=phpunit.mcp.xml.dist`. It refuses to run without the adapter active, and refuses any site that does not define `WEBHOOK_CRAFT_INTEGRATION_SITE` |
| `npm run test:e2e` | Playwright browser tests (ADR-0023) against a **separate, disposable** site (`.wp-env.e2e.json`, port 8892) that never sends. Put a throwaway master key in `.wp-env.e2e.override.json` (`{"config": {"WEBHOOK_CRAFT_MASTER_KEY": "<openssl rand -base64 32>"}}`), start it with `npx wp-env --config=.wp-env.e2e.json start`, install Chromium once with `npx playwright install chromium`, then run this. It erases the plugin's data on that site and refuses any other site |
| `npm run env:start` | `wp-env` at WordPress 6.6.2 and PHP 8.1 (`.wp-env.json`); override in `.wp-env.override.json` |

Tests never perform network calls and never use real customer data, credentials or endpoints. Fixtures are synthetic, and the only destination used is the fictional `example.com`.

## Test strategy by layer

- **Pure core (PHPUnit `unit`):** domain value objects, registries, definitions, the boundary rule (no platform calls in `src/Domain`), and consistency between the schema, its limits and the fixtures.
- **Shared contract (Jest + Ajv):** `schema/flow-definition.v1.schema.json` against the canonical flow and negative cases.
- **WordPress activation (CI `activation` job, wp-env):** WordPress 6.6/PHP 8.1 without WooCommerce and with WooCommerce 9.0, plus latest/PHP 8.3 with the latest WooCommerce. Each run covers activate, capability grant, deactivate/reactivate, an admin screen render, bundle scoping, and a debug.log check.
- **When CI runs (decision D44):** every pull request and push to `main`, except changes that touch only `docs/**`, `.ai/**` or Markdown files. A newer commit cancels the older run on the same branch. A push to `main` whose exact git tree already passed in its pull request run (recorded by the `tested-tree` job) skips the suite; any other push to `main` runs it in full.
- **Browser (CI `e2e` job, Playwright, ADR-0023):** the admin in Chromium on WordPress 6.6/PHP 8.1 and latest/PHP 8.3 (D48), with an axe accessibility scan of every screen and dialog (D49). The site never sends; delivery records are seeded (D50).

## Release packaging

See `docs/adr/0006-release-packaging.md` and decision D70. `.distignore` lists what stays out of the zip.

```sh
tools/build-zip.sh            # writes dist/webhook-craft-<version>.zip
```

- **Input:** a working tree without uncommitted changes. The script builds `HEAD` in a temporary copy: `npm ci`, `npm run build`, and `composer install --no-dev --optimize-autoloader --classmap-authoritative`. It needs `git`, `npm`, `composer`, `php`, `rsync` and `zip`.
- **Checks:**
  - the plugin header version, `WEBHOOK_CRAFT_VERSION` and the `readme.txt` stable tag agree;
  - only release files are left (`LICENSE`, `readme.txt`, `webhook-craft.php`, `uninstall.php`, `assets/build`, `schema`, `src`, `vendor`, `vendor-prefixed`);
  - every class-map entry has its file;
  - the phone library loads only under its prefix.
- **Never** uploads, tags or publishes anything.
- **CI** (`Release zip on WP …`) builds the zip and installs it with `wp plugin install` on a clean WordPress 6.6 and latest, with and without WooCommerce. It then runs the smoke test in `tests/Release`, which sends one delivery to a short-circuited HTTP layer, so nothing leaves the runner. It also checks that the WP-CLI commands run from the zip.
- **Pre-releases** (D103): the version may carry a suffix such as `0.1.0-alpha.1`. Pushing a tag `v<version>` on main runs the whole CI suite on the tagged commit; unlike a push to main, it never reuses a pull request's result (D44). The `release-zip` artifact of that run, from the Plugin Check job, is the zip to share.
- **Plugin Check** runs on the installed zip on the latest WordPress and fails on any error. Its warnings and the reason for each are in [PLUGIN_CHECK.md](PLUGIN_CHECK.md).
- **Operations:** see [OPERATIONS.md](OPERATIONS.md). For supported versions, see [COMPATIBILITY.md](COMPATIBILITY.md).
