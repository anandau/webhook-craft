# Start here: Webhook Craft v2

This package supersedes the original Payload Engine specification. It contains a consolidated, implementation-oriented product and technical design, not an installable plugin. Brand: Webhook Craft by WPVibes. Slug `webhook-craft` remains pending public clearance. All ordinary flows must work without WooCommerce and AI; WooCommerce is the first business integration.

## Repository handoff
Create or select a private repository (suggested `wpvibes/webhook-craft`), extract these files into its root, review any existing instructions before merging, then open the repository in Codex. Do not overwrite existing work. The package does not include code or dependencies. No repository changes or agent launch were made.

## Prompt to paste into Codex

> Read AGENTS.md, ARCHITECTURE.md and every document in docs/ in full. This is Webhook Craft, a standalone WordPress-native outbound webhook builder and data transformation engine by WPVibes. Use React via @wordpress/element, TypeScript, @wordpress/data and @wordpress/scripts; use native WordPress components and compatible DataViews/DataForm. PHP PSR-4, constructor DI and WPCS. WooCommerce and AI must be optional. Inspect the repository and tooling, propose a short Phase 0 plan, then implement Phase 0 only according to docs/ROADMAP.md. Establish a safe standalone bootstrap, reproducible build/test toolchain, typed versioned AST and registry contracts, synthetic fixtures, and ADRs. Do not implement the full plugin, access live data, contact endpoints or call a real AI provider. Run the available checks, report actual results and blockers, update docs/IMPLEMENTATION_STATUS.md, and stop for review. Do not publish, push or deploy unless separately requested.

For subsequent phases: “Read the architecture, ADRs, implementation status and current code. Implement Phase N only with its acceptance tests. Report changes, actual test results, blockers and next steps; stop for review.”

## Documents
- `AGENTS.md`: mandatory implementation rules and review protocol.
- `ARCHITECTURE.md`: normative technical architecture, contracts, schema, persistence, delivery, REST, admin, security, test matrix, AI foundation.
- `docs/PRODUCT_SPEC.md`: customer jobs, differentiation, scope and the reference use case.
- `docs/UI_UX.md`: screen-by-screen native React experience.
- `docs/AI_READINESS.md`: capability catalog, agent access, AI proposals and privacy.
- `docs/ROADMAP.md`: phased deliverables and gates.
- `docs/DECISIONS.md`: confirmed direction, proposed defaults and open questions.
- `docs/IMPLEMENTATION_STATUS.md`: current status, to update each phase.

ARCHITECTURE.md is normative for technical contracts; ROADMAP.md clarifies scope and ordering; AGENTS.md applies across all work. If a contradiction appears, record an ADR and resolve before building that behavior. No plugin has been implemented or tested. See DECISIONS.md for explicit limitations.
