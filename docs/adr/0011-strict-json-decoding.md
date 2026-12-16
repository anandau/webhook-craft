# ADR-0011: Strict JSON decoding

- Status: **Proposed** for acceptance with checkpoint 1A. Implemented in `Engine\Json\StrictJsonDecoder`.
- Date: 2026-12-16
- Relates to: ADR-0008 (duplicate-key requirement), ADR-0009 (numeric contract).

## Context

The Phase 0 acceptance requires a deliberate duplicate-key policy for imported JSON, preferring rejection. `ext/json` silently keeps the last duplicate, converts numeric-string object keys to integers in associative mode, turns out-of-range integers into floats, and cannot report lexical forms such as `1.0`, `1e3` or `-0`. Browser `JSON.parse` is also last-wins.

## Decision

**Use our own small RFC 8259 recursive-descent parser in pure PHP**, with no external dependency. It produces `DataValue` trees directly.

- **Objects and lists:** `{}` and `[]` are distinct types. Object keys are kept as strings, in order, using `DataValue::object_from_entries()`.
- **Duplicate keys are rejected at any depth** (`webhook_craft_json_duplicate_key`), including duplicates that differ only by escaping (`"a"` and `"a"`). This is the duplicate-key policy for all imported JSON: definitions, literal and default values, options and sample data.
- **UTF-8:** the whole input must be valid UTF-8, checked once with PCRE, which rejects overlong forms and encoded surrogates. A BOM is rejected. `\u` escapes are decoded without mbstring; surrogate pairs must be complete, and a lone surrogate is rejected.
- **Strings:** raw C0 control characters are rejected; only the eight RFC 8259 escapes and `\uXXXX` are accepted.
- **Numbers:** integers only, in canonical form. A fraction (`1.0`), exponent (`1e3`), `-0`, leading zero and `+` are rejected. Values outside the configured range (configuration: ±(2^53 − 1)) are rejected, never converted to float. **This supersedes the ADR-0009 note that a JSON `-0` token was accepted as `0`**: with our own lexer, `-0` is detectable and is rejected, so no normalization remains.
- **Resource limits** are checked before and during parsing:
  - Input bytes are checked before any parsing (configuration: 256 KiB, §7.2).
  - Depth (64) and the total number of values (20,000) are checked during parsing, so a hostile document fails early.
  - These are proposed engineering defaults in `FlowSchema`.
- **Errors** carry a stable code and a byte offset, never input content. Nothing is normalized or truncated.
- **Whitespace** is the four JSON whitespace characters only. Trailing content after the document is rejected.

## Alternatives considered

| Option | Why not |
|---|---|
| `json_decode()` plus a separate duplicate scanner | Two parsers can disagree; numeric keys and big integers still need special handling. |
| External library (for example a streaming JSON tokenizer) | It adds a runtime dependency, licence review and version negotiation for about 300 lines of well-tested code. No maintained library offers exactly duplicate rejection, `DataValue` output and these numeric rules. |

## Consequences

- One decoder is used for every import path. It is reusable after an error (state is reset).
- Performance: linear, byte-oriented (`strcspn`/`strspn` for string runs). The configuration limit is 256 KiB.
- Tests: `tests/Unit/Engine/Json/StrictJsonDecoderTest.php` covers every rejection code, boundaries and all fixtures.
