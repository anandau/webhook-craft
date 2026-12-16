# ADR-0003: Event capture timing

- Status: Proposed. Implementation starts in Phase 2 (WordPress) and Phase 4 (WooCommerce).
- Date: 2026-12-16

## Decision (restating ARCHITECTURE.md §3, §6, §11.2 for review)

- **Synchronous, bounded capture on the source hook. Asynchronous transport.** Trigger adapters build an `EventEnvelope` (Phase 0 contract) and hand it to an `EventSinkInterface`. The sink resolves only the referenced fields, evaluates the conditions, compiles and freezes the request, and persists an outbox row. The source hook never performs outbound HTTP.
- Envelopes hold identifiers and small, typed scalar context only (old and new status, for example): at most 8 entities and 16 context entries. They never hold platform objects, closures or record dumps. The Phase 0 constructor enforces these limits.
- Trigger semantics follow §6.1 exactly: submitted is not paid; `checkout-draft` is ignored; a status transition uses the hook's own old/new arguments, never a later lookup.
- Dedupe identity: per flow, with a stable per-order identity for checkout submission and the event UUID otherwise. A permanent order+status dedupe is deliberately not used.

## Open questions (pilot-dependent)

- The Marwadi Store's real trigger choice: submitted, processing or paid. COD and prepaid behaviour needs confirming.
- Whether any pilot field is filled in by hooks that run after the capture hook. If so, that needs a dedicated adapter with the correct timing, not a silent switch to deferred capture.
- The p95 capture overhead target (< 100 ms) has not been measured yet.
