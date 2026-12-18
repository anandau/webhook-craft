# ADR-0019: REST API core (checkpoint 3A)

- Status: **Proposed** (to be decided by the product owner at the first review of the 3A pull request; decision request D35).
- Date: 2026-12-18
- Relates to: ARCHITECTURE.md §5, §9, §13 and §17; ADR-0010 (versioned AST), ADR-0014 (compiler and redacted trace), ADR-0015 (storage), ADR-0016 (request planning); `docs/PHASE_3_PLAN.md` checkpoint 3A.

## Context

Phase 3 builds the WordPress-native admin on a REST API (D31: four checkpoints, REST before UI). Checkpoint 3A exposes what the editor needs: the catalog, flow CRUD with optimistic locking, publish, enable and disable, revisions, and a server-side preview. ARCHITECTURE.md §13 requires capability checks on every route, safe error shapes and no request from preview. AGENTS.md requires exact types: number literals, `{}` versus `[]`, and null versus missing must survive the API.

## Decision

### 1. Routes and authorization

All routes live under `webhook-craft/v1`. Every route's `permission_callback` requires `webhook_craft_manage_flows`; a nonce alone never authorizes. Revealing personal values in a preview also needs `webhook_craft_view_sensitive`, and using a real post as the sample needs `read_post` on it.

| Route | Methods | Purpose |
|---|---|---|
| `/catalog` | GET | Triggers, providers, transformers and operators (their definitions), schema version, methods, authentication types, limits and synthetic samples |
| `/flows` | GET, POST | Paged list (≤100 per page, search, enabled and trigger filters, `updated` or `name` order, `X-WP-Total` headers); create a disabled flow with a name |
| `/flows/{id}` | GET, PATCH, DELETE | Detail with the draft (or active) definition and its validation issues; save the draft and/or rename; soft delete |
| `/flows/{id}/publish` | POST | Publish the stored draft as a new revision. Never enables |
| `/flows/{id}/enable`, `/disable` | POST | Enable (needs a published revision and a ready key) or disable |
| `/flows/{id}/revisions` | GET | Revision metadata, newest first, at most 100 |
| `/samples` | GET | Preview samples for a trigger: synthetic ones, then up to 10 published posts the user may read |
| `/preview` | POST | Compile a definition against a sample and plan the request, without sending or storing |

Every write takes the `lock_version` the caller read; a stale one changes nothing and returns 409 `webhook_craft_flow_conflict`.

### 2. Exact JSON across the API

Definitions cross the API as JSON **text** in a string field (`definition`), and preview payloads come back as JSON text (`payload_json`). The server decodes definitions with the strict configuration decoder (ADR-0011: duplicate keys rejected; depth, size and value limits; integers only, within ±(2^53 − 1), so decimal values are strings) and serializes canonically. Payloads are serialized with the payload serializer, which writes decimal numbers exactly (ADR-0010). WordPress's JSON handling would otherwise turn `{}` into `[]`, accept duplicate keys, and turn a payload's `12.50` into `12.5`. The 3C editor must parse and emit these texts losslessly.

### 3. Preview

Preview validates the definition, builds the sample event, applies the trigger's options, compiles with a trace and plans the request. It never sends, never writes a delivery and never stores the definition.

- **Synthetic samples.** A synthetic sample (`synthetic.post.basic`) is a fixed post with example values. Its catalog wraps the real post provider in a `FixtureProvider`: same definition, but it answers only sample events and only from the fixture, so no site data is read.
- **Real samples.** A published post the user may read (`read_post`). If the payload's derived sensitivity is personal, the payload and body are withheld (`redacted: true`) unless the request sets `reveal` and the user has `webhook_craft_view_sensitive`. Synthetic samples are never redacted.
- **Masked request.** The URL is shown as scheme, host and port, with the path as `/…` and the query as `?…`. Only header names are shown, never values. Authentication is shown as its type.
- **Outcome.** `valid`, `matched`, `payload_json`, the request summary, `redacted`, the redacted trace (ADR-0014), warnings and errors with stable codes and JSON pointers.

### 4. Errors

Errors are `WP_Error` with a stable `webhook_craft_*` code, an HTTP status and a generic, translated message. Structured details are limited to `{code, pointer, offset?}`: no values, URLs or secrets. Invalid publish → 422 with the validation errors. Unreadable JSON → 400 with the byte offset. Missing flow → 404. Storage or vault unavailable → 503. Any unexpected exception → 500 `webhook_craft_internal_error` without its message.

### 5. Availability

Routes are always registered. While the schema is not current, every route returns 503 `webhook_craft_schema_not_current`. Services are built lazily for each request.

### 6. Disable and delete with queued deliveries

Disabling or deleting a flow does not touch its queued deliveries. The worker already cancels them at send time when the flow is not enabled (ADR-0017). Delivery history, cancel and replay are in 3B.

## Consequences

- The editor can work with exact definitions and see the server's validation and preview; the server stays authoritative (AGENTS.md).
- The flow list carries no URL or definition. Destination host and delivery counts are deferred to 3B, where the delivery routes are added.
- Draft issues are listed with the publish validator, so an incomplete draft shows every missing part. A looser draft-only validator is not added.
- Real-record samples are limited to `wp.post.published` (the only trigger). WooCommerce samples come with Phase 4.

## Alternatives considered

- **Definitions as JSON objects in the request body.** Rejected: WordPress decodes request JSON with `json_decode`, which loses number literals and `{}` versus `[]`.
- **Preview against the live site's post data only.** Rejected: a site with no published posts could not preview, and synthetic samples keep personal data out by default (AGENTS.md AI and React rules).
- **Deleting queued deliveries on disable.** Rejected: the worker's send-time check is enough and keeps the history intact.
