# ADR-0008: Typed value representation (objects and datetimes)

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). Implemented in Phase 0 `DataValue`. Accepted with a Phase 1 requirement for the duplicate-key policy (below).
- Date: 2026-12-16
- Origin: Phase 0 review findings 1 (typed object representation) and 2 (strict datetime validation).

## Context

ARCHITECTURE.md §5 requires typed values that keep null, missing, false, zero and empty values distinct and keep objects distinct from lists. It also requires RFC3339 for exchanged timestamps (§2).

The first Phase 0 `DataValue` stored objects as a PHP associative array and rejected integer keys. PHP converts canonical numeric-string keys (`"0"`, `"1042"`, `"-5"`) into integers, so valid JSON objects such as `{"1042": …}` could not be represented. Its datetime check was a pattern only, so `2026-02-30T10:00:00Z` and `2026-99-99T25:70:00Z` were accepted.

## Decision: objects

1. **Storage.** An object value holds an ordered list of `[string key, DataValue value]` entries, never a PHP map. Keys inside list entries are never converted by PHP. They stay strings, keep insertion order and can be any string, including `""`, `"0"`, `"1042"` and `"01"`.
2. **Factories.**
   - `DataValue::object_from_entries(list<[string, DataValue]>)` is the lossless form, for decoders. It rejects non-string keys, malformed entries and **duplicate keys**.
   - `DataValue::object_of(array)` is a convenience for code-built maps. Integer keys are converted back with `(string)`. This is lossless, because PHP converts only canonical decimal integer strings and their string form is the original text. PHP has already merged duplicate keys in a map literal, so `object_of` cannot detect them. Decoders must use `object_from_entries`.
3. **Accessors.** `object_entries()`, `object_keys()` (always `list<string>`), `object_get(string)` (returns the missing sentinel when absent) and `list_items()`. `raw()` returns the entry list for objects.
4. **Distinctions kept.** `{}` (an object with no entries) and `[]` (a list with no items) are different types. Equality is strict and order-sensitive for object entries.
5. **Immutability.** Properties are `readonly`. Accessors return arrays by value, and members are themselves immutable.
6. **Members** must be non-missing `DataValue`s. Omitting a member is a compiler policy decision (`on_missing`), never a stored sentinel.

## Decision: serializer contract for Phase 1

The Phase 1 compiler/serializer must:

- Emit an object as a JSON object, with keys as JSON strings in entry order. It must not pass a PHP associative array to `json_encode`. An array with keys `0..n-1` would be emitted as a JSON list, and an empty array as `[]`. The serializer either writes JSON itself or builds `stdClass`/`ArrayObject` values from the entries.
- Emit an empty object as `{}` and an empty list as `[]`.
- Emit decimals as JSON strings exactly as stored (`"849.00"`) and integers as JSON integers (ADR-0009).
- Decode JSON with objects as `stdClass` (never `assoc = true`), and turn each property into an entry with `(string) $key`. Decoders reject JSON floats and do not use `JSON_BIGINT_AS_STRING`, so an oversized integer is rejected instead of turning into a string (ADR-0009).
- **Known limitation:** `ext/json` keeps the last of two duplicate keys in a JSON text without reporting it. Duplicate keys in payload *object nodes* are detectable, because the AST stores entries as a list (ADR-0007). Duplicate keys inside imported *literal JSON values* need a duplicate-aware decoder.

## Phase 1 requirement: duplicate keys in imported JSON

Required at acceptance. Phase 1 must set a **deliberate** duplicate-key policy for all imported JSON: flow definitions, literal values, default values, options and sample data. The **preferred policy is to reject** any JSON object that repeats a key, at any depth, with a stable error code naming the path but not the values. Silent last-wins (the `ext/json` default) is not acceptable as an implicit behaviour. Because `ext/json` cannot report duplicates, rejection needs either a small duplicate-detecting tokenizer/validator that runs before `json_decode`, or an equivalent bounded parser. Its cost, input-size bounds and test cases are part of the Phase 1 plan. The browser's `JSON.parse` is also last-wins, so the server stays authoritative for imports.

## Decision: datetimes

`DataValue::datetime()` accepts the RFC3339 `date-time` production in this form: `YYYY-MM-DDTHH:MM:SS`, an optional fraction of 1–9 digits, then `Z` or `±HH:MM`.

- The date is checked with `checkdate()`, so month 1–12 and the true days of each month apply. Leap years follow the Gregorian rules: `2024-02-29` and `2000-02-29` are valid; `2026-02-29` and `1900-02-29` are not.
- Hour is 0–23, minute 0–59 and second 0–59. Offset hour is 0–23 and offset minute 0–59.
- The value is stored **exactly as given**. The offset and fractional digits are kept, and nothing is normalized or re-formatted.
- Fractions longer than 6 digits are kept as text. Any later conversion to PHP `DateTimeImmutable` (microseconds) is Phase 1's concern and must not silently truncate a value that is then serialized again.

**Deliberately unsupported** (rejected with `webhook_craft_invalid_datetime`):

| Form | Reason |
|---|---|
| Leap second `:60` | PHP `DateTime` cannot represent it, and receivers rarely handle it. |
| Lowercase `t` / `z` | RFC3339 allows them. Rejecting them keeps one canonical exchanged form. |
| A space instead of `T` | This is RFC3339 §5.6 NOTE syntax, not the `date-time` production. |
| `-00:00` | RFC3339 uses it for "UTC with unknown local offset". This model always knows the offset. |
| Year `0000` | `checkdate()` requires year ≥ 1. |
| More than 9 fractional digits | This is a size bound, not a precision promise. |

All the patterns also use `\z` instead of `$`. A trailing newline is no longer accepted, which applies to decimals, stable IDs and UUIDs too.

## Consequences

- Phase 1 code must use the entry accessors, never `raw()` as a map.
- Representing an object costs one small array per entry. That is acceptable at the bounded sizes in §7.2.
