# ADR-0004: Outbox and retry semantics

- Status: Proposed. Implementation is Phase 2. Phase 0 contains no queue, transport or persistence. The Phase 0 review recommends acceptance; awaiting product-owner approval.
- Date: 2026-12-16

## Decision (restating ARCHITECTURE.md §11 for review)

- The durable outbox table is the source of truth. Action Scheduler actions carry only the numeric delivery ID, in group `webhook_craft`. A unique `dedupe_hash` index makes concurrent duplicate captures collapse into one row.
- Claims are atomic: a single conditional UPDATE sets a lease token, `lease_until` and the attempt counter. No database transaction is held open during HTTP. Final writes are fenced by the lease token.
- The default `retry_mode` is `safe_only`: retry only when no request was provably sent, or when the receiver's idempotency has been explicitly asserted. Timeouts and ambiguous resets become `unknown`, with no automatic resend. `at_least_once` is opt-in and comes with a warning.
- Attempts: default 5, allowed range 1–8. Backoff is 60 s, 300 s, 900 s, then 3600 s, with jitter. `Retry-After` is honoured up to 24 h.
- A watchdog runs every 5 minutes. It reschedules due rows with missing jobs and marks expired leases `unknown`. It never resends blindly.
- There is no exactly-once claim anywhere in the product or its documentation.

## Schema hooks in Phase 0

The AST v1 schema encodes `delivery.max_attempts` (1–8), `retry_mode` (`safe_only` | `at_least_once`) and an optional `receiver_idempotency.header`. `FlowSchema` holds the matching constants.

## Open questions

- Whether a paused flow keeps queued work or cancels it. The default proposal is to cancel, with explicit replay.
- Retention defaults: 30 days of history and response excerpts off are proposed.
- How Action Scheduler is bundled and loaded alongside WooCommerce's copy. This must be verified in Phase 2 against https://actionscheduler.org/usage/.

## Review recommendation (awaiting product-owner acceptance)

Preserve conservative retry semantics: `safe_only` by default, ambiguous outcomes become `unknown` without an automatic resend, `at_least_once` is opt-in, and there is no exactly-once claim.
