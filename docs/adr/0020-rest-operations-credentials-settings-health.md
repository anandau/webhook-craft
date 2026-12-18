# ADR-0020: REST operations: credentials, settings and health (checkpoint 3B1)

- Status: **Accepted with corrections** (D40: B, 2026-12-19, PR #25). The corrections are the round-0 review findings: every check of a settings change runs before anything is written (F1), and a completed change answers with success, with the waiting count filled in best-effort (F2); both in §3.
- Date: 2026-12-19
- Relates to: ARCHITECTURE.md §11.2, §12, §13, §14.4 and §15; ADR-0015 (credential vault), ADR-0018 (send gate), ADR-0019 (REST core); decisions D36–D39; `docs/PHASE_3_PLAN.md` checkpoint 3B1.

## Context

Checkpoint 3A exposed flows and preview. The admin also needs to manage credentials, pause and resume sending, release work held after a reactivation or a site move, and see the plugin's health. Until now an operator released held work by deleting options (D27). The product owner decided that pausing holds work and that lifting it is a review (D36), that test sends use the active revision under the same gate (D37, in 3B2), that delivery reveal waits for Phase 5 (D38), and that 3B is split into 3B1 and 3B2 (D39).

## Decision

### 1. Routes

| Route | Methods | Capability | Purpose |
|---|---|---|---|
| `/credentials` | GET, POST | `manage_credentials` | Paged list (`status` active, revoked or all); create |
| `/credentials/{id}` | PATCH, DELETE | `manage_credentials` | Rotate the secret; revoke |
| `/settings` | GET, PATCH | `manage_settings` | Pause, resume acknowledgement, site origin |
| `/health` | GET | `manage_settings` | Schema, key, re-encryption, send gate, queue, scheduler, dispatch failures |

Lists use the ADR-0019 shape (`items`, `total`, `total_pages`, `page`, `per_page`, `X-WP-Total` headers).

### 2. Credentials

- **Write-only secrets.** A secret is accepted on create and rotate, validated by type (ADR-0015), and never returned: not in responses, lists or errors. Secret members may come in any order; the server puts them in the type's order.
- **Summary.** ID, UUID, name, type, the header name for `api_key_header`, active state, times, and `references`: how many enabled flows use it. The count reads every enabled flow's active definition in bounded pages, because the credential is named only inside the encrypted definition. If any definition cannot be read, `references` is null for every item rather than wrong.
- **Rotate** replaces the secret of an active credential; waiting retries use the new one (ADR-0015). A revoked credential cannot be rotated (409).
- **Revoke** is permanent and idempotent. It then blocks the credential's waiting deliveries (`blocked`, `webhook_craft_credential_revoked`), in batches. If that step fails, the revocation stands and the worker blocks each delivery at its turn; the response says `blocked_deliveries: null`.
- Responses are built from the written values (ADR-0019 §5).

### 3. Sending controls (D36)

- **Pause** (`paused: true`) holds every delivery through a new first send-gate reason, `webhook_craft_paused`. Events are still captured and queued; nothing is sent or cancelled.
- **Releasing held work** is one of three actions:
  - lifting the pause (`paused: false`);
  - acknowledging the resume hold after a reactivation (`acknowledge_resume: true`), which replaces deleting the option (D27);
  - recording the current site origin after a deliberate move (`record_origin: true`), which replaces deleting the origin option (D27).
- **Each release is a review.** While deliveries are waiting, the request must say `waiting: send` or `waiting: cancel`; without it the answer is 409 `webhook_craft_waiting_choice_required` and nothing changes. `cancel` closes every waiting delivery (`cancelled`, `webhook_craft_cancelled_on_review`) before any hold is lifted. A delivery being sent is never touched.
- Every check runs before anything is written: the waiting choice, its value and whether the origin can be recorded. A rejected request changes nothing, including a pause it also asked for (F1). Then a pause in the same request is applied before any release, so the gate never opens in between.
- A completed change answers with the settings as they now are. The waiting count in that answer is null if it cannot be read, so a failed read never reports a completed change as failed (F2). `GET /settings` still reports such a failure as 503.
- After a release, the watchdog schedules due deliveries within its interval.
- A setting that cannot be saved is 503 and leaves the stronger state in place.

### 4. Health

`GET /health` answers even while the schema is not current. It reports:

- the schema status and the master keys' readiness;
- records awaiting re-encryption;
- the send gate's reason;
- the waiting count and the oldest waiting time;
- whether Action Scheduler is available and the watchdog is scheduled, and whether WP-Cron is disabled;
- dispatch failures and the environment type.

It holds stable codes, counts and times only. A part that cannot be read is null. The last watchdog run is not recorded yet.

## Consequences

- Operators no longer edit options to resume. The documented D27 procedure is replaced by the settings routes.
- Counting references costs one decryption per enabled flow per credentials list. That is acceptable at MVP scale; a stored index can replace it later.
- Retention and the other §14.4 settings (response excerpts, skip logs, uninstall deletion) are Phase 5. Reveal and its audit record are Phase 5 (D38).

## Alternatives considered

- **Pause cancels waiting work** (§11.2 step 4). Rejected by D36: it loses work an administrator may want sent.
- **Separate endpoints for each release action.** Rejected: one `PATCH /settings` keeps the review rule in one place, as §13 lists.
- **Reference counts from delivery rows.** Rejected: they count past use, not the flows that will use the credential.
