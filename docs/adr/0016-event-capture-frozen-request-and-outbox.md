# ADR-0016: Event capture, frozen request and outbox (checkpoint 2B)

- Status: **Accepted with corrections** (product-owner decision D21: B, 2026-12-18, PR #21). It was proposed in the 2B pull request under D20 and records D19 (post types). The corrections for Codex review findings F1–F4 (review of `852d27b`) are folded into sections 2–4: every enabled flow is dispatched, in bounded pages (F3); every body format is bounded by its encoded bytes (F1); the receiver-idempotency header follows the header rules (F2); and query-key collisions are rejected at publish (F4).
- Date: 2026-12-18
- Relates to: ARCHITECTURE.md §6.1, §10, §11, §11.2 steps 1–2, §12 and §16 B; ADR-0003 (event capture), ADR-0004 (outbox and retry), ADR-0014 (compiler), ADR-0015 (storage and vault); `docs/PHASE_2_PLAN.md` checkpoint 2B.

## Context

ADR-0003 fixes synchronous, bounded capture with asynchronous delivery. ADR-0004 fixes the durable outbox and conservative retry. ARCHITECTURE.md §11.2 describes the first two steps of the outbox algorithm: capture the event and dispatch it to the matching flows, then compile, freeze and persist the request. It leaves open:

- the semantics of the first WordPress trigger;
- what the frozen request contains and how it is encoded;
- the dedupe identity;
- which destination rules are checked, and when;
- what happens when one flow cannot be prepared.

Checkpoint 2B implements those two steps. Scheduling, workers and sending are checkpoint 2C.

## Decision

### 1. The `wp.post.published` trigger

- **Hook.** `transition_post_status`, priority 10, three arguments. An event is created only for a transition from any status other than `publish` into `publish`. That includes a first publish, the publishing of a scheduled post and a republish after a draft, which is a new event by design (§16 B). An update of an already published post is not a transition, so it never fires.
- **Exclusions.** Revisions and autosaves (`wp_is_post_revision`, `wp_is_post_autosave` and the `revision` type) and attachments never fire, whatever the options say.
- **Post types (D19).** The trigger option `post_types` lists the types a flow accepts: 1–20 type names of at most 20 characters each. It defaults to `["post"]`. It can be widened to any type, for example `page` or a public custom type. The filter runs per flow, before compilation, so a flow that does not accept the type writes nothing.
- **Envelope.** A random event UUID, the UTC time from the clock, one `post` entity reference, and context `old_status`, `new_status` and `post_type`. No adapter dedupe key: a post has no genuine occurrence ID, so §11.2 makes the event UUID the identity.
- **Providers.**
  - `event.*`: ID, type, time, old and new status.
  - `site.*`: name, home URL, time zone and locale.
  - `post.*`: ID, type, raw title, slug, status, permalink, raw excerpt, author ID (personal) and the GMT publish time (null when unset).

  Values are read when the flow is compiled, in the same request. A post deleted in between resolves to missing. The title and excerpt are the raw stored fields, so no `the_title` filter or shortcode runs on them. The permalink and the site fields come from WordPress helpers (`get_permalink`, `get_bloginfo`, `home_url`), which apply their usual filters.
- **Samples.** A sample is built from a published post record and marked `is_sample`. The dispatcher ignores sample events.

### 2. Capture and dispatch

- **Activation.** The trigger subscribes only when the schema status is `current`. The sink is built lazily on the first event, so a request with no publish builds nothing. A failure building it is recorded in dispatch health.
- **Flows (F3).** Every event reads the enabled, published, not deleted flows whose active revision is for the trigger, ordered by flow ID, in pages of at most 200 (keyset paging on flow ID). Pages are read until a short page, so **no enabled flow is ever left out**; the page size bounds memory only. The bound is applied before the trigger filter and conditions, which is why paging, not a cap, is needed: flows that reject an event must never hide a later flow that accepts it. A failed page read stops that event and is recorded in dispatch health.
- **No per-request cache.** ARCHITECTURE.md §11.2 suggests caching the flow index per request. It is deliberately omitted: a cache would have to be invalidated when flows are published, enabled or disabled within the same request, and the page query uses the flows' indexes. The tradeoff is one query per event, which matters for requests that publish many posts (imports) and is reconsidered with the WooCommerce triggers (Phase 4).
- **Per flow, in order:**
  1. decrypt the definition and check its checksum (ADR-0015);
  2. apply the trigger's filter to `trigger.options`;
  3. compile with the shared resolution context (ADR-0014). An unmatched flow writes nothing: skipped records stay off by default (§11);
  4. resolve the credential: the alias must name an active credential of the flow's type. Its secret is not read. Only its ID and the API-key header name it reserves are;
  5. plan and freeze the request (sections 3 and 4);
  6. write the outbox row (section 5).
- **Isolation.** Each flow runs in its own `try`. A typed preparation error becomes a `preparation_failed` row for that flow (section 6). Any other error, including a failed outbox write, is recorded in dispatch health and the next flow runs. Nothing is thrown back into the WordPress action.
- **No HTTP.** Nothing on this path sends a request. The integration tests refuse and count every HTTP request through `pre_http_request`, and expect none.
- **Dispatch health.** A non-autoloaded option, `webhook_craft_dispatch_health`, keeps a failure count, the last stable error code and its time. It holds no URL, payload, PII or exception text. The count is a diagnostic, not an exact tally, because concurrent requests may overwrite each other. Showing it on the health screen is Phase 3. If the outbox cannot be written, the event is lost for that flow; there is no cross-plugin transaction (§11.2 step 2).

### 3. Destination and header policy

One policy runs when a flow is published (`FlowLifecycle`) and again when each request is planned. The structural validator keeps matching the JSON schema exactly, as the schema-parity fixture requires.

- **URL.**
  - `https` only; at most 2048 bytes of printable ASCII; no fragment; no user information.
  - A DNS host name or a public IP literal. `localhost` and the `.localhost`, `.local`, `.internal` and `.home.arpa` names are rejected, as are private, reserved, loopback, link-local, multicast, CGNAT and unique-local addresses, and IPv4-mapped forms.
  - The query has no repeated keys.
  - Name resolution and redirects are checked by the transport policy in 2C, with fake DNS in tests. This policy is the static part only.
- **Query values (F4).** `destination.query` values are compiled with the payload (`/destination/query/i/value`), percent-encoded with `rawurlencode`, and appended. A key repeated within them, or one already in the URL's own query (compared decoded, so `so%75rce` is `source`), is rejected. The keys are static, so this is checked at publish as well as at planning. The planned URL is at most 8192 bytes.
- **Headers.**
  - Names are RFC 9110 tokens of 1–256 characters. Duplicates, compared case-insensitively, are rejected.
  - Values are at most 2048 bytes, with no control characters except tab.
  - **Reserved names** are rejected: hop-by-hop and framing headers (`Connection`, `Content-Length`, `Host`, `Keep-Alive`, `Proxy-Connection`, `TE`, `Trailer`, `Transfer-Encoding`, `Upgrade`, `Expect`), authentication headers (`Authorization`, `Proxy-Authorization`, `Cookie`), the plugin's own `X-Webhook-Craft-Delivery-Id` and `X-Webhook-Craft-Event-Id`, the receiver-idempotency header, and an API-key credential's header.
  - **The receiver-idempotency header (F2)** is checked as a name in its own right, even with no static headers: a token, not a reserved or framing name, not `Content-Type`, and not the API-key credential's header, compared case-insensitively. Violations point at `/delivery/receiver_idempotency/header`.
  - `Content-Type` is allowed only for a `text` body, as a media type with an optional `charset=utf-8`. JSON and form bodies set their own.

### 4. Body serialization and the frozen request

- **Bodies.**
  - `json`: the ADR-0014 payload serializer's exact bytes, `application/json`.
  - `form`: a flat object of scalars, `application/x-www-form-urlencoded`, keys and values encoded with `rawurlencode`. Booleans are `true` and `false`; null is empty; a nested value is `webhook_craft_form_body_not_flat`.
  - `text`: a string payload, `text/plain; charset=utf-8` unless the flow sets its own text media type; anything else is `webhook_craft_text_body_not_string`.
  - `none`, and every `GET`, has no body.
  - **Size (F1).** Every format is bounded by its encoded bytes: at most 512 KiB (`FlowSchema::MAX_BODY_BYTES`). Form bodies are measured as they are built, because percent-encoding can triple a value. An oversized body is `webhook_craft_body_too_large`, which makes a `preparation_failed` row.
- **Frozen request.** JSON with members `v` (1), `method`, `url`, `headers` (ordered name and value pairs), `content_type`, `body_base64` (standard base64 of the exact body bytes, or null), `timeout_seconds`, `authentication` (the type) and `credential_id`.
  - The body is stored as bytes, so a retry or replay sends exactly what was compiled, whatever later edits happen to the post or the flow (§17.2).
  - Credential secrets are never frozen. The transport reads the current secret at send time, so rotation applies and revocation blocks (§11.3).
  - The plugin's own headers (delivery ID, idempotency key) are added by the transport in 2C from the row, not frozen.
- **At rest.** The frozen request is encrypted in `deliveries.request_cipher` with the ADR-0015 vault, bound to `delivery:<uuid>:request`. Key rotation reseals it with the other encrypted columns.

### 5. Outbox and dedupe

- **Table.** `webhook_craft_deliveries` is migration 2, with the columns and indexes of ARCHITECTURE.md §11. The migrator checks every table against its expected definition for every version, not only the newest.
- **Dedupe hash.** SHA-256 of the lines `webhook-craft-dedupe-v1`, site ID, flow UUID, trigger ID and the event identity: the adapter's dedupe key when one exists, else `event:<event UUID>`.
  - Deduping is per flow: two flows on one event write two rows.
  - The site ID is the blog ID; tables are per site anyway.
  - Retention may purge rows later, which ends their dedupe (§11.2 step 7, Phase 5).
- **Insert.** One `INSERT … ON DUPLICATE KEY UPDATE id = id` with a fresh delivery UUID and a random 64-hex idempotency key, then a read by dedupe hash. The row is new only if its UUID is the one just written. On a duplicate the existing row is kept unchanged and returned; the first write wins, including over a later preparation failure. Concurrent writers of one hash leave one row, through the unique index.
- **Initial state.** `queued`, `attempt_count` 0, `next_attempt_at` now, with the flow's `retry_mode` and `max_attempts`.
  - Columns used by later checkpoints stay empty in 2B: lease, HTTP status, `parent_delivery_id`, `replay_mode`, `data_subject_ref` (privacy mapping, Phase 5) and `expires_at` (retention, Phase 5).
  - `is_test` is 0, because test sends are Phase 3. A test row will use its own dedupe identity, so it never satisfies live dedupe (§12).
- **Not scheduled yet.** 2B enqueues nothing in Action Scheduler. Queued rows wait for the 2C worker and watchdog, which pick them up by `(status, next_attempt_at)`. No delivery is sent before 2C.

### 6. Preparation failures

- A flow whose request cannot be prepared gets a terminal `preparation_failed` row: no request, `terminal_at` set, and `last_error_code` holding the stable code. Examples: a missing value under the `error` policy, a policy violation, a revoked credential, an unreadable definition or a vault error.
- No HTTP attempt is ever made for it (§11.1). It uses the same dedupe hash, so a repeated event does not add rows.
- An exception without a `webhook_craft_*` message is recorded as `webhook_craft_preparation_failed`, so no raw message is stored.

## Consequences

- WordPress posts reach the outbox with their exact request frozen and encrypted. The source action never waits on the network, and one flow cannot break another or the publish itself.
- Deliveries queue up without being sent until 2C. That is deliberate: no transport exists before its safety gates pass.
- The static endpoint rules now block private destinations at publish time. Resolution-time SSRF checks still belong to the 2C transport.
- Every new column and the dispatch option are per site. Multisite isolation follows from per-site tables.

## Open questions

- Whether dispatch health should also count unmatched (skipped) flows. Currently no.
- Showing dispatch health and preparation failures in the admin: Phase 3.
