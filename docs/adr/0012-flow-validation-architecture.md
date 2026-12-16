# ADR-0012: Flow validation architecture

- Status: **Proposed.** The independent 1A review recommends acceptance once its findings are addressed (amendments below). Implemented in `Engine\Validation\FlowValidator`.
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

## Amendments from the checkpoint 1A review (Proposed)

### A. Operator operand contracts (finding 1)

- `OperatorDefinition` declares:
  - `left_types`;
  - `right_types` (empty for unary operators);
  - an `OperandRelation`:
    - `none`: unary (`exists`, `is_null`, `is_empty`, `is_true`, `is_false`);
    - `same_type`: both operands must be able to share a type (`equals`, `gt`, `starts_with`, …);
    - `element_of`: the right operand is a list, and the left operand must be able to share a type with its elements (`in`, `not_in`);
    - `independent`: each side is checked against its own types only.
- Inconsistent contracts are rejected when the definition is created (`webhook_craft_invalid_operand_contract`).
- Static classification uses `TypeCompatibility`, which is `always`, `runtime` or `never`. **Only `never` is a validation error**:
  - `webhook_craft_operand_type_mismatch` at `/left` or `/right`;
  - `webhook_craft_operands_incompatible` at the rule.
- `runtime` covers cases where the evaluator (1B) must check the actual value and fail with a stable code instead of coercing: nullable fields, polymorphic transform outputs, lists with unknown elements, and empty literal lists.
- Element types come from three sources: typed list fields (`item_type` or item schema), literal lists (the union of their item types), and map outputs (the body's type).

### B. Bare `item` for scalar collections (finding 2)

- `item` is the current element; `item.<field>` is a declared field of an object element; `index` is the zero-based position.
- All three are invalid outside map/filter (`webhook_craft_reference_out_of_scope`) and always refer to the innermost map/filter. Root fields stay accessible.
- `FieldDefinition` gains an optional `item_type` for lists. An item schema implies `object`. There is no new catalog abstraction.
- Elements must match the declared type exactly. Null elements are not part of the v1 contract.
- A list without a declaration has **unknown** elements:
  - a bare `item` over it is rejected (`webhook_craft_item_type_unknown`);
  - `item.<field>` needs an item schema (`webhook_craft_item_schema_unknown`);
  - over a scalar list, `item.<field>` is `webhook_craft_item_not_object`.
- At runtime a mismatching element is `webhook_craft_item_type_mismatch`. Nothing is coerced.
- Templates accept a bare `item` when its type can be scalar.

### C. Consistent resource limits (finding 3)

- **Depth:**
  - The root is depth 1, and every value, scalar or container, has the depth of its nesting level. This is identical in the decoder, the serializer and `JsonLimits`.
  - Values are counted in document pre-order in both entry points.
- **One set of value rules:** `JsonLimits` applies the decoder's value rules to directly constructed definitions with the same codes:
  - depth 64 (`webhook_craft_json_too_deep`) and 20,000 values (`webhook_craft_json_too_many_values`);
  - safe-integer range (`webhook_craft_json_number_out_of_range`);
  - JSON-only value types (`webhook_craft_invalid_json_value` for decimal, datetime or missing).
- **Size:** the §7.2 256 KiB limit applies to the **canonical compact serialization** for both entry points (`webhook_craft_config_too_large`). Whitespace in JSON text does not count. Raw input above the 1 MiB guard is rejected before parsing with the same code. *Interpretation of §7.2, proposed:* the architecture states the size, not the encoding; measuring the canonical form makes the limit independent of formatting.
- **Allocation:** the serializer checks the unescaped length before escaping, so oversized text is rejected before any copy is made.
- **URL and header byte limits:** the URL (2,048) and header values (2,048) are limited in **bytes** (`FlowSchema::MAX_URL_BYTES`, `MAX_HEADER_BYTES`). This is stricter than the schema's character count for non-ASCII text.

### D. Provider boundary, memo and sensitivity (finding 4)

- `supports()` and `resolve()` run inside a `Throwable` boundary. Any failure, including `TypeError` and `Error`, becomes `webhook_craft_provider_failed`.
- The provider exception is **discarded**: no message, no chained previous exception. Evaluation exceptions no longer accept a cause.
- The memo is private to the resolver: a `WeakMap` keyed by the per-event `ResolutionContext`, which now exposes only the event. Providers therefore cannot read or seed cached values.
- Every read, fresh or memoized, is re-checked against the declared type and nullability. Trigger availability is checked on every read. `supports()` is cached per provider per event. Failures are never memoized.
- **Sensitivity:**
  - an element inherits the source collection's sensitivity;
  - `item.<field>` takes the higher of the source's and the field's;
  - `index` is structural and standard.
  - The evaluation context keeps the maximum seen. In 1B/1C, derived values carry the maximum sensitivity of their inputs, and sensitivity never decreases within an evaluation.

### E. Option schema declarations (finding 5)

- `OptionSchema::assert_supported()` rejects:
  - `null` keyword values and mistyped keyword values;
  - negative counts, and minimums above maximums;
  - list-shaped schema nodes and properties;
  - invalid nested schemas;
  - `required` that is not a unique list of declared names;
  - duplicate enum entries, and enum entries that violate the rest of their node;
  - defaults that fail their own node.
- Deliberate differences from JSON Schema are listed in the class documentation:
  - closed objects by default;
  - single `type` names, and `integer` as the only numeric type;
  - type-specific keywords only with their type;
  - type-strict enums;
  - code-point string lengths.

### F. Review recommendation

The review recommends accepting this validation architecture with amendments A–E, bare `item` support, innermost-scope semantics, and the resource limits as provisional defaults. The status stays Proposed until the product owner accepts it.
