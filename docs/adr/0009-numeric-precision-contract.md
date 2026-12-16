# ADR-0009: Numeric precision contract

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). Phase 0 implements the value-level and schema-level parts. Accepted with a clarification on decimal serialization (below).
- Date: 2026-12-16
- Origin: Phase 0 review finding 4.

## Context

Numbers cross three runtimes: PHP (64-bit `int`, IEEE `float`), JavaScript (IEEE double only, exact integers up to ±(2^53 − 1)) and JSON (unbounded decimal text). ARCHITECTURE.md §2 forbids floating point for money and requires decimal strings. §7.1 already shows the pattern this ADR generalises: `order.total` is a decimal string, and a decimal comparison uses a string literal plus `type.decimal`. Nothing may be silently rounded, truncated or cast.

## Decision

### Runtime values (`DataValue`, PHP)

| Kind | Representation | Rules |
|---|---|---|
| Integer | PHP `int`, full platform range (`PHP_INT_MIN`…`PHP_INT_MAX`) | `DataValue::integer(int)`. Strings are parsed only by `integer_from_string()`, which accepts canonical text (`-?(0\|[1-9][0-9]*)`, not `-0`) and rejects overflow with `webhook_craft_integer_overflow` instead of saturating. |
| Decimal | Canonical decimal string, scale preserved (`"849.00"`) | No leading zeros, no `+`, no exponent, no whitespace. **Negative zero at any scale (`-0`, `-0.0`, `-0.00`) is rejected**, not normalized. Arithmetic (Phase 1) must produce positive zero with an explicit scale. |
| Float | **Not a value type** | No `DataValue` holds a PHP float. Fractional numbers are decimals. |

- **Large identifiers.** Identifiers that may exceed `PHP_INT_MAX` (for example a `BIGINT UNSIGNED` above 2^63 − 1, or external IDs) must be catalogued as **string** fields, like `order.number` today. WordPress and WooCommerce IDs fit in a 64-bit PHP int. 32-bit PHP builds are not tested; `integer_from_string()` still rejects overflow correctly on them.
- **Outbound payloads** (Phase 1/2 serializer) emit integers as exact JSON integers, at any magnitude within PHP's range, and decimals as JSON strings. Receivers that need a JSON number for money use explicit transforms (`number.minor_units`, a documented string-to-number policy), never an implicit cast.
- **Browser-facing responses** (REST previews, the admin UI and AI DTOs, from Phase 3 on) must not send an integer outside the JavaScript safe range as a JSON number. It is sent as a string with its type label. JavaScript must not round it.

### Configuration JSON (AST v1: literal values, default values, options)

- JSON numbers must be **integers within ±9,007,199,254,740,991** (`Number.MAX_SAFE_INTEGER`). This keeps import, export and admin round-trips lossless in JavaScript, and `json_decode` yields a PHP `int` for every allowed value.
- **Fractional numbers are not allowed** in configuration. Write them as strings and convert explicitly (`"500.00"` plus `type.decimal`).
- Values outside the safe range are strings.
- The schema enforces this with `"type": [... "integer" ...]` and `minimum`/`maximum` (mirrored in `FlowSchema::MIN/MAX_SAFE_JSON_INTEGER` and checked by a test). Existing integer members (`timeout_seconds`, `max_attempts`) are already small integers.

### Lexical edge cases (authoritative PHP validator, Phase 1)

JSON Schema validates the parsed value, not the text. Ajv cannot tell `1` from `1.0` or `1e0`, and `-0` from `0`. The PHP validator is authoritative and must:

- decode **without** `JSON_BIGINT_AS_STRING`, so an out-of-range integer token becomes a `float` instead of a string indistinguishable from a JSON string, and then reject any decoded `float` (which covers `1.0`, `1e3` and integers beyond PHP's range);
- reject decoded integers outside ±9,007,199,254,740,991 in configuration;
- treat a JSON `-0` token as integer `0`. Both PHP and JavaScript parse it as zero, and no supported value depends on the sign. This is the one accepted parser normalization and is documented here instead of being silent.

### Import and export

Export writes exactly what was stored: integers as integers within the safe range, and decimals and large identifiers as strings. Import validates against the schema and then the PHP validator. A definition that uses a fractional or out-of-range JSON number is rejected with a clear error. It is never rounded. Round-trip tests are a Phase 3 gate.

## Implications

- This is a **restriction, not an AST redesign**. Every architecture example already complies. The cost is that authors write `"0.5"` plus `type.decimal` instead of `0.5`, which the architecture already requires for money.
- The internal decimal-string representation is accepted. It does not decide how decimals appear in *outbound payloads*; see the Phase 1 requirement below.

## Phase 1 requirement: decimals as JSON numbers

Clarification recorded at acceptance. External APIs may require fractional numeric payloads (`"amount": 849.00`) rather than strings. Phase 1 must evaluate **explicit, precision-safe serialization of decimal values as JSON numbers**, without changing the internal representation:

- The mechanism must be explicit per value, for example a node option or a dedicated transform. The default stays a JSON string.
- The serializer writes the canonical decimal text directly as a JSON number token (`849.00` from `"849.00"`), with no PHP `float`, so no rounding. The scale is kept or set explicitly by a preceding `number.round`. Note that `json_encode()` cannot do this, because it would go through a float.
- The design must document receiver-side precision (JavaScript and most JSON parsers read numbers as IEEE doubles), the round-trip expectations, and the tests: scale preservation, large magnitudes, negative values, no `-0`, and no exponent notation.
- Configuration JSON stays integer-only (this ADR). The requirement concerns compiled payload output only.

## Evidence (Phase 0 tests)

- PHP `DataValueTest`: full-range integers, `integer_from_string` boundaries and overflow, negative-zero decimals, and no floats in decoded JSON.
- JS `schema.test.ts`: `±Number.MAX_SAFE_INTEGER` accepted, ±1 beyond rejected at any depth, fractions rejected in literals and options, decimal strings and large IDs accepted as strings, and the schema constants matching `FlowSchema`.
