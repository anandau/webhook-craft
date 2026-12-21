# ADR-0003: Event capture timing

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). Implementation starts in Phase 2 (WordPress) and Phase 4 (WooCommerce). The envelope limits are accepted engineering defaults that may be revised after the Phase 4 measurements. The pilot-dependent open questions below stay open.
- Date: 2026-12-16

## Decision (restating ARCHITECTURE.md §3, §6, §11.2 for review)

- **Synchronous, bounded capture on the source hook. Asynchronous transport.** Trigger adapters build an `EventEnvelope` (Phase 0 contract) and hand it to an `EventSinkInterface`. The sink resolves only the referenced fields, evaluates the conditions, compiles and freezes the request, and persists an outbox row. The source hook never performs outbound HTTP.
- Envelopes hold identifiers and small, typed scalar context only (old and new status, for example). They never hold platform objects, closures or record dumps. The Phase 0 constructor enforces these limits, which are **proposed engineering defaults** to revisit after the Phase 4 capture-overhead measurements:

  | Limit | Value | Error code |
  |---|---|---|
  | Entities | 8 | `webhook_craft_invalid_entities` |
  | Context entries | 16 | `webhook_craft_context_too_large` |
  | One context value: bytes of its canonical text (strings, decimals and datetimes as given; integers as digits; `true`/`false`/`null`) | 256 | `webhook_craft_context_value_too_large` |
  | All context keys plus values, in bytes | 2048 | `webhook_craft_context_bytes_exceeded` |
  | Context value types | scalar or null; no objects, lists or missing | `webhook_craft_invalid_context_value` |
  | Dedupe key | 1–191 bytes | `webhook_craft_invalid_dedupe_key` |

  Limits count bytes, not characters, so multibyte text cannot bypass them. Error codes are stable and never include the offending value. Anything larger belongs in a data provider, resolved lazily after capture, not in the envelope.
- Trigger semantics follow §6.1 exactly: submitted is not paid; `checkout-draft` is ignored; a status transition uses the hook's own old/new arguments, never a later lookup.
- Dedupe identity: per flow, with a stable per-order identity for checkout submission and the event UUID otherwise. A permanent order+status dedupe is deliberately not used.

## Open questions

- Which order trigger a site should notify on (submitted, processing or paid) is the site owner's choice; the plugin offers each with exact semantics. No live-site pilot is planned (decision D65).
- Whether any order field is filled in by hooks that run after the capture hook. If so, that needs a dedicated adapter with the correct timing, not a silent switch to deferred capture.
- The p95 capture overhead target (< 100 ms) has not been measured yet.

## Accepted decision

Preserve synchronous, bounded event capture and asynchronous, durable delivery.
