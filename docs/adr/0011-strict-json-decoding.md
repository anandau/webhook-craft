# ADR-0011: Strict JSON decoding

- Status: **Accepted** (product-owner decision D1, 2026-12-17, PR #11), subject to the corrections of the round-1 review and a passing re-review before merge. Supersedes the ADR-0009 note that `-0` is accepted as `0`. Implemented in `Engine\Json\StrictJsonDecoder`.
- Date: 2026-12-16
- Relates to: ADR-0008 (duplicate-key requirement), ADR-0009 (numeric contract).

## Context

The Phase 0 acceptance requires a deliberate duplicate-key policy for imported JSON, preferring rejection. `ext/json` silently keeps the last duplicate, converts numeric-string object keys to integers in associative mode, turns out-of-range integers into floats, and cannot report lexical forms such as `1.0`, `1e3` or `-0`. Browser `JSON.parse` is also last-wins.

## Decision

**Use our own small RFC 8259 recursive-descent parser in pure PHP**, with no external dependency. It produces `DataValue` trees directly.

- **Objects and lists:** `{}` and `[]` are distinct types. Object keys are kept as strings, in order, using `DataValue::object_from_entries()`.
- **Duplicate keys are rejected at any depth** (`webhook_craft_json_duplicate_key`), including duplicates that differ only by escaping (`"a"` and `"\u0061"`). This is the duplicate-key policy for all imported JSON: definitions, literal and default values, options and sample data.
- **UTF-8:** the whole input must be valid UTF-8, checked once with PCRE, which rejects overlong forms and encoded surrogates. A BOM is rejected. `\u` escapes are decoded without mbstring; surrogate pairs must be complete, and a lone surrogate is rejected.
- **Strings:** raw C0 control characters are rejected; only the eight RFC 8259 escapes and `\uXXXX` are accepted.
- **Numbers:** integers only, in canonical form. A fraction (`1.0`), exponent (`1e3`), `-0`, leading zero and `+` are rejected. Values outside the configured range (configuration: ±(2^53 − 1)) are rejected, never converted to float. **This supersedes the ADR-0009 note that a JSON `-0` token was accepted as `0`**: with our own lexer, `-0` is detectable and is rejected, so no normalization remains.
- **Resource limits** are checked before and during parsing:
  - Input bytes are checked before any parsing. For configuration this is a 1 MiB raw-input guard against whitespace padding. The §7.2 256 KiB limit is applied by the validator to the canonical compact serialization, identically for JSON input and directly constructed definitions (ADR-0012).
  - Depth semantics are shared with the serializer and `JsonLimits`: the root is depth 1, and every value, scalar or container, has the depth of its nesting level. `[1]` holds a scalar at depth 2.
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
- Performance: linear, byte-oriented (`strcspn`/`strspn` for string runs). Raw configuration input is limited to 1 MiB; the 256 KiB configuration limit applies to the canonical form (ADR-0012).
- Tests: `tests/Unit/Engine/Json/StrictJsonDecoderTest.php` covers every rejection code, boundaries and all fixtures.

## Assurance tests (checkpoint 1A review)

`tests/Unit/Engine/Json/StrictJsonDecoderDifferentialTest.php` uses ext/json as the oracle for RFC 8259 validity:

- **Generated documents.** 300 deterministic documents (fixed seed), encoded with five ext/json flag sets (escaped and raw Unicode, escaped slashes, pretty printing, HEX escapes). Every one decodes to the same value as ext/json, round-trips through the serializer, and decodes again to an equal value.
- **Mutation fuzzing.** 1,800 deterministic byte-level mutations (truncation, deletion, insertion, duplication, replacement, including NUL, 0xFF and lone UTF-8 lead bytes). Whenever ext/json rejects, the decoder rejects too. Whenever ext/json accepts, the decoder either agrees on the value or rejects with one of the documented intentional codes: fraction or exponent, `-0`, out-of-range integer, duplicate key, depth, value count or bytes. No other exception or PHP warning occurs.
- **Hand-picked cases:**
  - supplementary characters, raw and escaped;
  - escaped keys;
  - malformed surrogate pairs;
  - invalid UTF-8 (truncated, overlong, encoded surrogates, beyond U+10FFFF, lone continuation bytes, 0xFF);
  - malformed number tokens and trailing content;
  - duplicate keys spelled differently (`"é"`/`"\u00e9"`, `"😀"`/`"\ud83d\ude00"`, `"a/b"`/`"a\/b"`, `"1"`/`"\u0031"`).
- **Pathological but bounded inputs:** the deepest accepted mixed nesting and one level more, exactly 20,000 values and one more, 150,000 escapes, a 100,000-byte key, and 10,000 keys.
- **Reuse:** one decoder instance is used across every case, plus a loop that alternates each error kind with a valid document.
