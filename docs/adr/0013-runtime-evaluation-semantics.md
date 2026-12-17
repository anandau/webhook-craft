# ADR-0013: Runtime evaluation semantics (checkpoint 1B)

- Status: **Proposed** (checkpoint 1B, issue #2). Needs product-owner acceptance.
- Date: 2026-12-17
- Relates to: ARCHITECTURE.md §7.2, §8 and §9; ADR-0009 (numeric precision); ADR-0010 (decimals as JSON numbers); ADR-0012 (validation, amendment A operand contracts).

## Context

Checkpoint 1B implements the transformer pipeline, the core transformers, template interpolation and the condition evaluator. ARCHITECTURE.md and the Phase 1 matrix fix most behaviour. Some runtime details are not stated there. This ADR records how 1B resolves them, so that reviewers can check the choices and the product owner can accept or change them. Each choice prefers an explicit error or a documented, type-strict result over a silent coercion.

## Decision

### 1. Conditions

1. **Missing operands.** The left operand is evaluated first. If it is missing, the rule is false and the right operand is not evaluated. A missing right operand also makes the rule false. This applies to every operator, including `not_equals`, `not_in` and `exists` (§9).
2. **Runtime operand checks** (ADR-0012 amendment A, the `runtime` cases):
   - a present operand whose type the operator does not accept is `webhook_craft_operand_type_mismatch` at `/left` or `/right`;
   - for `same_type` operators, two non-null operands of different types are `webhook_craft_operands_incompatible` at the rule;
   - null next to a value is a result, not an error, where the operator accepts null: `equals` is false, `not_equals` is true;
   - for `in`/`not_in`, list elements of another type are unequal, not errors.
3. **No integer–decimal coercion.** `5 gt "4.5"(decimal)` is an operand error. Authors convert explicitly (`type.decimal`).
4. **Decimals compare by exact value**, regardless of scale: `849.0` equals `849.00`. **Datetimes compare by instant**, including up to nine fractional digits, regardless of offset: `11:30+05:30` equals `06:00Z`.
5. **`contains`, `starts_with` and `ends_with` are string operators** (case-sensitive, byte-exact on valid UTF-8). List membership is `in`.
6. **`is_true` and `is_false` accept null and return false for it.** Other non-booleans are operand errors. **`is_empty` is false for null, zero and false** (§9: empty string, list or object only).
7. **Short-circuit.** `all` stops at the first false child, `any` at the first true child. Skipped children are never evaluated, so they cannot fail. Each rule consumes one operation and each group one depth level of the shared budget.
8. **Operator failures** become stable codes. An exception message is kept only when it is a `webhook_craft_*` code; otherwise the code is `webhook_craft_operator_failed`.

### 2. Templates

1. Scalars only: strings unchanged, integers in decimal, decimals with their exact digits, booleans as `true`/`false`, and **datetimes as their RFC3339 text**.
2. **Null is an error** (`webhook_craft_template_reference_null`), not an empty string. §7.2 allows scalars only and forbids implicit conversion.
   - Consequence: template tokens reference fields directly, so a template that uses a nullable field fails whenever the field is null, and node transforms run too late to help.
   - Alternative considered: treat a null token like a missing one, so the whole template is missing and the node's missing-value policy (`default`, `null`, `omit`) decides. This gives authors a fallback without writing an empty string silently. It is not chosen by default because it equates null with missing, which ADR-0008 keeps distinct.
3. **A missing reference makes the whole template missing**, so the node's missing-value policy applies (§7.2: never leave unresolved token text). Later tokens are not resolved.
4. Objects, lists and `json_number` are `webhook_craft_template_reference_not_scalar`. Results are bounded by the 512 KiB body limit (`webhook_craft_value_too_large`).

### 3. Transform pipeline

1. **Missing input** skips every step that does not accept missing, so it reaches the end of the chain, where the node's policy applies, or a step such as `text.default`. This matches the static rule in the validator (PR #14).
2. **Inputs** are checked against `accepted_types`; null is a type error unless accepted. **Outputs** are checked against `output_types`. Missing is a valid output only for transformers that declare **`returns_missing`** (added to `TransformerDefinition` in PR #14; `collection.first` and `collection.last`).
3. **Options are validated again at execution**: the option schema, then `validate_options()`.
4. Errors are stable codes at `<node>/transforms/<index>`. Transformers throw `Domain\Transform\TransformException` with a code. Other exceptions keep their message only when it is a `webhook_craft_*` code; anything else becomes `webhook_craft_transform_failed`.
5. Text-producing steps are bounded by the 512 KiB body limit, checked before large results are built.

### 4. Transformer details not stated in the matrix

1. `text.upper` and `text.lower` use a **generated, locale-independent full case table** (`Engine\Transform\Unicode\CaseMap`, generated by `tools/generate-case-map.mjs` from Node.js ICU, Unicode version recorded in the file). Full mappings can change the length (`ß` → `SS`). Final sigma and the Turkish, Azeri and Lithuanian rules are not applied. No mbstring or intl is needed (ADR-0001).
2. `text.trim` removes the Unicode White_Space characters. Zero-width characters (U+200B) are kept.
3. `text.truncate` counts code points, not grapheme clusters. The suffix must be shorter than `max_characters`.
4. `value.map` matches type-strictly (`1` is not `"1"`). Configuration JSON has no decimals or datetimes, so such inputs only reach `unmatched`. A duplicate `from` is `webhook_craft_duplicate_mapping`.
5. `type.integer` rejects any decimal with a fractional part, including `4.0`, consistent with the matrix's `"4.0"` → error.
6. **`collection.join` also accepts datetime elements**, written as their RFC3339 text, consistent with templates and `type.string`. The matrix lists string, integer, decimal and boolean.
7. `text.replace` and `text.truncate` bound their option strings (1,000 and 100 code points).

### 5. `json_number` (ADR-0010 implementation)

1. `ValueType::JSON_NUMBER` (`json_number`) is an output-only type. `ValueType::data_types()` lists every other type.
2. Field types, list element types, transformer inputs and operator operands reject it when a definition is created (`webhook_craft_json_number_output_only`). Only transformer outputs may declare it.
3. `DataValue::json_number()` accepts canonical decimal or integer text and rejects negative zero.
4. Only the payload serializer writes it, as the exact digits without quotes. The configuration serializer rejects it (`webhook_craft_json_number_not_allowed`), and the configuration decoder never produces it.
5. The validator rejects it in condition operands and query parameter values (`webhook_craft_json_number_not_allowed`). No transformer accepts it, so it can only be the last step, and templates cannot reference node outputs.

## Consequences

- Behaviour that ARCHITECTURE.md leaves open is explicit and tested. Changing any item later is a behaviour change for saved flows and needs a new ADR.
- Authors must convert explicitly in a few places where a looser engine would coerce: integer–decimal comparisons, null in templates, and decimal-to-integer with a zero fraction.
- The case table must be regenerated deliberately when the Unicode version should change; the version is part of the file.
