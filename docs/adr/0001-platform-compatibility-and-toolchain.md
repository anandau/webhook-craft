# ADR-0001: Platform compatibility and toolchain

- Status: Accepted for Phase 0. The platform floors are still provisional (ARCHITECTURE.md §2).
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

**Composer constraints** (`composer.json`, platform pinned to PHP 8.1.0): phpunit ^10.5.60 (the last major that supports PHP 8.1), phpstan ^2.1 at level 8 with szepeviktor/phpstan-wordpress ^2.0.3, squizlabs/php_codesniffer ^3.13.5, wp-coding-standards/wpcs ^3.4.1, phpcompatibility/phpcompatibility-wp ^2.1.8. **There is no `composer.lock` yet**, because Composer was not available. The CI floor job uploads the resolved lock as an artifact so a reviewer can commit it.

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

**Jest vs Vitest:** `@wordpress/scripts` 38 changed `test-unit-js` to run Vitest. The architecture specifies Jest, so we use `wp-scripts test-unit-jest` with the upstream legacy combination above. Upstream says this path is maintained but gets no new features. **Open question for the product owner:** migrate to Vitest in a later phase (recommended before Phase 3 E2E work) or stay on Jest.

**DataViews:** `@wordpress/dataviews` 22.3.0 exposes a `./wp` entry for use as a WordPress script. Phase 0 does not depend on it. Whether a public `wp-dataviews` handle exists and works on the WordPress 6.6 floor must be checked in Phase 3 against a real 6.6 install. Until then, the native `@wordpress/components` fallback is the plan of record.

**Optional APIs:** the Abilities API (`wp_register_ability`) and the AI Client (`wp_ai_client_prompt`) are only feature-detected, with `function_exists`, for the health screen. Nothing requires them.

## Consequences

- PHP lint, static analysis and tests were written but not executed in Phase 0. Their first run is in CI, or locally once PHP 8.1+ and Composer are installed.
- Supported versions must be confirmed against the real test matrix before release (§17.4).

## Known dependency advisories

`npm audit` reports 16 low or moderate advisories, all in **dev-only** transitive dependencies of `@wordpress/scripts`. npm's suggested fix is a downgrade to `@wordpress/scripts` 35, which is a breaking change. `npm audit --omit=dev` reports 0. These dev tools ship nothing to production.
