# Development milestones and acceptance gates

Each phase is separately reviewed. Implement only the authorized phase; stop and report tests, changed files, limitations, ADRs and next step. Follow ARCHITECTURE.md for detailed specs. Do not skip security to reach a demo. Phase 0 is the first coding task.

| Phase | Deliverable | Gate |
|---|---|---|
| 0 | Standalone plugin bootstrap, PHP/React toolchain, CI, registry/domain interfaces, versioned schema, ADRs | Activates with and without WooCommerce; build/lint/typecheck/tests run; no outbound transport; record platform versions |
| 1 | Pure PHP typed AST compiler, providers, converters, conditions, fixture/preview trace | Exact synthetic payload; null/missing/false/0 and list/object tests; deterministic and bounded; no WP dependency for core tests |
| 2 | WordPress post event, revisions, durable outbox, vault, safe transport, worker and history | Standalone event → frozen payload → fake HTTP; crash, concurrency, dedupe, retry, SSRF and encryption tests |
| 3 | React admin/REST vertical slice | Create draft, select trigger, edit conditions/payload/destination/delivery, preview, publish, enable; logs/replay; permissions/E2E; no Vue or duplicated React |
| 4 | WooCommerce pilot adapter and full MVP converter catalog | Classic + block checkout and HPOS tests; correct event timing; line-item transformations; WP-only still works |
| 5 | Operational hardening | Privacy erasure, environment safeguards, retention, health, release build, performance and staging; no production sends without approval |
| 6 | Agent-ready core beta | Abilities discover/validate/transform/synthetic preview; optional gated draft and log tools; MCP opt-in; malicious/unauthorized access tests; manual functionality without adapter |
| 7 | Public AI-assisted launch candidate | WP AI Client, natural language flow and chain proposals, validation/diff/approval, fake provider tests, optional controlled staging validation |
| 8 | Expansion | Prioritized by pilot/competitive validation; API docs import, diagnosis, profiles, data enrichment, Playground, additional providers, Pro features; runtime AI last |

## Phase 0 checklist
- Inspect repository; never overwrite existing work. Record actual PHP/Node/WordPress/Woo version matrix and pin dependencies. Confirm compatibility of @wordpress scripts, component dependencies and DataViews entry point. Do not introduce experimental/private APIs.
- Composer PSR-4, explicit DI, WPCS/PHPStan/PHPUnit, npm lockfile, TS strict, wp-scripts build/Jest, Playwright/wp-env strategy, CI and release packaging plan. Generate asset manifest; enqueue only plugin admin.
- Activation/deactivation lifecycle, no Woo requirement, safe health/read-only scaffold; no automatic sends. Do not add production credential/storage routines before Phase 2 unless a minimal interface is necessary.
- Define registry definitions, stable IDs, AST v1, bounded DTOs and pure core contracts, synthetic fixture and baseline tests. Schema is shared by UI, REST and future agents. Use precise data types and safe errors.
- ADRs: compatibility, master key provision, queue/retry semantics, event capture, AI exposure, package build. Document conflicts rather than silently altering the architecture.
- Update docs/IMPLEMENTATION_STATUS.md. Run actual checks; report blocked or skipped tests accurately. No hundreds of empty files or fake features. Stop after Phase 0.

## Pilot and launch decision
Before production: confirm actual Marwadi Store triggers and expected Pabbly/Chatflow body, compare fixtures against provider docs, test staging against controlled endpoint, approve explicit live endpoint and traffic limits. Use baseline/after measurements from PRODUCT_SPEC.md. Before WordPress.org submission: clearance/slug, licensing/dependency compliance, readme, privacy disclosures including AI, documented setup/recovery, security and accessibility review, support/rollback strategy. Do not publish without explicit approval.
