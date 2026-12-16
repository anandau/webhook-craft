# ADR-0001: Platform compatibility and toolchain

- Status: Proposed. This toolchain is in use on the Phase 0 branch. The Phase 0 review recommends accepting the decisions listed under "Review recommendations"; they await product-owner approval. The platform floors stay provisional (ARCHITECTURE.md §2).
- Date: 2026-12-16

## Context

ARCHITECTURE.md §2 and §2.1 set provisional floors (PHP 8.1, WordPress 6.6, optional WooCommerce 9.0) and a WordPress-native React/TypeScript toolchain. Phase 0 must pin the dependencies and record the version matrix it actually used.

## Decision

**Runtime floors (unchanged):** PHP ≥ 8.1, WordPress ≥ 6.6, WooCommerce optional (≥ 9.0 when present). The main plugin file uses only old PHP syntax and checks the floors before it loads any PHP 8.1 code. Activation on an unsupported platform is refused with a message, not a fatal error.

**Development machine used for Phase 0** (macOS 14.0, arm64):

| Tool | Version | Notes |
|---|---|---|
| Node.js | 22.22.3 | `@wordpress/scripts` 38 requires `^22.22.2 \|\| ^24.15.0 \|\| >=26` |
| npm | 10.9.8 | |
| PHP / Composer | **not installed** | PHP checks run in CI (PHP 8.1 and 8.4); `composer.lock` was resolved there |
| Docker | **not installed** | wp-env activation checks run in CI |

**npm packages, pinned exactly (package-lock.json committed):**

| Package | Version | Why |
|---|---|---|
| @wordpress/scripts | 38.0.0 | build, lint, Jest adapter |
| @wordpress/element / components / i18n / data | 10.4.0 / 45.2.0 / 7.4.0 / 11.4.0 | Build-time imports only. Dependency extraction turns them into WordPress script handles, so the runtime uses core's copies. |
| react, react-dom, @types/react(-dom) | 18.3.1, 18.3.28 / 18.3.7 | WordPress 6.6 ships React 18.3. Typing against 18 keeps us off React 19-only APIs. Not bundled. |
| typescript | 5.9.3 | `@wordpress/eslint-plugin` requires `>=5`. TypeScript 7.x (the native compiler) is deliberately not adopted until the WordPress lint stack supports it. |
| jest, babel-jest, jest-environment-jsdom | 30.5.0 | see "Jest vs Vitest" below |
| @wordpress/jest-preset-default, @wordpress/babel-preset-default | 14.2.0, 8.55.0 | upstream "tested legacy combination" |
| @wordpress/eslint-plugin, eslint-plugin-jest | 30.0.0, 29.17.5 | flat config in `eslint.config.cjs` |
| ajv | 8.20.0 | test-only JSON Schema (2020-12) validation of fixtures |
| @wordpress/env | 12.4.0 | clean WordPress environment for activation checks and future E2E |

**Composer constraints** (`composer.json`, platform pinned to PHP 8.1.0): phpunit ^10.5.60 (the last major that supports PHP 8.1), phpstan ^2.1 at level 8 with szepeviktor/phpstan-wordpress ^2.0.3, squizlabs/php_codesniffer ^3.13.5, wp-coding-standards/wpcs ^3.4.1, phpcompatibility/phpcompatibility-wp ^2.1.8. `composer.lock` was resolved by CI at the PHP 8.1.0 platform and is committed. CI installs from it (phpunit 10.5.67, phpstan 2.4.0, phpcs 3.13.6, wpcs 3.4.1).

**Verified build facts:**
- `wp-scripts build` produces `assets/build/index.asset.php` with dependencies `react-jsx-runtime, wp-components, wp-element, wp-i18n`. The `react-jsx-runtime` handle was added in WordPress 6.6, so 6.6 really is the lowest floor this build supports. Raising it would need a product decision.
- The bundle is about 3 KiB and contains no React copy (CI asserts this).

**Coding standards exceptions** (`phpcs.xml.dist`):
- `src/` and `tests/` use PSR-4 file names instead of `class-*.php`.
- Test methods (`test_*`, snake_case per WPCS) do not need docblocks.
- The pure unit suite runs without WordPress, so `WordPress.WP.AlternativeFunctions` is excluded for `tests/`.
- All plugin methods, properties and variables are snake_case per WPCS. Classes stay PSR-4 StudlyCaps.
- Domain exceptions carry stable error codes and are never echoed, so `EscapeOutput.ExceptionNotEscaped` is excluded for `src/Domain` and `src/Infrastructure/Security`.
- WPCS 3 requires long `array()` syntax, and the code follows it.

**Jest vs Vitest:** `@wordpress/scripts` 38 changed `test-unit-js` to run Vitest. The architecture specifies Jest, so we use `wp-scripts test-unit-jest` with the upstream legacy combination above. Upstream says this path is maintained but gets no new features. **Proposed: retain Jest.** There is no Vitest migration in Phase 0. A later migration would need its own ADR and approval.

**DataViews:** `@wordpress/dataviews` 22.3.0 exposes a `./wp` entry for use as a WordPress script. Phase 0 does not depend on it. Whether a public `wp-dataviews` handle exists and works on the WordPress 6.6 floor must be checked in Phase 3 against a real 6.6 install. Until then, the native `@wordpress/components` fallback is the plan of record. **Proposed: defer the DataViews evaluation to Phase 3.**

**Optional APIs:** the Abilities API (`wp_register_ability`) and the AI Client (`wp_ai_client_prompt`) are only feature-detected, with `function_exists`, for the health screen. Nothing requires them.

**Runtime PHP extensions** (Phase 0 review finding 6). Production sites never receive Composer development dependencies, so `require-dev` entries such as `ext-mbstring` say nothing about production hosts.

| Extension | Status in PHP 8.1 | Runtime use | Decision |
|---|---|---|---|
| PCRE, JSON, date, SPL, Reflection, standard | always enabled | regex validation, `json_*`, `checkdate`, `DateTimeImmutable` | Safe to rely on. No declaration needed. |
| mbstring | optional | **none** | The `mb_strlen()` label check was replaced by PCRE code-point counting (`preg_match_all('/./su')`), which also rejects invalid UTF-8. `ext-mbstring` stays in `require-dev` only because PHPUnit requires it. |
| sodium | optional at build time; WordPress also bundles `sodium_compat` | `sodium_memzero` only when present (`function_exists`); health-screen detection | No hard requirement in Phase 0. Phase 2 (vault) decides between native sodium and `sodium_compat`, and reports it on the health screen. |
| intl, iconv, ctype, bcmath, gmp | optional | none | Must not be used at runtime without a new ADR. `CoreBoundaryTest::test_runtime_code_does_not_require_optional_extensions` scans `src/` and `webhook-craft.php` for their functions and classes. |

Integer width: the plugin assumes 64-bit PHP integers for IDs (ADR-0009). 32-bit PHP is not tested.

## Review recommendations (awaiting product-owner acceptance)

1. Retain PHP 8.1 and WordPress 6.6 as the provisional minimum versions.
2. Retain WooCommerce 9.0 as the optional integration floor. CI verifies activation with 9.0.0 on WordPress 6.6 and with the latest WooCommerce on the latest WordPress.
3. Retain Jest. Do not migrate to Vitest during Phase 0.
4. Defer the DataViews evaluation to Phase 3.

## Consequences

- PHP lint, static analysis, unit tests and the activation matrix run in CI. The development machine used for Phase 0 has no PHP, Composer or Docker.
- Supported versions must be confirmed against the real test matrix before release (§17.4).

## Known dependency advisories

`npm audit` reports 16 low or moderate advisories, all in **dev-only** transitive dependencies of `@wordpress/scripts`. npm's suggested fix is a downgrade to `@wordpress/scripts` 35, which is a breaking change. `npm audit --omit=dev` reports 0. These dev tools ship nothing to production.
