# ADR-0007: AST v1 schema interpretations

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). The delivery header rename is applied to ARCHITECTURE.md §10.
- Date: 2026-12-16

## Context

ARCHITECTURE.md §7 defines AST v1 by example and prose. Turning that into `schema/flow-definition.v1.schema.json` required choices where the text is silent. They are listed here instead of being made silently.

## Decisions

1. **The schema describes a complete (publishable) definition only.** Drafts may be incomplete (empty groups, unfinished nodes). They are never validated by this schema. Phase 3 adds a separate, looser draft check (size and safety limits only), so draft rules cannot weaken publish rules. `conditions` must be present. `null` means unconditional, and a group must have **at least one child** at every level, including filter conditions (`minItems: 1`; ARCHITECTURE.md §9, "no empty groups in saved published flows").
2. **`literal.value` is required**, so `{"kind":"literal","value":null}` (explicit null) is distinct from a node that has no value. `default_value` is required exactly when `on_missing` is `"default"`, and forbidden otherwise.
3. **`delivery.missing_value_policy` allows `error | null`.** It is the flow-wide default. `omit` (object entries only) and `default` (which needs a value) remain per-node choices.
4. **Authentication shape:** `{ "type": "none" }` or `{ "type": "bearer" | "basic" | "api_key_header", "credential": "<id or export alias>" }`. Inline secrets cannot pass the schema. The architecture names the types (Bearer, Basic, API key in a named header) but not the JSON members.
5. **ID grammar:** namespaced IDs (`wc.order.submitted`, `text.trim`) match `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`. Operator IDs are single-segment (`not_equals`). Field references also allow `item.*` and `index`. The maximum length is 100, matching `trigger_id VARCHAR(100)`.
6. **Configuration JSON is checked recursively.** Literal `value`, `default_value` and every options value use `$defs/jsonValue`. It rejects the reserved keys `__proto__`, `constructor` and `prototype` at **any depth**, allows any other key (including `""`, `"0"` and look-alikes such as `constructor_name`), and limits numbers to safe integers (ADR-0009). Legitimate nested objects and arrays are preserved.
7. **Bounds not specified in the architecture:** object keys 1–256 chars; template 4096 chars; header name 256 chars; options objects at most 32 properties; object entries and array items at most 256 each, the same as the 256-node total. These are accepted engineering defaults and may be revised after measurement.
8. **Delivery header name.** `X-Payload-Engine-Delivery-Id` in §10 was a leftover from the product's earlier name (Payload Engine). **Accepted: `X-Webhook-Craft-Delivery-Id`.** The product owner approved the change with the Phase 0 acceptance, and ARCHITECTURE.md §10 now names the new header. Phase 0 sends no headers; Phase 2 implements it.

## Structural checks (JSON Schema) versus semantic checks (PHP validator)

| Check | JSON Schema v1 (Phase 0) | Authoritative PHP validator (Phase 1) |
|---|---|---|
| Required members, node kinds, unknown members | ✅ | repeats on decode |
| ID grammar and lengths, header-name token, CR/LF in header values, HTTPS without fragment | ✅ | repeats; plus the full endpoint policy (userinfo, unsafe hosts, DNS) in Phase 2 |
| Non-empty condition groups (all levels, filters) | ✅ `minItems: 1` | repeats |
| Group nesting ≤ 5, rules ≤ 50 in total | per-group `maxItems: 50` only | ✅ total count and depth |
| Reserved keys `__proto__`/`constructor`/`prototype` | ✅ object-node keys, options keys and all nested configuration JSON | repeats |
| Configuration numbers are safe integers | ✅ value range and integer type | ✅ lexical form: rejects decoded floats (`1.0`, `1e3`), out-of-range ints and big integers (ADR-0009) |
| Duplicate keys in an object node's entries | ❌ | ✅ |
| Duplicate keys inside literal JSON text | ❌ | ❌ by `ext/json` (last wins). A strict tokenizer is a Phase 1 decision (ADR-0008). |
| Total nodes ≤ 256, depth ≤ 12, evaluation budget 5,000, list elements ≤ 500, encoded sizes | ❌ | ✅ |
| Registered trigger, transformer and operator IDs; options against each definition's schema | ❌ | ✅ |
| Reference scopes (`item.*`/`index` only inside map/filter), operator arity, transform type compatibility, `omit` only on object entries | ❌ | ✅ |
| Credential alias resolves to a vault credential | ❌ | ✅ (Phase 2) |

## Evidence (Phase 0 tests, `admin/tests/schema.test.ts`)

- Empty groups are rejected at the top level, nested and in filters; `conditions: null` is accepted.
- Reserved keys at depth are rejected in literal values, default values and options. Legitimate nested objects, numeric keys and look-alike keys are accepted.
- These tests fail against the schema as it was before the review (9 failures) and pass now.
