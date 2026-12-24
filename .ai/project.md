# Project: Webhook Craft

## Purpose
Webhook Craft by WPVibes is a standalone, WordPress-native outbound webhook builder and data-transformation engine. WooCommerce is the first business integration, but it is not a dependency. Mandatory implementation rules are in `AGENTS.md`; the product and technical specification is `ARCHITECTURE.md`.

## Stack
- PHP ≥ 8.1 (provisional floor), PSR-4 `WPVibes\WebhookCraft`, WordPress Coding Standards, PHPStan level 8, PHPUnit.
- TypeScript + React via `@wordpress/element`, `@wordpress/data`, `@wordpress/scripts` 38. Node ≥ 22.22.2, npm ≥ 10.
- WordPress ≥ 6.6 (provisional); WooCommerce optional (≥ 9.0 when present).

## Commands
Agents run **check** before every handover. Details are in `docs/DEVELOPMENT.md`.

| Purpose | Command |
|---|---|
| Setup | `composer install && npm ci` |
| **Check (all local gates)** | `composer check && npm run check` |
| PHP only | `composer check`: `lint:php` (PHPCS), `analyse` (PHPStan), `test:php` (PHPUnit unit suite) |
| JS only | `npm run check`: `lint:js`, `typecheck`, `test:js`, `build` |
| Integration (wp-env only) | `composer test:integration` in the disposable `.wp-env.integration.json` environment (see `docs/DEVELOPMENT.md`); runs in CI. It refuses every other site, including the development environment |

Tests must not make network calls. Use fake transports and adapters, as `AGENTS.md` requires.

## CI
Required checks (exact names, all from the `github-actions` app, `.github/workflows/ci.yml`):
- `JS lint, typecheck, unit tests, build`
- `PHP 8.1 lint, static analysis, unit tests`
- `PHP 8.4 lint, static analysis, unit tests`
- `Activate on WP 6.6 / PHP 8.1, no WooCommerce`
- `Activate on WP 6.6 / PHP 8.1, WooCommerce 9.0`
- `Activate on WP latest / PHP 8.3, WooCommerce latest`
- `Integration on WP 6.6 / PHP 8.1` and `Integration on WP latest / PHP 8.3` (added in checkpoint 2A by decision D14; required once they first pass on `main`)
- `Integration on WP 6.9 / PHP 8.1` (added in checkpoint 6A by decision D82: the agent tools' floor; required once it first passes on `main`)
- `Release zip on WP …` (four entries, added in checkpoint 5D by decision D70): the zip from `tools/build-zip.sh`, installed on a clean WordPress, with the release smoke test and, on the latest, Plugin Check
- `MCP Adapter on WP …` (three entries, added in checkpoint 6C by decision D82, ADR-0031): the MCP suite with the adapter 0.7.4 on WordPress 6.9 and latest, and the integration suite with the adapter installed on 6.6; required once they first pass on `main`

Default branch is `main`, and the merge method is squash. `main` currently has no branch protection, so the review checklist in the PR template is the enforcement.

## Architecture sources (authoritative, in this order)
- `ARCHITECTURE.md` is normative for technical contracts.
- `docs/adr/`: ADRs 0001–0009, 0011 and 0012 are Accepted; ADR-0010 is accepted as the direction for checkpoint 1B. The register is `docs/adr/README.md`. Proposed ADRs are not binding until accepted.
- `docs/DECISIONS.md`, `docs/ROADMAP.md` (phase scope and gates), `docs/PRODUCT_SPEC.md`, `docs/UI_UX.md`, `docs/AI_READINESS.md`.
- `docs/IMPLEMENTATION_STATUS.md` is maintained by the implementer at the end of each phase or checkpoint.

## Protected paths: changes need a product-owner decision
| Category | Paths |
|---|---|
| architecture / accepted_adr_change | `ARCHITECTURE.md`, `docs/adr/**` (new ADRs, status changes, the register), `docs/DECISIONS.md`, `schema/**` (the versioned AST schema) |
| product_scope | `docs/PRODUCT_SPEC.md`, `docs/ROADMAP.md`, `docs/UI_UX.md`, `docs/AI_READINESS.md`, `docs/PHASE_*_PLAN.md` (including **new** plans) |
| free_vs_pro | Any feature gating, licensing or Free/Pro split (see `docs/DECISIONS.md` D10) |
| runtime_dependency | `composer.json`, `composer.lock`, `package.json`, `package-lock.json`: new runtime dependencies or changed scripts. Dev-only version bumps are routine but must be listed in the handover |
| ci_quality_gates | `.github/**`, `phpcs.xml.dist`, `phpstan.neon.dist`, `phpunit.xml.dist`, `eslint.config.cjs`, `jest.config.js`, `tsconfig.json`; also deleted tests, weakened assertions, added skips, and added `phpcs:ignore`, `@phpstan-ignore`, `eslint-disable` or `@ts-*` suppressions |
| security_privacy_policy | `SECURITY.md`, `PRIVACY.md`, master-key and secret handling, endpoint policy |
| deployment_release | `.distignore`, `readme.txt`, release or packaging scripts, plugin version header |
| agent instructions | `AGENTS.md`, `CLAUDE.md`, `START_HERE.md`, `.ai/policy.md`, `.claude/**`, `.codex/**`, `.agents/**`, `.mcp.json` |

**Grouping:** a substantive change and the documentation that only records it form **one** decision. Example: new ADRs plus their rows in the ADR register and `docs/DECISIONS.md`.

## Conventions
- Follow `AGENTS.md`: incremental changes with tests, no placeholder features, no secrets, PII or full webhook URLs in code, tests, logs or commits.
- Money stays as decimal strings. Preserve null, missing, false and zero distinctly. No loose comparisons.
- Update `docs/IMPLEMENTATION_STATUS.md` at the end of each checkpoint. Name branches `feature/<phase>-<slug>`, or `fix/…` and `chore/…`.

## Out of scope for agents
- Pushing to `main`, publishing, deploying, plugin submission, domain registration, and real endpoints, stores or credentials (see `AGENTS.md`).
