# ADR-0028: Personal data export and erasure, and request reveal (checkpoint 5B)

- Status: **Accepted** (D74: B, product owner, 2026-12-21, with the corrections of the PR #40 round-0 review). It applies D68 (with findings F2 and F3 of the PR #38 review) and D38.
- Date: 2026-12-21
- Relates to:
  - ARCHITECTURE.md §11 (subject references), §12 (privacy and UI disclosure), §13 (`POST /deliveries/{id}/reveal`), §17.2 (an erased request is never replayed).
  - ADR-0015 (vault and key rotation), ADR-0021 (replays), ADR-0026 (comment fields, amended here), ADR-0027 (retention).
  - `docs/PHASE_5_PLAN.md`, checkpoint 5B.

## Context

Deliveries hold personal data: the frozen request, and the source record it came from. WordPress lets a site owner export and erase a person's data on request, by email address. Before 5B the plugin had no way to tell whose data a delivery held, and an administrator could see only a masked request.

D68 decides the mapping and what erasure removes; D38 decides that an explicit, audited reveal of a frozen request is available to users who may view sensitive data.

## Decision

### Who a delivery is about

- **The subject's identity** is `user:<ID>` for a registered user, or `email:<address>` (trimmed and lowercased) for a guest:
  - an order: its customer's user ID, or for a guest order the billing email (WooCommerce's CRUD API, so both order storages work);
  - a user: the user;
  - a comment: its author's user ID, or for a guest the author's email;
  - a post: its author.
  - A record that is gone or has no such person has no subject; neither do other types and synthetic samples.
- **It is found once per event**, when the event is dispatched, and recorded on every delivery of the event. A test send of a real record records it too; a replay copies its original's. If it cannot be read (an error, not an absence), nothing personal is kept that erasure could not find (D74): each flow records only a `preparation_failed` delivery with `webhook_craft_subject_unresolved`, with no request, subject or source, and nothing is sent; a test send of that record is refused with the same code. Health records `webhook_craft_subject_unresolved`.
- **It is never stored in clear:**
  - `data_subject_ref` is HMAC-SHA-256 of the identity with a key derived from the master key for this purpose only (`webhook_craft:subject-key:v1`). It cannot be computed, or reversed by guessing addresses, without the master key.
  - `data_subject_cipher` (new, schema version 5) is the identity encrypted by the vault, bound to the delivery.
  - Key rotation re-encrypts it and re-hashes it under the new key in one fenced statement. Until that is done, lookups try the hashes of both keys.
- **ADR-0026 is amended (D68):** the comment author's email is read only to build this identity. It is still never a field and never part of a payload.

### Export and erasure

- They are registered with WordPress's personal data tools. A request by email finds the guest with that address and, when a user has that address, that user's deliveries too.
- **The export** lists, for each delivery: the time (in the site's time zone), the event, the status, and whether it was a delivery, a replay or a test send. Never the request.
- **The eraser**, in one statement per delivery, on originals, replays and test sends alike:
  - cancels a waiting send (queued or retrying) with `webhook_craft_subject_erased`;
  - clears the frozen request, the subject hash, the encrypted identity and the source type and ID, and replaces the deduplication hash with a random value;
  - keeps flow, revision, trigger, status, times, attempt counts and HTTP codes.
  - A delivery being sent cannot be stopped: if it is retried, the worker finds no request and blocks it for good (`webhook_craft_delivery_request_erased`).
  - It reports that some non-identifying history is kept, and that data already sent cannot be recalled.
- **Races:**
  - A replay locks its original and checks, under the lock, that the request is still there; one that read the request before an erasure writes nothing.
  - A replay committed after the eraser picked its rows, but before it erased the original, carries the subject: the eraser reports done only when none of the subject's deliveries is left, so the next step erases it (D74).
  - A key rotation rewrites a ciphertext only while it is still the one it read, so it cannot restore erased data.
- Without a master key nothing can be looked up, and both tools answer with an error rather than an empty result.
- Neither sends anything.

### Reveal (D38)

- `POST /deliveries/{id}/reveal` with `confirm: true`, for users with both `webhook_craft_view_logs` and `webhook_craft_view_sensitive` (administrators in the MVP).
- It answers with the method, the full URL, the header names and values, the content type, the body (when it is text) and the authentication type. Credentials are never part of a frozen request: they are added when sending and never shown.
- **Audit first:** before decrypting, it writes a row to the new `webhook_craft_reveals` table: delivery ID, user ID and time, never any content. If that write fails, nothing is revealed.
- The audit row is written by one statement that reads the delivery with a shared lock and only while its request is there. A retention purge or an erasure that runs first leaves nothing to audit (the reveal is refused); one that runs after removes or keeps the record with its delivery, so no audit record outlives its delivery (D74).
- The response carries `Cache-Control: no-store, private`. The admin screen asks for confirmation, keeps the request only while it is on screen, and offers to hide it.
- An erased request cannot be revealed (`webhook_craft_delivery_request_erased`, 409).
- Reveal records are deleted with their delivery by the retention purge (ADR-0027). They are a security record of administrators' actions, not data about the delivery's subject, so the exporter and eraser do not touch them.

### Privacy policy text

The plugin suggests text for the site's privacy policy (WordPress's guide): what it sends and keeps, that it can export and erase, and that data already sent to other services cannot be recalled, so the site should list those services.

## Decision (D74)

The product owner chose **B**:
1. the reveal records hold the administrator's user ID, are kept with their delivery and are outside the subject export and erasure;
2. when a subject cannot be read, nothing personal is kept and nothing is sent: a live event records a non-identifying preparation failure, and a test send is refused;
3. a send already in progress at erasure cannot be stopped, and is blocked if retried.

The product owner also directed that extremely rare cases are recorded (in dispatch health, or here) and accepted rather than engineered further. Accepted as such:
- a send already in flight at erasure (point 3);
- a site that loses its master key cannot find or erase delivery data (below);
- a subject that cannot be read at capture loses that one delivery; health counts it.

## Consequences

- The exporter and eraser are bounded: 100 deliveries per step.
- Erasing a delivery makes its event deduplicate no longer: the same event could queue again if it fired again.
- A site that loses its master key cannot export or erase delivery data, as it cannot read it.

## Not in this decision

- Response bodies, which are never stored.
- WP-CLI privacy commands (5C covers `prune`).
