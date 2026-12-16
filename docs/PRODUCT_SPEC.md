# Webhook Craft | Product specification v2

## Positioning
Webhook Craft is a WordPress-native, AI-ready outbound webhook builder and data preparation engine by WPVibes. Webhooks are the discovery category; visual data preparation, transparent transformations, safe delivery and AI assistance are the differentiation. Brand promise: **Webhooks, crafted your way.** AI message: **AI builds it. WordPress runs it.** Use these as proposed messaging, not claims about shipped features. The brand name is frozen internally; slug, domain and trademark clearance are pending.

## Users and jobs to be done
| User | Job | Desired result |
|---|---|---|
| Store operator | Send an order to Pabbly/Chatflow or shipping/ERP API | Exact customer and item format; fewer downstream steps |
| WordPress administrator | Send post or user event to an existing tool | No custom PHP; easy configuration |
| Agency/developer | Implement and maintain custom API connections | Reproducible mappings, reliable logs, fewer one-off snippets |
| AI agent operator | Discover valid fields and propose a flow | Typed, inspectable, permission-bound configuration |

## Scope and release gates
- P0/core beta: single event and HTTP destination per flow, WordPress + optional WooCommerce event adapters, condition builder, typed nested payload editor, field-level chains, collection map/filter/join/count/sum, synthetic and authorized real-record preview, intermediate trace, credentials, asynchronous delivery, retries, replay, logs, native WordPress React UI, capability registry, Abilities API adapter where available. MVP scope is the architecture's enumerated trigger/transformer catalog, not every possible WordPress event. MCP compatibility is opt-in and depends on a supported adapter/client.
- P1/public AI-assisted launch: prompt-to-draft, field/chain suggestions, review diff, validation and explicit approval, using the WordPress AI Client when available and configured. The manual experience remains complete.
- P2/expansion: API specification import, advanced diagnosis, reusable schemas/profiles, richer related object enrichment (customer history, allowlisted custom fields), Transformer Playground, additional integrations, templates, advanced collection grouping/sorting and safe computed values. Runtime AI is later and separately consented.
- Not in scope: general DAG or automation canvas, incoming webhooks, bidirectional sync, arbitrary PHP/JS/SQL execution, mandatory cloud service, per-delivery pricing, hundreds of native destinations, universal protocol support. Generic HTTP integration is the initial promise, not guaranteed compatibility with every API.

## Differentiation hypotheses
1. Field-first experience: apply a typed transformation chain inline, not a separate workflow action for each operation.
2. Visual collection processing: map arbitrary nested objects, filter, aggregate and format line items without PHP.
3. Context-aware WordPress fields: source and scope determine available fields; related data is explicit and permission-bound.
4. Debugging: inspect the value at each step, validate the serialized payload, understand failures, distinguish HTTP acceptance from final business outcome.
5. AI assists setup, deterministic PHP runs ordinary deliveries; agents can discover and validate the same schema. No mandatory per-order inference.
6. Native wp-admin experience and durable delivery reliability. These are product quality goals, not exclusive competitor features.

## Validation before commercial expansion
Benchmark WP Webhooks Pro, Webhook Actions, FlowMattic and Bit Flows against identical fixtures: normalize a phone, map nested line items, create text summary, apply conditions, preview intermediate values, diagnose malformed data, retry uncertain delivery. Record version/tier, number of actions, configuration time, errors, gaps and screenshots. Do not infer feature absence from missing documentation. WP Webhooks is the incumbent identified in earlier research; install counts are not revenue/market share. No hands-on benchmark has been completed.

## Pilot: The Marwadi Store
Document actual Pabbly steps, provider request schema, authentication, event semantics, COD/prepaid behavior, expected values and billable tasks. Use sanitized fixtures first. Establish baseline external tasks, API calls, time-to-configure, preparation errors, delivery outcomes, duplicate notifications and checkout latency. Recreate the workflow in staging; test to a controlled endpoint, then explicitly approve limited production traffic. Do not promise task savings: internal Pabbly formatting may be non-billable. Direct Chatflow is optional generic HTTP if the API contract and credentials support it. No live customer data or account was inspected for this package.

## Commercial model hypothesis
Free: usable webhook builder, core triggers and basic converters, reliable delivery, basic logs and safe retries, unlimited local execution subject to hosting/resource limits. Pro candidate: advanced collection/enrichment, profiles, more providers, templates, advanced monitoring and AI-assisted features; no final pricing or paywall decision. Do not degrade safety or existing queued work on entitlement changes. Validate willingness to pay and support cost before choosing tiers.

## Success gates
- A WordPress-only user can create a post-published integration without coding.
- A WooCommerce user can reproduce the pilot payload visually, including item mapping and normalized phone.
- Preview explains invalid references, types and missing data; no HTTP request occurs.
- A simulated destination failure is visible and classified; retry never silently duplicates an ambiguous delivery.
- An authorized agent can discover schemas and validate a draft with synthetic data without gaining live delivery permissions.
- AI-disabled installations retain all ordinary functionality; an AI-generated draft is editable and validated by the exact same engine.
