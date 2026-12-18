# ADR-0017: Queue, worker, retry and watchdog (checkpoint 2C)

- Status: **Accepted with corrections** (product-owner decision D25: B, 2026-12-18, PR #22). It was proposed in the 2C pull request and records D22 (2C/2D split), D23 (send gate) and D24 (Action Scheduler as a Composer package). The corrections for Codex review findings F1–F6 (review of `860aa7a`) are folded into sections 2, 4 and 8: the delivery's credential is bound to the encrypted request (F1); decoding checks the request policy again (F2); deactivation cancels the plugin's own actions (F3); rotation failures are recorded in health (F4); the queue transactions are tested under database failure (F5); and a completed rotation stays stopped (F6).
- Date: 2026-12-18
- Relates to: ARCHITECTURE.md §10, §11, §11.2 steps 3–6, §11.3 and §17.2; ADR-0004 (outbox and retry), ADR-0015 (storage and vault), ADR-0016 (frozen request and outbox); `docs/PHASE_2_PLAN.md` checkpoints 2C and 2D.

## Context

After checkpoint 2B, events become encrypted, frozen requests in the outbox, and nothing reads them. ADR-0004 fixes the principles: a durable outbox, atomic claims, bounded leases, attempt records, a watchdog, conservative retry and no claim of exactly-once. ARCHITECTURE.md §11.2 steps 3–6 and §11.3 describe the algorithm. This ADR fixes the remaining details for the queue, the worker, the outcome rules, the watchdog, history and background key rotation.

Sending to a real endpoint needs more than a worker. It needs a WordPress transport, resolution-time SSRF checks with address pinning, and a decision about which sites may send. D22 splits that into checkpoint 2D, so 2C can be reviewed with a fake transport only.

## Decision

### 1. Scope split (D22)

- **2C (this ADR):**
  - the scheduler and its Action Scheduler adapter;
  - the claim and lease protocol;
  - the worker, against a transport contract;
  - attempt records, the response classifier and the retry schedule;
  - the watchdog and the history query service;
  - background re-encryption batches.

  Tests use a fake transport, and any WordPress HTTP request fails them.
- **2D:**
  - the WordPress transport through `wp_safe_remote_request`;
  - DNS resolution and SSRF checks with address pinning, tested with fake DNS;
  - the production send gate (D23);
  - production wiring of the worker and the watchdog.

  Until 2D, production registers no delivery or watchdog hook. Queued deliveries stay queued.

### 2. Action Scheduler (D12, D24)

- **Package.** `woocommerce/action-scheduler` is required through Composer at `^3.9.3` and locked at 3.9.3.
  - It is loaded from the plugin's main file, before `plugins_loaded`, so its version registry can pick the newest copy among all plugins, WooCommerce's included.
  - The 4.x line needs WordPress 6.8 or later, above the 6.6 floor (ADR-0001), so it is not used.
- **Evaluation.**

  | Factor | Finding |
  |---|---|
  | Licence | GPL-3.0-or-later, compatible with the plugin's GPL-2.0-or-later as a combined GPL-3.0 work |
  | Requirements | PHP 7.2 or later, WordPress 6.5 or later |
  | Runtime dependencies | None |
  | Size in the release zip | 101 files, 764 KiB |
  | Maintenance | Maintained by Automattic and shipped in WooCommerce, so it is tested on very many sites |

  Alternatives:
  - **WP-Cron** has no durable job store, no locking and no visibility.
  - **A custom queue table** would reimplement claiming, batching and runners that Action Scheduler already provides.
- **Coexistence.** Whichever copy is newest runs. The plugin therefore:
  - uses only the stable `as_*` functions: single, recurring, next, has and unschedule-all;
  - never uses the `unique` option, whose meaning changed in 4.0;
  - schedules only after `action_scheduler_init`. Before that, or on any error, scheduling returns false and nothing throws.
- **Deactivation** cancels every pending action in group `webhook_craft`, and only those, so none runs while the plugin is inactive even if another plugin keeps Action Scheduler running. Data, including waiting deliveries, is kept; after reactivation the watchdog schedules due deliveries again. A failure is recorded in health as `webhook_craft_unschedule_failed`.
- **Jobs carry no data.** A delivery job's only argument is the numeric delivery ID. It never carries a payload, URL, credential or personal data. All jobs are in group `webhook_craft`.
- **Hooks.** `webhook_craft_deliver` (one attempt), `webhook_craft_watchdog` (every 300 s) and `webhook_craft_vault_reseal` (every 300 s while rotating).
- **Scheduling is a hint.** The outbox row is the source of truth.
  - A duplicate job is harmless, because only one claim wins.
  - A missing job is repaired by the watchdog.
  - A failure to schedule is recorded in dispatch health. The delivery is never failed for it.
  - New deliveries are scheduled after their row is durable. The dispatcher takes an optional scheduler, which is wired in 2D.

### 3. Claim, lease and attempt records

- **Schema version 3** adds `webhook_craft_attempts`. Each row holds:
  - the delivery ID and attempt number, unique together;
  - the start and finish times and the outcome;
  - the HTTP status, duration and error code;
  - an encrypted response excerpt column, which stays empty: excerpts are off by default (§14.3).

  A version 2 site upgrades with its deliveries kept.
- **Claim.** One transaction, guarded on its database session as in ADR-0015:
  1. A conditional update moves the row from `queued` or `retry_wait` to `sending`. It applies only if the row is due and `attempt_count < max_attempts`. It sets a random 256-bit lease token, `lease_until = now + 120 s` and `attempt_count + 1`.
  2. An attempt row with outcome `sending` is inserted.

  Both are committed before any network call. Exactly one concurrent claimant updates the row. The others match nothing and return without sending.
- **Lease.** 120 s, longer than the longest request (30 s timeout) plus preparation and the final write.
- **Fenced finish.** The final state and the attempt's outcome are written in one guarded transaction.
  - The update applies only while the row is `sending` under the same lease token.
  - It clears the lease, records the last HTTP status and error code, and sets `next_attempt_at` only for `retry_wait` and `terminal_at` only for a terminal state.
  - A stale writer changes nothing, and the worker records `webhook_craft_lease_lost` in health.
- **Close without an attempt.** A waiting delivery whose flow is disabled or deleted becomes `cancelled`. One whose credential is missing or revoked becomes `blocked`. Both use a conditional update from `queued` or `retry_wait` and need no claim.

### 4. The worker

For one delivery ID:

1. **Checks before the claim.** The delivery must be `queued` or `retry_wait`, and the send gate must allow sending (D23). If the gate is closed, the delivery stays as it is and no attempt is recorded. The flow must be enabled and not deleted, otherwise `cancelled`. The credential must be active, otherwise `blocked`.
2. **Claim.** If the claim is lost, or the delivery is not yet due, the worker returns.
3. **Read and recheck.** The worker decrypts and decodes the frozen request. Decoding is strict, and checks the request policy again:
   - the request is a JSON object, decoded so that objects stay distinct from arrays; every member is present, nullable ones included, with no others; only `idempotency_header` may be missing, in requests frozen in 2B;
   - the method, authentication type and timeout (1–30 s) are ones a flow may use, and a credential ID is present exactly when authentication is not `none`;
   - the headers are a JSON array of JSON arrays, each an exact name and value pair; an object, even with numeric keys, is refused. The pairs must pass the header policy, with the idempotency header reserved and no `Content-Type` among them; the idempotency header name passes the name policy;
   - a body and its content type are both present or both absent, never for GET, and the body is at most 512 KiB.

   A request that decrypts but fails decoding is `blocked` with `webhook_craft_request_unreadable`: it could never have been planned, so retrying cannot help. The worker then checks again that:
   - the flow is enabled;
   - the delivery's credential column names the credential the encrypted request was frozen with, of the frozen authentication type, and none when it was frozen without authentication. Otherwise the delivery is `blocked` with `webhook_craft_credential_mismatch`: a plaintext column changed to another credential, or cleared, never chooses which secret is sent;
   - the stored URL passes the static endpoint policy;
   - the credential is active.

   The credential's current secret is read only now, so a rotated secret applies to queued retries. Any other failure here, such as an unreadable cipher, is a request proven not sent.
4. **Build the request.** The frozen method, URL, body bytes and timeout are sent with these headers:
   - the stored headers, then the content type;
   - `X-Webhook-Craft-Delivery-Id` and `X-Webhook-Craft-Event-Id`;
   - the idempotency key under the receiver's header, only when the flow asserts receiver idempotency;
   - the authentication header:
     - Bearer for a bearer credential;
     - Basic over `username:password` for a basic credential;
     - the configured header for an API-key credential.

   No added header may repeat another header's name; if it does, the request is not sent. Retries send identical bytes, even after the flow is edited or republished.
5. **Send and record.** The worker calls the transport, classifies the result and writes it under the lease. For `retry_wait`, it then schedules the next attempt at the stored due time. Once the transport was called, only its result counts. If the final write fails, the lease expires and the watchdog marks the delivery `unknown`.

Integration tests cover each step of the claim and the final write failing, or running on a replaced database session: a failed claim sends nothing and keeps nothing, and a lost final write leaves the claim in place until the watchdog records `unknown`, with no automatic resend. They also cover a flow disabled and a credential revoked between the claim and the send.

The dispatcher now freezes the receiver-idempotency header name with the request. Requests frozen in 2B have no such member and read as no header.

### 5. Outcome rules (§10, §11.3; ADR-0004)

| Transport result | `safe_only`, no receiver idempotency | `at_least_once`, or receiver idempotency asserted |
|---|---|---|
| 2xx | `delivered` | `delivered` |
| 3xx | `failed` (redirects are never followed) | `failed` |
| 408, 429, 5xx | `failed` | `retry_wait` while attempts remain, then `failed` |
| Other 4xx | `failed` | `failed` |
| Proven not sent | `retry_wait` while attempts remain, then `failed` | same |
| Unknown (timeout, reset, a transport error, a final 1xx) | `unknown` | `retry_wait` while attempts remain, then `unknown` |

- **Backoff.** 60 s, 300 s, 900 s, then 3600 s for every later attempt, plus jitter of up to 10%.
- **`Retry-After`.** A valid value replaces the backoff. It may be delta seconds or an exact IMF-fixdate. The wait is bounded to between 1 s and 24 h. An invalid value falls back to the backoff.
- **Error codes.** Each code is a stable `webhook_craft_*` string: `webhook_craft_http_<status>`, `webhook_craft_http_redirect_blocked`, or the transport's own code. No response body is stored.

### 6. Watchdog

Each run works in batches of 50:

- deliveries still `sending` after their lease become `unknown` with code `webhook_craft_lease_expired`, never resent;
- due `queued` and `retry_wait` deliveries are scheduled again.

A failure is recorded in health and never thrown.

### 7. History

`DeliveryHistory` is read-only.

- **Deliveries.** It lists them newest first, filtered by flow and state, in pages of up to 100 with an exclusive ID cursor.
- **Attempts.** It lists a delivery's attempts in order.
- **Safe columns only.** It selects identifiers, state, counts, times, HTTP status and error codes. It never reads the request, URL, headers, body, idempotency key or response excerpt.
- **Authorization.** That is the REST layer's job, in Phase 3.

### 8. Background re-encryption (D13)

- **When it runs.** Only while both the current and a distinct previous key are configured and ready, and that key pair's rotation has not completed.
  - On admin and cron requests, after `action_scheduler_init`, the plugin makes sure the recurring job exists.
  - Without a ready previous key, the job removes itself.
- **What each run does.** It reseals one batch of up to 100 records per column, resuming from a cursor kept in a non-autoloaded option.
- **When it stops.** When a scan completes with nothing pending, the job records the key pair as done (option `webhook_craft_reseal_complete`, holding the two public key IDs) and removes itself and its cursor. The previous key can then be retired. A pair recorded as done is not scheduled again. A new key pair starts a new rotation, and so does the same pair configured again after the previous key was removed.
- **Failures.** They are recorded in health with a stable code and no record content:
  - `webhook_craft_reseal_record_failed` when a batch had records it could not reseal. They stay pending, the rotation is not marked done, and the next scan retries them;
  - `webhook_craft_schedule_failed` and `webhook_craft_unschedule_failed` when the job could not be scheduled or removed;
  - the error's own code when a batch fails.

## Consequences

- Deliveries are durable and recoverable: a lost job, a crashed worker or a lost final write ends in a defined state, never a silent resend.
- `safe_only` can leave real deliveries `failed` or `unknown` where a retry would have succeeded. That is the intended trade (ADR-0004); a flow opts into `at_least_once` or asserts receiver idempotency.
- The bundled Action Scheduler adds 764 KiB to the release zip and the newest copy on the site runs. Using only the stable API keeps that safe.
- Nothing is sent in production until 2D wires the transport and the gate.

## Out of scope

- The WordPress transport, SSRF resolution checks and the production gate (2D).
- REST, UI, replay, retention and privacy erasure (Phases 3 and 5).
- Storing response excerpts (off by default; Phase 3 decides any opt-in).
