# ADR-0012: Flow validation architecture

- Status: **Proposed** for acceptance with checkpoint 1A. Implemented in `Engine\Validation\FlowValidator`.
- Date: 2026-12-16
- Relates to: ADR-0007 (structural and semantic split), ADR-0008, ADR-0009, ADR-0011.

## Context

ARCHITECTURE.md §7 requires that publishing validates the entire definition against the current registry and a strict structural schema, on the server. JSON Schema covers structure only (ADR-0007 table). The PHP validator must be authoritative and must never silently accept something it does not support.

## Decision

1. **One PHP validator applies every rule of `flow-definition.v1.schema.json` plus all semantic rules**, against a frozen `EngineCatalog` (triggers, providers and fields, transformers, operators). It does not depend on a JSON Schema library. `CoreBoundaryTest` checks that the shared limits in the schema match `FlowSchema`.
2. **Input:** JSON text goes through the strict decoder (ADR-0011) first. A decoded `DataValue` is also accepted, and its serialized size is checked against the 256 KiB configuration limit.
3. **Errors:**
   - Each error is a stable code plus an RFC 6901 JSON Pointer. Decoding errors carry a byte offset instead.
   - Errors never contain values; pointers contain only structural keys.
   - Errors come in deterministic traversal order. At most 50 are returned, followed by `webhook_craft_too_many_errors`.
4. **Option schemas** use a closed subset of JSON Schema (`Domain\Registry\OptionSchema`):
   - Supported keywords: `type`, `properties`, `required`, `additionalProperties` (boolean), `enum`, `minLength`/`maxLength`, `minimum`/`maximum`, `items`/`minItems`/`maxItems`, plus annotations.
   - Objects are closed by default.
   - Definitions using anything else are rejected when created (`webhook_craft_unsupported_option_schema`).
   - Option keys must be simple IDs and are checked recursively as configuration JSON.
   - After the schema passes, the transformer's own `validate_options()` runs. A thrown `webhook_craft_*` code is reported; any other message is replaced by `webhook_craft_invalid_transform_options`, so it cannot leak.
   - The same checks run again at execution time (1B).
5. **Static types:**
   - Every node gets an inferred set of possible value types:
     - field: its declared type, plus `null` if nullable;
     - literal: its own type;
     - template: string;
     - object: object;
     - array, map and filter: list;
     - transforms: the transformer's output types;
     - `default` policy: adds the default value's type;
     - `null` policy: adds null.
   - **Transform compatibility:** a step is accepted when at least one possible non-null input type is accepted (or when the input is only null and null is accepted). Remaining cases are runtime type errors with stable codes in 1B, never coercions.
   - Operator left operands are checked the same way against `operand_types`.
   - The item schema of a list field flows into map/filter scopes. It is dropped by any transform, so `item.*` after a transformed source is rejected (`webhook_craft_item_schema_unknown`).
6. **References:**
   - Root references must be registered fields whose provider is in the trigger's provider list.
   - `item.<field>` must be declared in the innermost element schema; `item.*` and `index` are only valid inside map/filter.
   - A bare `item` and deeper item paths are not supported.
   - The same rules apply to template tokens. Template tokens must resolve to a type that may be scalar.
7. **Template grammar (v1):**
   - `{{` reference `}}`, with no whitespace, expressions or filters.
   - `\{{` is a literal `{{`; any other backslash is literal.
   - An unclosed `{{` is an error.
   - Interpolation (1B) never re-parses resolved values.
8. **Limits** (all §7.2): 256 nodes in total (payload, condition operands and query values); node depth 12; 12 transforms per node; 256 object entries or array items per node; group nesting 5; 50 children per group; 50 rules per flow; 64 headers and 64 query parameters; 32 options; 4,096-character templates; 256-character keys. Lengths count Unicode code points, matching JSON Schema.
9. **Missing-value policy:** `omit` is only valid on object-entry values. `default` requires `default_value`, and `default_value` requires `default`. The flow-wide policy is `error` or `null`.
10. **Conditions:**
    - Empty groups are rejected at every level, including filter conditions; `conditions: null` means unconditional.
    - Map and filter nodes are not allowed inside rule operands (§9).
    - Operator arity is checked against `requires_right`.
11. **Drafts** are not validated by this validator. Phase 3 adds a separate, looser draft check (limits and safety only), so draft rules cannot weaken publish rules.

## Consequences

- Unknown IDs are always errors. A flow can only use registered capabilities. In 1A no transformer or operator is implemented yet, so a real catalog would reject every flow that uses them. This is intended: nothing half-supported passes.
- New transformers in 1B must declare an `OptionSchema`-subset options schema, accurate `accepted_types` and `output_types`, and `validate_options()` for cross-field rules. The validator needs no change.
- Endpoint policy beyond `https://` without a fragment (userinfo, unsafe hosts, DNS) remains Phase 2.
