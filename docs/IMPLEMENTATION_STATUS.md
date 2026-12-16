# Implementation status

Status (16 December 2026): **Phase 0 is implemented on branch `feature/phase-0-foundation` and awaits review.** Nothing is committed, pushed or deployed yet. The JS toolchain checks ran and pass. **The PHP checks and the WordPress activation checks have not run**: this machine has no PHP, Composer or Docker, and downloading a standalone PHP binary was not permitted in the session. Both are wired into CI and must pass before Phase 0 can be accepted.

- [ ] Phase 0: Foundation (implemented, **review pending, PHP/WordPress gates unverified**)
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
| Domain contracts (pure PHP) | `DataValue` / `ValueType` (missing, null, "", false, 0, decimal string, `{}` and `[]` all distinct), `FieldDefinition`, `Sensitivity`, a generic `Registry` (duplicate, wrong-kind and post-freeze rejection, deterministic catalog), `StableId`, Trigger/Provider/Transformer/Operator definitions, `EventEnvelope` / `EntityReference` / `SampleReference`, `TransformContext`, and the `Clock`, `Trigger`, `EventSink`, `Transformer` and `ConditionOperator` interfaces. `FlowSchema` holds the version and the §7.2 caps. |
| AST v1 schema | `schema/flow-definition.v1.schema.json` (JSON Schema 2020-12) is the shared structural contract. `admin/src/types/ast.ts` holds the matching TypeScript types. |
| Synthetic fixtures | The canonical flow (§7.1), a synthetic order 1042 sample keyed by field ID, and the expected §16 A payload. |
| Toolchain | Pinned npm lockfile. Composer config for PHPCS/WPCS, PHPCompatibilityWP, PHPStan level 8 and PHPUnit 10. ESLint, strict TypeScript, Jest, `wp-scripts build`, wp-env (WordPress 6.6.2, PHP 8.1). CI: JS job, PHP 8.1/8.4 job, and wp-env activation on 3 environments (with and without WooCommerce). |
| ADRs | `docs/adr/0001`–`0007`: compatibility and toolchain, master key, event capture, outbox and retry, AI exposure, packaging, AST interpretations. |

Not implemented, deliberately: data providers and resolver, compiler, conditions, transformers (Phase 1); persistence, vault, queue, transport, triggers (Phase 2); REST and flow UI (Phase 3); WooCommerce adapter (Phase 4). `DataProviderInterface` / `ResolutionContext` move to Phase 1, and `TransportInterface` / `QueueInterface` to Phase 2, so Phase 0 does not ship empty DTO skeletons. The `webhook_craft_register_integrations` action is not fired yet, because there is nothing to register. Uninstall cleanup is deferred: capabilities granted to administrators remain after uninstall until the Phase 5 opt-in cleanup.

## Checks actually run (local, Node 22.22.3)

| Check | Result |
|---|---|
| `npm run lint:js` | ✅ pass (0 problems) |
| `npm run typecheck` | ✅ pass |
| `npm run test:js` | ✅ 37/37 tests pass in 3 suites (schema, fixtures, boot data) |
| `npm run build` | ✅ `index.js` about 3 KiB plus `index.asset.php` (deps: react-jsx-runtime, wp-components, wp-element, wp-i18n). No bundled React. |
| `npm audit --omit=dev` | ✅ 0 vulnerabilities (all 16 low/moderate findings are in dev tooling; see ADR-0001) |
| `composer lint:php` / `analyse` / `test:php` | ⛔ **Not run**: PHP and Composer are not installed. 44 PHPUnit test methods are written (DataValue, Registry, definitions, EventEnvelope, MasterKeyReadiness, core boundary and fixture consistency). |
| wp-env activation (with and without WooCommerce) | ⛔ **Not run**: Docker is not installed. Defined in the CI `activation` job. |
| CI workflow | ⛔ Not run: nothing has been pushed. The YAML parses. |

## Open issues and release blockers

1. **Blocker for accepting Phase 0:** run the PHP checks and the wp-env activation matrix, either locally after installing PHP 8.1+, Composer and Docker, or in CI after an authorized push. Fix whatever they report. The PHP code was written to WPCS and PHPStan level 8, but nothing has checked it yet.
2. Commit the `composer.lock` resolved at the PHP 8.1 platform (the CI floor job uploads it as an artifact).
3. Product-owner decisions requested: Jest vs Vitest (ADR-0001); the AST v1 interpretations (ADR-0007, including the `X-Payload-Engine-Delivery-Id` header name); master key rotation UX (ADR-0002).
4. Carried over from `docs/DECISIONS.md`: slug and trademark clearance; pilot trigger semantics and the Pabbly contract; DataViews compatibility on the WordPress 6.6 floor (to verify in Phase 3); hosting checks for the queue and crypto.
5. Missing before any release: the GPL `LICENSE` text and `readme.txt` (Phase 5).

## Next proposed phase

Phase 1 (core engine), after Phase 0 is reviewed and the PHP and activation gates pass. It covers: resolver with fake providers, AST semantic validator, compiler, template interpolation, condition evaluator, the base transformers needed for §16 A (`text.trim`, `text.default`, `phone.normalize` via a maintained libphonenumber port, which needs a dependency ADR, and `collection.join`), and a fixture test that compiles `order-pilot.v1.json` with `order-1042.synthetic.json` into exactly `order-pilot.payload.json`.
