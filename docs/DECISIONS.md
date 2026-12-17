# Decision register

| ID | Decision | Status |
|---|---|---|
| D01 | Webhook Craft; WPVibes; WebhookCraft namespace; proposed slug webhook-craft | Brand frozen by product owner; public clearance pending |
| D02 | Standalone WordPress; WooCommerce optional | Confirmed direction |
| D03 | React via WordPress packages and @wordpress/scripts, not Vue; PHP PSR-4/DI | Accepted (ADR-0001): toolchain and pinned versions; Jest retained; platform floors provisional |
| D04 | Data-first visual builder, field chains, scoped array mapping, real-data preview | Product direction from brainstorming; UX details proposed |
| D05 | Trigger-first tabs, one event and destination per flow, no DAG | Proposed implementation scope |
| D06 | Schema-driven UI, REST and agent contracts share application services | Proposed architecture |
| D07 | Synchronous bounded capture/frozen request then async outbox, Action Scheduler | Accepted (ADR-0003, ADR-0004); verify performance and failure windows in Phases 2 and 4 |
| D08 | Custom DB tables, immutable revisions, safe retry defaults, external encryption key | Retry defaults and external key accepted (ADR-0002, ADR-0004); key rotation in Phase 2; operational UX reviewed before launch |
| D09 | AI optional: Abilities/MCP opt-in for beta, AI Client setup assistance after core | Accepted (ADR-0005): optional, permission-controlled, off by default; no runtime inference in MVP |
| D10 | Free/Pro separation later; no execution metering in plugin | Commercial hypothesis; not final pricing |
| D11 | Versioned AST v1 publish schema; typed values (entry-list objects, strict RFC3339); numeric precision contract | Accepted (ADR-0007, ADR-0008, ADR-0009); duplicate keys rejected (ADR-0011) and decimal-as-number serialization direction set for 1B (ADR-0010) |
| D12 | Delivery identifier header `X-Webhook-Craft-Delivery-Id` (replaces legacy `X-Payload-Engine-Delivery-Id`) | Accepted (ADR-0007); ARCHITECTURE.md §10 updated |
| D13 | Phase 1 is delivered in reviewed checkpoints 1A, 1B and 1C (`docs/PHASE_1_PLAN.md`); strict JSON decoding, validation architecture and decimal-number serialization in ADR-0010 to ADR-0012 | Accepted 2026-12-17: checkpoint plan by decision D2 (1B and 1C each need a separate start approval); ADR-0010 to ADR-0012 by decision D1. Checkpoint 1A was merged through PR #11 (`58b8beb`) after an approved Codex review. Checkpoint 1B (PR #16): ADR-0013 accepted by decision D4 (A); evaluation errors built only by a code-validating factory, PHPCS rules unchanged, by decision D5 (C); `phone.normalize` deferred to Phase 4 with a runtime dependency approval rule by decision D6 (A). Checkpoint 1B was merged through PR #16 (`4526269`). Checkpoint 1C (authorized 2026-12-17): missing condition operands make rules false and the flow-wide policy covers payload nodes only, by decision D7; the trace previews standard scalars and redacts personal values and intermediate results, by decision D8; both recorded in ADR-0014, which was accepted with the Codex review corrections (derived sensitivity through maps and filters, empty transform chains, literal fallbacks, a 4 MiB created-text budget, full trace attributes) by decision D9 (B); the latest WordPress/WooCommerce activation job raises the WP-CLI memory limit to 512M and fails when a capability query fails, by decision D10 (A) |

## Open decisions and blockers
- Private repository `anandau/webhook-craft` initialized and V2 documentation committed. Development issues #1–#9 created. Phase 0 (foundation, issue #1) was completed and accepted on 2026-12-16 through PR #10; ADR-0001 to ADR-0009 form the accepted architectural baseline (`docs/adr/README.md`). Phase 1 (issue #2) is in progress: checkpoint 1A was merged on 2026-12-17 through PR #11 (`58b8beb`); checkpoints 1B and 1C need separate start approval.
- Verify `webhook-craft` WordPress.org slug with official naming check, domains and trademark; current internal naming freeze does not equal clearance. Prefix used consistently as `webhook_craft_` for globals, options, capabilities, hooks and custom table suffixes after WP site prefix; avoid short `wc_` collision with WooCommerce.
- Minimum versions and exact JS dependency versions remain provisional; use feature checks for newer AI APIs. Confirm DataViews support and fallback.
- Master key: external provisioning accepted (ADR-0002); rotation in Phase 2; a lower-friction managed-host option remains open. No insecure fallback. Validate crypto and queue operational needs with hosting. Confirm retention/resource defaults and privacy requirements.
- Trigger semantics for actual store (submitted vs processing vs paid); Pabbly chargeable tasks; direct Chatflow API schema/authorization. No live account or real order accessed.
- Hands-on competitor benchmarking not completed. Claims of unique features and measurable savings require evidence.
- Visual identity/color/logo is not finalized; product name frozen only. Native WordPress UI comes first; branding assets can follow.
- Core beta includes Abilities compatibility; public AI assistance targets Phase 7; API import, diagnosis and runtime AI deferred. Confirm priorities after core prototype. Scheduled/manual/custom-hook triggers, multiple triggers, richer providers and computed multi-field expressions are future features unless an approved ADR changes scope.
