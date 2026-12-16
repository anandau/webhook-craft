# Decision register

| ID | Decision | Status |
|---|---|---|
| D01 | Webhook Craft; WPVibes; WebhookCraft namespace; proposed slug webhook-craft | Brand frozen by product owner; public clearance pending |
| D02 | Standalone WordPress; WooCommerce optional | Confirmed direction |
| D03 | React via WordPress packages and @wordpress/scripts, not Vue; PHP PSR-4/DI | React direction confirmed; specific package versions provisional |
| D04 | Data-first visual builder, field chains, scoped array mapping, real-data preview | Product direction from brainstorming; UX details proposed |
| D05 | Trigger-first tabs, one event and destination per flow, no DAG | Proposed implementation scope |
| D06 | Schema-driven UI, REST and agent contracts share application services | Proposed architecture |
| D07 | Synchronous bounded capture/frozen request then async outbox, Action Scheduler | Proposed; verify performance and failure windows |
| D08 | Custom DB tables, immutable revisions, safe retry defaults, external encryption key | Proposed; review operational UX before launch |
| D09 | AI optional: Abilities/MCP opt-in for beta, AI Client setup assistance after core | Proposed staged release; no mandatory AI, no runtime inference in MVP |
| D10 | Free/Pro separation later; no execution metering in plugin | Commercial hypothesis; not final pricing |

## Open decisions and blockers
- Private repository `anandau/webhook-craft` initialized and V2 documentation committed. Development issues #1–#9 created. No coding session or plugin build has been initiated; the package remains a specification.
- Verify `webhook-craft` WordPress.org slug with official naming check, domains and trademark; current internal naming freeze does not equal clearance. Prefix used consistently as `webhook_craft_` for globals, options, capabilities, hooks and custom table suffixes after WP site prefix; avoid short `wc_` collision with WooCommerce.
- Minimum versions and exact JS dependency versions remain provisional; use feature checks for newer AI APIs. Confirm DataViews support and fallback.
- Decide master key provisioning usability; no insecure fallback. Validate crypto and queue operational needs with hosting. Confirm retention/resource defaults and privacy requirements.
- Trigger semantics for actual store (submitted vs processing vs paid); Pabbly chargeable tasks; direct Chatflow API schema/authorization. No live account or real order accessed.
- Hands-on competitor benchmarking not completed. Claims of unique features and measurable savings require evidence.
- Visual identity/color/logo is not finalized; product name frozen only. Native WordPress UI comes first; branding assets can follow.
- Core beta includes Abilities compatibility; public AI assistance targets Phase 7; API import, diagnosis and runtime AI deferred. Confirm priorities after core prototype. Scheduled/manual/custom-hook triggers, multiple triggers, richer providers and computed multi-field expressions are future features unless an approved ADR changes scope.
