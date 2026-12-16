# ADR-0007: AST v1 schema interpretations

- Status: Proposed. Needs product-owner review before Phase 1 depends on it.
- Date: 2026-12-16

## Context

ARCHITECTURE.md §7 defines AST v1 by example and prose. Turning that into `schema/flow-definition.v1.schema.json` required choices where the text is silent. They are listed here instead of being made silently.

## Decisions

1. **The schema describes a complete (publishable) definition.** Drafts may be incomplete. They are checked against size and safety limits only, starting in Phase 3. `conditions` must be present and may be `null`, meaning unconditional.
2. **`literal.value` is required**, so `{"kind":"literal","value":null}` (explicit null) is distinct from a node that has no value. `default_value` is required exactly when `on_missing` is `"default"`, and forbidden otherwise.
3. **`delivery.missing_value_policy` allows `error | null`.** It is the flow-wide default. `omit` (object entries only) and `default` (which needs a value) remain per-node choices.
4. **Authentication shape:** `{ "type": "none" }` or `{ "type": "bearer" | "basic" | "api_key_header", "credential": "<id or export alias>" }`. Inline secrets cannot pass the schema. The architecture names the types (Bearer, Basic, API key in a named header) but not the JSON members.
5. **ID grammar:** namespaced IDs (`wc.order.submitted`, `text.trim`) match `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`. Operator IDs are single-segment (`not_equals`). Field references also allow `item.*` and `index`. The maximum length is 100, matching `trigger_id VARCHAR(100)`.
6. **Bounds not specified in the architecture:** object keys 1–256 chars; template 4096 chars; header name 256 chars; options objects at most 32 properties; object entries and array items at most 256 each, the same as the 256-node total. These are proposed defaults.
7. **Checks left to the authoritative PHP validator (Phase 1)** because JSON Schema cannot express them: duplicate object keys, total node count (256), depth (12), the evaluation budget (5,000), registered-ID existence, scopes (`item`/`index` only inside map/filter), operator arity, type compatibility of transform chains, `omit` only on object entries, encoded size limits, and endpoint policy beyond `https://` with no fragment.
8. **`X-Payload-Engine-Delivery-Id`** in §10 looks like a leftover from the product's earlier name. The proposal is `X-Webhook-Craft-Delivery-Id`. Phase 0 sends no headers; this is to be decided before Phase 2.
