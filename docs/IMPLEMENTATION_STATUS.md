# Implementation status

Status (16 December 2026): **Phase 0 is implemented on branch `feature/phase-0-foundation`. The corrections from the independent Phase 0 review (findings 1–8) are applied, and the branch awaits final review in draft PR #10.** Nothing is merged or deployed. Every check (JS, PHP on 8.1 and 8.4, and WordPress activation with and without WooCommerce) passes in GitHub Actions. This machine has no PHP, Composer or Docker, so the PHP and activation checks ran only in CI.

- [ ] Phase 0: Foundation (implemented, review corrections applied, all checks green in CI, **final review pending**)
- [ ] Phase 1: Core engine
- [ ] Phase 2: Durable standalone vertical slice
- [ ] Phase 3: React admin
- [ ] Phase 4: WooCommerce pilot
- [ ] Phase 5: Hardening
- [ ] Phase 6: Agent-ready core beta
- [ ] Phase 7: AI-assisted launch
- [ ] Phase 8: Expansion (separately approved)

## Phase 0: what exists

| Area | Delivered |
|---|---|
| Plugin entry and lifecycle | `webhook-craft.php` checks PHP 8.1, WordPress 6.6 and the autoloader before loading modern code. Activation is refused, without a fatal error, on unsupported platforms and on multisite network activation. Activation grants the 7 `webhook_craft_*` capabilities to administrators. Deactivation preserves data. No tables, scheduled actions, options or sends. |
| Composition root | `Bootstrap\Plugin` (constructor DI, boots once) wires only the admin health screen. No service locator. |
| Admin | One menu page (`webhook_craft_manage_settings`). The React bundle is enqueued only on that screen, from the generated `index.asset.php`. The read-only System health panel shows versions, whether WooCommerce, the Abilities API and the AI Client are present (detection only), whether sodium is available, and the master key status (never its value). A notice states that flows and delivery are not available. |
| Domain contracts (pure PHP) | `DataValue` / `ValueType` (missing, null, "", false, 0, decimal string, `{}` and `[]` all distinct; objects as string-keyed ordered entries; strict RFC3339; exact integer parsing, ADR-0008/0009), `FieldDefinition`, `Sensitivity`, a generic `Registry` (duplicate, wrong-kind and post-freeze rejection, deterministic catalog), `StableId`, Trigger/Provider/Transformer/Operator definitions, `EventEnvelope` (count and byte-bounded context, ADR-0003) / `EntityReference` / `SampleReference`, `TransformContext`, and the `Clock`, `Trigger`, `EventSink`, `Transformer` and `ConditionOperator` interfaces. `FlowSchema` holds the version and the §7.2 caps. |
| AST v1 schema | `schema/flow-definition.v1.schema.json` (JSON Schema 2020-12) is the shared structural contract for **publishable** definitions: non-empty condition groups, reserved keys rejected at any depth in configuration JSON, and safe-integer-only numbers. `admin/src/types/ast.ts` holds the matching TypeScript types. The structural and semantic split is tabulated in ADR-0007. |
| Synthetic fixtures | The canonical flow (§7.1), a synthetic order 1042 sample keyed by field ID, and the expected §16 A payload. |
| Toolchain | Pinned npm lockfile and `composer.lock` (resolved at the PHP 8.1.0 platform). Composer config for PHPCS/WPCS, PHPCompatibilityWP, PHPStan level 8 and PHPUnit 10. ESLint, strict TypeScript, Jest, `wp-scripts build`, wp-env (WordPress 6.6.2, PHP 8.1). CI: JS job, PHP 8.1/8.4 job, and wp-env activation on 3 environments (with and without WooCommerce), including an unauthorized-user check. |
| ADRs | `docs/adr/0001`–`0009`: compatibility and toolchain, master key, event capture, outbox and retry, AI exposure, packaging, AST interpretations, typed value representation, numeric precision. All are **Proposed**, with the review's recommendations recorded for product-owner acceptance. |

Not implemented, deliberately: data providers and resolver, compiler, conditions, transformers (Phase 1); persistence, vault, queue, transport, triggers (Phase 2); REST and flow UI (Phase 3); WooCommerce adapter (Phase 4). `DataProviderInterface` / `ResolutionContext` move to Phase 1, and `TransportInterface` / `QueueInterface` to Phase 2, so Phase 0 does not ship empty DTO skeletons. The `webhook_craft_register_integrations` action is not fired yet, because there is nothing to register. Uninstall cleanup is deferred: capabilities granted to administrators remain after uninstall until the Phase 5 opt-in cleanup.

## Checks actually run

Local (Node 22.22.3) and in GitHub Actions on PR #10:

| Check | Result |
|---|---|
| `npm run lint:js` | ✅ pass (0 problems) |
| `npm run typecheck` | ✅ pass |
| `npm run test:js` | ✅ 50/50 tests pass in 3 suites (schema, fixtures, boot data) |
| `npm run build` | ✅ `index.js` about 3 KiB plus `index.asset.php` (deps: react-jsx-runtime, wp-components, wp-element, wp-i18n). No bundled React. |
| `npm audit --omit=dev` | ✅ 0 vulnerabilities (all 16 low/moderate findings are in dev tooling; see ADR-0001) |
| `composer lint:php` (WPCS 3.4.1, PHPCompatibilityWP) | ✅ pass in CI on PHP 8.1 and 8.4 |
| `composer analyse` (PHPStan 2.4.0, level 8) | ✅ pass in CI. Two negative tests that pass deliberately invalid arguments are listed under `ignoreErrors` in `phpstan.neon.dist`; no other errors are suppressed. |
| `composer test:php` (PHPUnit 10.5.67) | ✅ 132 tests (including data-provider cases), 1,864 assertions, in CI on PHP 8.1 and 8.4 |
| wp-env activation | ✅ in CI on WordPress 6.6 / PHP 8.1 without WooCommerce, WordPress 6.6 / PHP 8.1 with WooCommerce 9.0.0, and the latest WordPress / PHP 8.3 with the latest WooCommerce. Each job activates, checks capabilities, deactivates, reactivates, loads the admin screen as an administrator, checks that the bundle stays off the dashboard, and checks `debug.log`. It also checks that **editor and subscriber users get HTTP 403** on the plugin screen with no plugin markup or boot data (all three environments), and that the editor role has no `webhook_craft_*` capability. |
| PHP checks on this machine | ⛔ Not run locally: PHP, Composer and Docker are not installed. |

Fixes found by the first CI runs and applied on the branch: generic `list<…>` and `class-string<T>` parameter types moved to `@phpstan-param` (the WPCS docblock sniff requires the native type), docblock alignment, two PHPStan level 8 findings in `AdminPage` (non-empty script URL and dependencies), and two CI script issues (wp-env swallowed `--version` when pinning WooCommerce 9.0.0, and WooCommerce 9.0 redirects the first admin request to its setup wizard).

## Phase 0 review corrections (findings 1–8)

| # | Finding | Change | Evidence |
|---|---|---|---|
| 1 | Typed object representation | `DataValue` objects are ordered `[string key, value]` entries. `object_from_entries()` (lossless; rejects duplicate and non-string keys) and `object_of()` (PHP integer keys converted back to their exact text). New accessors: `object_entries`, `object_keys`, `object_get`, `list_items`. Readonly properties. Serializer contract documented in ADR-0008. | `DataValueTest`: numeric-string keys `"0"`/`"1042"`/`"1043"`, mixed key types and order, a decoded JSON round trip, nested objects and lists, `{}` vs `[]`, duplicate and malformed entries, immutability |
| 2 | Strict datetime validation | Calendar date, time and offset range checks with leap years; fractions of 1–9 digits and explicit offsets kept as given; unsupported forms documented (ADR-0008). Regex anchors use `\z` everywhere (no trailing newline). | `DataValueTest`: 11 valid and 23 invalid cases, including `2026-02-30T10:00:00Z` and `2026-99-99T25:70:00Z` |
| 3 | AST structural validation | `minItems: 1` on condition groups (top level, nested, filters); recursive `jsonValue`/`jsonKey` for literal values, default values and options; publish-only scope and the structural vs semantic table in ADR-0007. | `schema.test.ts`: 9 new tests fail against the old schema and pass now; `CoreBoundaryTest` checks the schema against `FlowSchema` |
| 4 | Numeric precision | ADR-0009: PHP `int` full range at runtime with `integer_from_string()` overflow rejection; decimals only as strings, rejecting negative zero at any scale; configuration numbers limited to ±(2^53 − 1) integers; large IDs as strings; no floats. | `DataValueTest` boundaries (`PHP_INT_MAX`/`MIN`, overflow, `-0.00`), `schema.test.ts` boundaries (±`MAX_SAFE_INTEGER`, ±1 beyond, fractions at depth) |
| 5 | Bounded event envelope | 256-byte limit per context value and 2,048-byte limit for all context, measured in bytes; stable codes `webhook_craft_context_value_too_large` and `webhook_craft_context_bytes_exceeded` (ADR-0003). | `EventEnvelopeTest`: exact limits accepted, +1 byte rejected, multibyte counted in bytes, decimal values, aggregate limit |
| 6 | Runtime extension compatibility | `mb_strlen()` replaced by PCRE code-point counting, which also rejects invalid UTF-8. Runtime extension review in ADR-0001; `ext-mbstring` stays dev-only (PHPUnit needs it). `composer.json` and `composer.lock` are unchanged. | `DefinitionTest` (191 vs 192 code points, 4-byte characters, invalid UTF-8); `CoreBoundaryTest::test_runtime_code_does_not_require_optional_extensions` |
| 7 | ADR resolution | Review recommendations recorded in ADR-0001 to 0005 and 0007, plus the index. Everything stays **Proposed**: nothing is marked approved, and `ARCHITECTURE.md` is unchanged (the `X-Webhook-Craft-Delivery-Id` rename is only proposed). | `docs/adr/README.md` |
| 8 | Final verification | All checks rerun; unauthorized-user admin test added to CI. | Table above |

## Open issues and release blockers

1. Phase 0 review and acceptance (PR #10). The PHP and activation gates have passed in CI.
2. Local PHP tooling is optional: contributors without PHP 8.1+, Composer and Docker rely on CI for the PHP and activation checks.
3. Product-owner acceptance requested for ADR-0001 to 0009 as recorded in `docs/adr/README.md`: the floors, the WooCommerce 9.0 floor, keeping Jest, deferring DataViews, external key provisioning (rotation in Phase 2), capture and retry semantics, optional AI, the AST interpretations and `X-Webhook-Craft-Delivery-Id`, typed values and the numeric contract.
4. Deferred to Phase 1 by design: the PHP semantic validator (duplicate object-node keys, totals and depth, scopes, registered IDs, number lexical form), the serializer that follows ADR-0008, and the policy for duplicate keys inside literal JSON text (`ext/json` keeps the last one).
5. The draft (incomplete definition) check is a separate, looser validator in Phase 3. This schema is for publishable definitions only.
6. Carried over from `docs/DECISIONS.md`: slug and trademark clearance; pilot trigger semantics and the Pabbly contract; DataViews compatibility on the WordPress 6.6 floor (to verify in Phase 3); hosting checks for the queue and crypto.
7. Missing before any release: the GPL `LICENSE` text and `readme.txt` (Phase 5).

## Next proposed phase

Phase 1 (core engine), after Phase 0 is reviewed and approved. It covers: resolver with fake providers, AST semantic validator, compiler, template interpolation, condition evaluator, the base transformers needed for §16 A (`text.trim`, `text.default`, `phone.normalize` via a maintained libphonenumber port, which needs a dependency ADR, and `collection.join`), and a fixture test that compiles `order-pilot.v1.json` with `order-1042.synthetic.json` into exactly `order-pilot.payload.json`.
