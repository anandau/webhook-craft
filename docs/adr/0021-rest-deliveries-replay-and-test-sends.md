# ADR-0021: REST deliveries: history, cancel, replay and test sends (checkpoint 3B2)

- Status: **Proposed** (to be decided by the product owner at the first review of the 3B2 pull request; decision request D41).
- Date: 2026-12-19
- Relates to: ARCHITECTURE.md §11.1–§11.3, §13, §14.1 and §14.3; ADR-0016 (outbox), ADR-0017 (worker), ADR-0018 (send gate), ADR-0019 (REST core), ADR-0020 (REST operations); decisions D37, D38 and D39; `docs/PHASE_3_PLAN.md` checkpoint 3B2.

## Context

The outbox, worker and send gate exist (Phase 2), and checkpoints 3A and 3B1 expose flows, preview, credentials and settings. The admin also needs to see what was sent, stop what has not gone yet, send again deliberately, and try a flow before relying on it. The product owner decided how test sends work (D37), that delivery reveal waits for Phase 5 (D38), and that these routes are checkpoint 3B2 (D39).

## Decision

### 1. Routes

| Route | Method | Capability | Purpose |
|---|---|---|---|
| `/deliveries` | GET | `view_logs` | Paged history, newest first; filters `flow_id`, `status`, `kind` (`all`, `live`, `test`) |
| `/deliveries/{id}` | GET | `view_logs` | Detail: attempts, masked request, replay blocker |
| `/deliveries/{id}/cancel` | POST | `replay` | Cancel a queued or retrying delivery |
| `/deliveries/{id}/replay` | POST | `replay` | Queue a linked replay (202) |
| `/test-deliveries` | POST | `send_tests` and `manage_flows` | Queue a test send of a flow (202) |

Cancel, replay and test sends need `confirm: true` (400 `webhook_craft_confirmation_required` otherwise): the client shows the duplication or external-send warning first. Lists use the ADR-0019 shape.

### 2. History without values (D38)

- A summary holds IDs, flow, trigger, the source record's type and ID, state, test or live, attempt counts, last HTTP status and error code, the parent and replay mode, and times.
- The detail adds the revision and event IDs, each attempt (times, outcome, HTTP status, duration, error code), and the request reduced to its method, masked URL (scheme, host, port; path and query only marked present), header names, content type, body size, authentication type, timeout and whether an idempotency header is configured.
- No body, header value, full URL, idempotency key, secret or response is returned. Reveal is Phase 5 (D38).
- The detail says why a replay is refused (`replay.blocker`) and which key mode it would use by default.

### 3. Cancel

Cancel closes a `queued` or `retry_wait` delivery as `cancelled` (`webhook_craft_cancelled_by_admin`), in one conditional update. A delivery being sent is 409 `webhook_craft_delivery_in_flight`, because its request may already have left; a finished one is 409 `webhook_craft_delivery_not_waiting`. The answer is built from what was written.

### 4. Replay (§11.3)

- A replay is a new `queued` delivery linked to its parent (`parent_delivery_id`), with the parent's frozen request, decrypted and encrypted again under the replay's own UUID. Method, URL, headers and body are the frozen ones; the credential's current secret is used. The original row is unchanged.
- Key mode: `preserve` keeps the parent's idempotency key (the same logical delivery); `new` makes a new key (a new logical action). The default is `preserve` when the flow configured a receiver idempotency header, else `new`; `preserve` without one is 409 `webhook_craft_idempotency_unsupported`.
- Never replayed, with 409 and a stable code: a test send or a delivery not finished (`delivered`, `failed`, `unknown`, `blocked` and `cancelled` are replayable; `preparation_failed` has no request); a delivery without a stored request; one whose flow is disabled or deleted; one whose credential is missing or revoked; one whose destination now fails the endpoint policy. The worker checks again before sending.
- **One row per replay.** The replay's deduplication hash is the parent's UUID and the replay's sequence number, the first not yet written (each check is a unique-index lookup; at most 50 replays of one delivery). Two concurrent replays of the same delivery compute the same hash, so one row is written and the other request is 409 `webhook_craft_replay_conflict`. A later confirmed replay is a new delivery.
- Bulk replay is not offered (§14.3).

### 5. Test sends (D37)

- A test uses the flow's **published revision**, enabled or not; never the draft. An unpublished flow is 409 `webhook_craft_flow_not_published`.
- The sample is the trigger's first synthetic sample unless the caller chose one; a record sample needs read access to that record, as for preview.
- The request is compiled, planned and frozen exactly as for a live event, then queued as an `is_test` delivery with **one attempt** and a deduplication hash of its own, so it never satisfies live deduplication. A sample the trigger options exclude, conditions that do not match, or a plan that fails (for example, a revoked credential) is 422 with the stable code and pointer, and nothing is written.
- The worker sends a test delivery while its flow is disabled, but not once the flow is deleted. Every other check applies, including the **send gate**: on a site that may not send, a test waits like any delivery.
- A test send is not replayed; the administrator sends another test.

### 6. Scheduling

Replays and test sends are scheduled at once while the send gate is open. Otherwise nothing is scheduled, and the watchdog schedules due deliveries once the gate opens. A failed schedule is repaired the same way.

### 7. Flow list (§14.1)

Each flow in `GET /flows` adds:

- `destination_host`: the active revision's host (and port), or null when unpublished or unreadable. No path, query or URL credentials.
- `deliveries`: live delivery counts by state over the last 7 days, and the last live delivery time. Test sends are not counted. One bounded pair of grouped queries serves the page; if it fails, `deliveries` is null for every flow rather than wrong.

## Consequences

- The admin can review history, stop waiting work, replay with an explicit key choice, and test a flow without enabling it, while nothing is ever sent by a REST request.
- Replays and tests carry the duplication and external-send risks the architecture describes; the confirmation flag makes the client state them first.
- Date filters for history, response excerpts, reveal and retention are not part of 3B2 (Phase 5 for reveal and retention).

## Alternatives considered

- **Replay re-built from current data.** Rejected by §11.3: that is a different, future action.
- **Counting existing replays for the sequence.** Rejected: no index on `parent_delivery_id`; probing the unique hash index is bounded and needs no schema change.
- **Test sends through a separate synchronous transport call.** Rejected: it would send from a REST request and bypass the outbox, the worker's checks and the send gate.
- **Replaying test sends.** Rejected for clarity: another test send is the same action with the current revision.
