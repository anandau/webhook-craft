# ADR-0010: Decimals as JSON numbers in outbound payloads

- Status: **Proposed.** This is the Phase 1 evaluation that ADR-0009 requires. No AST, schema or serializer change is made in checkpoint 1A; any change waits for product-owner acceptance.
- Date: 2026-12-16
- Relates to: ADR-0008 (serializer contract), ADR-0009 (numeric precision).

## Context

Internally, decimals are canonical strings (`"849.00"`), and the 1A serializer writes them as JSON strings. Some receivers validate types and need a fractional JSON number (`"amount": 849.00`). PHP's `json_encode()` can only produce a number from a `float`, which would round, so any number output must avoid floats entirely.

## Options considered

| Option | Precision | AST impact | Assessment |
|---|---|---|---|
| A. Keep strings only; receivers that need numbers use `number.minor_units` (integer) | Exact | None | Already supported by the design. It does not help receivers that need fractional numbers. |
| B. Convert to PHP `float` and use `json_encode()` | **Lossy** (`0.1 + 0.2`, values above 2^53) | None | Rejected: violates ADR-0009. |
| C. **Typed "JSON number" output marker**: a transformer `number.to_json_number` (decimal or integer → `json_number`) whose output the serializer writes as a bare number token made of the canonical decimal text | Exact on the wire | Adds one value type, used only at the end of a transform chain | **Recommended** |
| D. Per-node option `"serialize_as": "number"` | Exact on the wire | New member on every node kind and the schema | Rejected: spreads a payload-format concern across all nodes and complicates validation |

## Proposed decision (option C)

- Add a transformer `number.to_json_number` (checkpoint 1B or Phase 4, after acceptance). Input: decimal or integer. Output: a new internal value type `json_number`, which holds the canonical decimal text.
  - It is allowed only as the last step of a chain, and only in payload positions. Conditions, templates and other transformers reject it.
- The serializer writes `json_number` as the canonical text without quotes. `"849.00"` becomes `849.00`: scale is preserved, there is no exponent, and there is no `-0` (ADR-0009 already rejects negative zero).
- The default is unchanged: decimals are JSON strings unless a flow explicitly opts in.
- JSON Schema v1 is unchanged, because transformer IDs are registry-validated. The value-type list gains `json_number` as an output-only type, which is an ADR-0008 amendment.

## Precision guarantees and receiver limitations (user-facing)

- **On the wire the digits are exact.** Webhook Craft never rounds.
- **The receiver may round.** Most JSON parsers (JavaScript, many no-code platforms) read every number as an IEEE double:
  - integers above 2^53 lose precision;
  - fractional values are approximated (`0.1` is not exactly 0.1);
  - trailing zeros (`849.00`) are usually dropped, giving `849`.
- The UI must say this next to the option. For money, string decimals or integer minor units remain the recommended forms.
- Tests (when implemented): scale preservation, large magnitudes, negative values, rejection of `-0` and exponents, and that the bytes are identical across serialize, decode and serialize again.

## Consequences

- The internal decimal-string representation (ADR-0009) is unchanged.
- One new output-only value type and one transformer, both registry-validated. There are no new node members.
