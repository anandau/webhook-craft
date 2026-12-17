# Phase 1 plan: core transformation engine

Issue: #2. Authorized 2026-12-16, starting with checkpoint 1A only. The checkpoint plan was confirmed by product-owner decision D2 (2026-12-17); 1B and 1C each still need a separate start approval. Checkpoint 1A is complete (PR #11, PR #14). **Checkpoint 1B was authorized on 2026-12-17** and merged through PR #16. **Checkpoint 1C was authorized on 2026-12-17**; its runtime semantics and trace are in ADR-0014 (decisions D7 and D8). `phone.normalize` moved from 1B to Phase 4 (product-owner decision, 2026-12-17; see *Runtime dependencies* below). Each checkpoint is a separately reviewed pull request on `feature/phase-1-core-engine`. Work stops at the end of each checkpoint until review.

Normative sources: ARCHITECTURE.md §5–§9, §16 A, §17.1 and accepted ADR-0001 to ADR-0009. Everything in Phase 1 is pure PHP under `src/Domain` and `src/Engine`. It has no WordPress or WooCommerce calls, no database, no network, no filesystem access and no global state. The boundary test enforces this.

## Checkpoints

| Checkpoint | Scope | Depends on | Out of scope |
|---|---|---|---|
| **1A** Data and validation foundation | `DataProviderInterface`, `ResolutionContext`, field references and scopes (root, `item.*`, `index`), registered field resolution with type checks, memoization and sensitivity; strict JSON decoder; typed JSON serializer; option-schema subset; template **syntax** parser; authoritative flow validator (structural and semantic); evaluation context (frozen clock, locale, timezone, budget, error paths, sensitivity, trace hook); ADR-0010 to ADR-0012 | Phase 0 contracts | Transformer implementations, condition evaluation, template interpolation, payload compilation |
| **1B** Transformers, templates and conditions | Initial transformer set (table below) with option schemas, examples and tests; transformer execution pipeline (`transforms` chains, `accepts_missing`, runtime type checks); template interpolation; condition operators and evaluator (short-circuit, missing semantics, decimal comparison) | 1A validator, resolver, evaluation context | Node compilation, map/filter, traces; `phone.normalize` and its dependency ADR (Phase 4) |
| **1C** Payload compilation and fixtures | Node compiler (literal, field, template, object, array, map, filter), missing-value policies (`error`, `null`, `omit`, `default`), collection iteration under the shared budget, transformation trace with redacted values, end-to-end fixture: `order-pilot.v1.json` + `order-1042.synthetic.json` → exactly `order-pilot.payload.json` and the expected trace | 1A, 1B | Real WordPress/WooCommerce providers, persistence, transport, REST, UI |

### Acceptance criteria

**1A**
- The strict decoder keeps objects and lists distinct, keeps numeric-string keys, and rejects duplicate keys at any depth, invalid UTF-8, malformed JSON, fractional, exponent, `-0` and out-of-range numbers, excess depth, values and bytes. Errors carry stable codes and byte offsets, never content.
- The serializer keeps `{}`/`[]`, entry order, numeric-string keys, exact integers and decimal strings; it escapes strings correctly, rejects the missing sentinel and invalid UTF-8, and enforces depth and byte limits. A decode–serialize round trip of every fixture is lossless.
- The resolver resolves registered root fields, `item.<field>` and `index` only in item scope, returns the missing sentinel for absent values, rejects provider type and nullability violations and unavailable providers, memoizes per event and carries sensitivity.
- The validator rejects everything the v1 schema rejects, plus unknown triggers, transformers and operators; options failing their schema; transform type incompatibility; duplicate and reserved keys; unknown, unavailable or out-of-scope references; malformed templates; limit violations (nodes, depth, transforms, condition nesting and rules, configuration bytes); `omit` outside object entries. It returns ordered, stable, path-addressed errors without values, and accepts the canonical pilot flow against a synthetic catalog.
- The evaluation context gives one frozen instant per evaluation, locale and timezone, a shared operation, depth and collection budget, JSON-pointer error paths, the highest sensitivity seen, and an optional bounded trace.
- PHPCS/WPCS, PHPStan level 8, PHPUnit, JS checks and the full CI matrix pass. Phase 0 tests are preserved.

**1B**
- Every initial transformer meets its row in the matrix below, including Unicode, invalid input, overflow and missing/null cases. Options are validated at publish (validator) and at execution.
- Conditions follow §9: type-strict, short-circuit, missing makes every comparison (including `not_equals`) false, `exists` is false only for missing, `is_empty` only for empty string, list or object, decimal comparison exact, invalid operands are errors.
- Template interpolation follows the 1A grammar: scalars only, booleans as `true`/`false`, decimals as text, objects and lists rejected, no unresolved token text.

**1C**
- The pilot fixture compiles to `order-pilot.payload.json` byte-for-byte after canonical serialization, with the expected redacted trace.
  - The pilot flow and its expected output are unchanged, including the `phone.normalize` step and `"+919876543210"`. Because the real transformer ships in Phase 4, 1C registers a **test-only fixture double** under that ID. It lives in `tests/Support/`, never in `src/`, and it is never registered by the plugin. It returns the one expected value for the one synthetic input (`"9876543210"` with `IN`/`E164`) and fails the test for any other input, so it doesn't normalize anything. Every other step of the fixture runs on the real 1B transformers.
  - **Phase 4 gate:** the same fixture, with the same expected bytes and trace, must pass with the real `phone.normalize`, and the double is then removed. The fixture is never edited to drop the phone step.
- Missing-value policies behave per node and per flow default; `omit` only removes object entries; array indexes never shift.
- Map/filter respect the 500-element limit and the shared 5,000-operation budget; nested iteration shares the budget; output is deterministic for frozen inputs and context.

## Cross-checkpoint decisions (1A)

- ADR-0010: decimals as JSON numbers in outbound payloads (proposed design; no AST change in 1A).
- ADR-0011: strict JSON decoding, own bounded parser, duplicate-key rejection.
- ADR-0012: flow validation architecture, option-schema subset, static type compatibility, reference scopes, template grammar.

## Transformer catalog matrix (ARCHITECTURE.md §8)

General rules for every transformer: deterministic for the same input, options and evaluation context; no filesystem, database, network or global state; errors are stable codes naming the node path and transform index, never values. **Missing input:** unless `accepts_missing` is listed, a missing input is not passed to the transformer and the node's missing-value policy applies. **Null input:** unless `null` is an accepted type, null is a type error (`webhook_craft_transform_type_mismatch`), never coerced.

### Initial Phase 1 set (checkpoint 1B)

| ID | Input → output | Options (default) | Missing / null | Errors | Example |
|---|---|---|---|---|---|
| `text.trim` | string → string | none | missing: policy; null: type error | — | `"  ramesh sharma "` → `"ramesh sharma"` (Unicode whitespace) |
| `text.upper` / `text.lower` | string → string | none | as above | — | `"Jodhpur"` → `"JODHPUR"`; locale-independent Unicode case mapping, documented limitations (no Turkish dotted I) |
| `text.replace` | string → string | `search` (required, non-empty string), `replace` (string, required) | as above | `webhook_craft_invalid_transform_options` | `"A-B"`, `-`→`/` → `"A/B"`; literal, all occurrences, no regex |
| `text.truncate` | string → string | `max_characters` (integer 1–10,000, required), `suffix` (string, `""`) | as above | options | `"Ker Sangri Pickle"`, 10, `"…"` → `"Ker Sangr…"`; counts code points, suffix included in the limit |
| `text.default` | any, missing → same type or option type | `value` (any JSON, required), `when_empty_string` (boolean, `false`) | **accepts missing**; replaces missing and null; `""` only when `when_empty_string`; never `false` or `0` | options | missing → `"Customer"` |
| `value.map` | scalar → scalar | `pairs` (list of `{from, to}`, typed, unique `from`, ≤ 100), `unmatched` (`error`\|`keep`\|`null`, `error`) | null may be a `from` value | `webhook_craft_value_not_mapped` | `"cod"` → `"Cash"` |
| `type.string` | string, integer, decimal, boolean, datetime → string | none | null: type error | — | `2` → `"2"`; `true` → `"true"`; `"849.00"` (decimal) → `"849.00"` |
| `type.integer` | string, integer, decimal → integer | none | null: type error | `webhook_craft_invalid_integer`, `webhook_craft_integer_overflow` | `"42"` → `42`; `"4.0"` → error (no truncation) |
| `type.decimal` | string, integer, decimal → decimal | none | null: type error | `webhook_craft_invalid_decimal` | `"500.00"` → `500.00` (decimal) |
| `type.boolean` | string, boolean → boolean | none | null: type error | `webhook_craft_invalid_boolean` | `"true"`/`"false"` only; no PHP truthiness |
| `number.round` | decimal, integer → decimal | `scale` (integer 0–10, required), `mode` (`half_up`\|`half_even`\|`down`\|`up`, `half_up`) | null: type error | options | `849.005`, 2 → `849.01`; exact string arithmetic |
| `collection.join` | list of string, integer, decimal, boolean → string | `separator` (string, `""`) | null items: error | `webhook_craft_collection_item_not_scalar` | `["A","B"]`, `"\n"` → `"A\nB"`; nested lists or objects rejected |
| `collection.count` | list → integer | none | — | — | `[a,b,c]` → `3` (elements, not quantity sum) |
| `collection.first` / `collection.last` | list → any | none | empty list → **missing** | — | `[]` → missing |
| `number.to_json_number` | decimal, integer → `json_number` (output-only) | none | missing: policy; null: type error | allowed only as the last step of a payload node; rejected in conditions, templates and before other transformers | `849.00` (decimal) → the JSON number token `849.00`; exact digits, never a PHP float (ADR-0010, subject to acceptance) |

### Remaining MVP converters (Phase 4, with the WooCommerce pilot and full catalog)

| ID | Input → output | Key options | Notes |
|---|---|---|---|
| `phone.normalize` | string → string | `region` (ISO 3166-1 alpha-2, required for national numbers), `format` (`E164`\|`digits`, `E164`) | Moved from 1B (product-owner decision, 2026-12-17). `"9876543210"`, `IN` → `"+919876543210"`; null: type error; errors `webhook_craft_invalid_phone`, `webhook_craft_invalid_region`. Needs a maintained libphonenumber port, which is a runtime dependency: it requires a dependency ADR and explicit product-owner approval first (see *Runtime dependencies*). No interim or partial normalizer is built. |
| `text.title` | string → string | none | Locale-sensitive casing; documented limitations |
| `text.strip_html` | string → string | none | Plain text; documented entity decoding |
| `text.split` | string → list of string | `delimiter` (non-empty), bounded output | Output ≤ 500 elements |
| `number.multiply`, `number.divide` | decimal/integer → decimal | `operand`, `scale`, `mode` | Exact; division by zero rejected |
| `number.minor_units` | decimal → integer | `currency` or `scale` | Overflow and scale mismatch rejected |
| `number.format` | decimal/integer → string | `decimals`, separators | Presentation only |
| `currency.format` | decimal → string | currency code, locale | No FX; JPY and three-decimal currencies tested |
| `date.format` | datetime → string | format, IANA timezone | Invalid values rejected |
| `date.timestamp` | datetime → integer | none | Seconds |
| `date.add` | datetime → datetime | bounded duration, timezone | DST tests |
| `collection.sum` | list of decimal/integer → decimal | none | Exact |
| `collection.unique` | list → list | none | Strict typed equality, stable order |
| `json.stringify` | any serializable → string | none | Uses the 1A serializer and its limits |
| `url.encode` | string → string | none | RFC 3986 |

All transformers are deterministic. Dynamic option references (`{"kind":"field",…}` in options) are **not** shipped in Phase 1: options are literal only, as §8 allows.

## Decisions from the checkpoint 1A review (Proposed until product-owner acceptance)

1. **Bare `item` is supported** for collections with a declared element type (ADR-0012 amendment B). `item`, `item.<field>` and `index` are only valid inside map/filter and refer to the innermost scope; root fields stay accessible. Lists without a declared element type reject a bare `item`.
2. **Innermost scope semantics are kept.** Outer elements are not addressable inside a nested map/filter.
3. **Operators declare both operands** (left types, right types, relation). Statically impossible combinations are publish errors; nullable or polymorphic combinations are checked at runtime by the 1B evaluator (ADR-0012 amendment A).
4. **`number.to_json_number` moves to checkpoint 1B** (ADR-0010), in the table above. Outbound payloads may then contain fractional number tokens; configuration JSON keeps rejecting them. Outbound payloads are never round-tripped through the configuration decoder.
5. **Resource limits stay provisional defaults** (`FlowSchema`). The 256 KiB configuration limit applies to the canonical serialization, with a 1 MiB raw-input guard (ADR-0012 amendment C).

## Runtime dependencies (product-owner decision, 2026-12-17)

- Webhook Craft stays lightweight: native PHP and WordPress APIs are preferred, and the core stays pure PHP.
- **Every runtime dependency needs explicit product-owner approval first.** A recommendation must evaluate alternatives, package size, transitive dependencies, licensing and maintenance.
- Complex validation or security-sensitive functionality is not reinvented just to avoid a dependency, and no temporary or incomplete substitute is shipped.
- Applied to `phone.normalize`: deferred from 1B to Phase 4. The candidate evaluated in 1B was `giggsey/libphonenumber-for-php-lite` 9.0.45 (Apache-2.0, PHP ^8.1, requires `symfony/polyfill-mbstring`; it would need namespace prefixing in the release build). The dependency ADR is written in Phase 4.
- Checkpoint 1B adds no runtime dependency. `text.upper` and `text.lower` use a generated, locale-independent Unicode case table instead of `mbstring` (ADR-0001: no runtime mbstring).

## Open questions for review

1. ~~The `phone.normalize` dependency choice and its licence.~~ Deferred to Phase 4 (see above).
2. Whether null elements in typed lists are needed. They are not part of the v1 contract; a list whose elements can be null would need an explicit declaration.
