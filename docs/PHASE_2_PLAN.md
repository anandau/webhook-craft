# Phase 2 plan: durable standalone delivery

Issue: #3. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). The phase is split into three reviewed checkpoints by decision D11 (2026-12-18). Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources: ARCHITECTURE.md §3, §6.1, §10–§12, §15, §16 B and §17.2; accepted ADR-0002 (master key), ADR-0003 (event capture) and ADR-0004 (outbox and retry); ADR-0014 (compiler). Phase 2 is the first phase that writes to the database. It sends no request to a real endpoint: every test uses fake HTTP and DNS adapters, and no transport is exposed until the 2C safety gates pass.

## Product-owner decisions for Phase 2

| ID | Decision | Choice |
|---|---|---|
| D11 | Checkpoints | 2A storage and vault, 2B capture and request plan, 2C delivery, each reviewed separately (2C split into 2C and 2D by D22) |
| D12 | Queue | Bundle `woocommerce/action-scheduler` as a runtime dependency (GPL-3.0-or-later, no transitive runtime dependencies), loaded so it coexists with WooCommerce's copy. Added in 2C, with an ADR that records the evaluation and the shipped size |
| D13 | Key rotation | Previous-key slot: `WEBHOOK_CRAFT_MASTER_KEY` encrypts; optional `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS` only decrypts while records are re-encrypted |
| D14 | Tests | A WordPress integration suite (`phpunit.integration.xml.dist`, `composer test:integration`) that runs in wp-env in a new CI job on WP 6.6 / PHP 8.1 and latest / PHP 8.3. The unit suite and existing checks are unchanged |
| D16 | Release zip | The integration test configuration is excluded from the release zip (`.distignore`) |
| D18 | Release zip | The disposable integration environment's configuration (`.wp-env.integration.json`) is also excluded from the release zip |
| D17 | ADR-0015 | Accepted with the corrections of the 2A review (F1–F9): a disposable integration site, checked database results, session-locked and verified migrations, cursor-paged and fenced rotation, checked publishing, revision ownership, idempotent revocation |
| D15 | Lint | `WordPress.DB.DirectDatabaseQuery` excluded only for `src/Infrastructure/Persistence/*` and `tests/Integration/*`; every query still uses `$wpdb->prepare()` with `%i` table placeholders, and the PreparedSQL sniffs stay on |
| D19 | Post types | `wp.post.published` defaults to posts; other types per flow; attachments, revisions and autosaves always excluded |
| D20 | 2B proposal | Detailed 2B criteria and ADR-0016 proposed in the 2B pull request and decided at its first review |
| D22 | 2C split | 2C: scheduler, claim and lease, worker with a fake transport, attempts, classifier and retry, watchdog, history, rotation batches. 2D: the WordPress transport, DNS and SSRF checks with address pinning, the send gate and production wiring |
| D23 | Send gate | Off unless opted in: deliveries are sent only when `wp_get_environment_type()` is `production`, the site matches its recorded origin and `WEBHOOK_CRAFT_OUTBOUND_ENABLED` is true. Otherwise they stay queued (held, not failed) and the health screen says why. Phase 3 adds the UI acknowledgement. Applies when the transport is wired (2D) |
| D24 | Action Scheduler | Required as the Composer package `woocommerce/action-scheduler`, pinned in `composer.lock`, loaded from the plugin's main file so it coexists with WooCommerce's copy |
| D21 | ADR-0016 | Accepted with the 2B review corrections (F1–F4): every enabled flow dispatched in bounded pages, bounded encoded bodies, the receiver-idempotency header checked, query-key collisions rejected at publish |

Later 2A review rounds (F10–F14) are implementation corrections within D17's scope, not new decisions: publishing guarded on its database session, migration steps and the version write guarded on lock ownership (each schema change runs only on a session that holds the lock), full column and index checks, and the publish result built from written values.

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **2A** Storage and vault | Ordered, locked schema migrations (flows, revisions, credentials); encrypted vault (XChaCha20-Poly1305, context binding, key IDs) and key rotation (D13); flow repository with optimistic locking, encrypted drafts and immutable checksummed revisions; credential vault (write-only secrets, rotation, revocation); flow lifecycle (publish validates against the catalog and credential; enable needs a ready key and a still-valid revision); integration suite and CI job (D14); database schema status on the health screen | Triggers, deliveries, queue, transport, REST, UI editing |
| **2B** Capture and request plan | `wp.post.published` trigger adapter and WordPress post data provider; event sink (per-flow isolation, no HTTP on the source path); request planner (URL policy, headers, serializers for JSON, form and text bodies, exact frozen bytes); delivery table migration; outbox insert with unique per-flow dedupe; preparation-failure records | Scheduling, workers, sending |
| **2C** Queue and worker | Action Scheduler (D12, D24); worker with atomic claim, lease token, fenced final writes and attempt records, against a transport contract with a fake in tests; response classifier and conservative retry (`safe_only` default, `unknown` for ambiguous outcomes); watchdog; delivery history query service; background vault re-encryption batches | Real transport, SSRF resolution, send gate and production delivery wiring (2D); REST, UI, replay UI, retention, privacy erasure (Phase 3 and Phase 5) |
| **2D** Transport and gate | Safe transport through `wp_safe_remote_request`; SSRF policy with fake DNS and address pinning; the send gate (D23); production wiring of worker, watchdog and first-attempt scheduling | REST, UI, replay UI, retention, privacy erasure (Phase 3 and Phase 5) |

## Acceptance criteria

**2A**
- Migrations create InnoDB tables with the documented column types and attributes, full-column indexes and binary cipher columns. They raise `webhook_craft_db_version` only after the whole schema is verified, and read it back. They repeat safely after an interruption, never run twice at once (a database session lock, whose ownership guards every step, every schema change and the version write), and leave a newer or unreadable schema version untouched. Activation and boot apply pending migrations; the health screen reports the schema status.
- The vault rejects a missing or malformed key, an unknown key ID, a tampered or relabelled ciphertext and a ciphertext moved to another record; it never encrypts without a ready key. Rotation reseals drafts, definitions and credential secrets in bounded, cursor-paged, fenced batches; an unreadable record never blocks the others, and the previous key can be removed only when a complete scan leaves nothing pending. A failed count is an error, never zero. No plaintext URL, token or definition is stored.
- Flow writes are guarded by `lock_version`; a stale write changes nothing, and a failed query is an error, never a conflict. Publishing is one transaction with every step checked and guarded on its database session, so a statement replayed after a reconnect cannot autocommit: lock, next revision number, revision insert, active pointer; a failure rolls everything back, and a failed commit is reported as uncertain. Definitions are checksummed and verified on load; an active revision must belong to its flow. Deletes are soft.
- Credentials validate per type (no CR, LF or control characters in header text, no reserved header names); type and public configuration never change; revoked credentials cannot be read or rotated, and revocation is idempotent and never reports an active credential.
- Publishing rejects definitions that fail the authoritative validator, or that reference a missing, revoked or wrongly typed credential. Enabling needs a ready master key and a revision that still validates against the current catalog.
- The integration suite runs only on its disposable site and refuses the development site; failure paths are covered by injected database failures and a second connection.
- PHPCS, PHPStan level 8, the unit suite, the JS checks, the new integration jobs and the existing activation matrix pass.

**2B** (proposed in PR #21 per D20; accepted with the round-0 review corrections by D21, with ADR-0016)
- `wp.post.published` fires once for each transition from a status other than `publish` into `publish`, including a republish after a draft, which is a new event. An update of a published post, a draft, a revision, an autosave and an attachment never fire. Post types default to `post` and are set per flow (D19); a flow that does not accept the type writes nothing.
- Post, site and event providers read the stored post in the same request, using raw fields, so no filter or shortcode runs. A deleted post resolves to missing.
- The trigger subscribes only when the schema is current. Dispatch reads only enabled, published, undeleted flows for the trigger, compiles each one in isolation, and never sends HTTP or throws into the WordPress action. Every enabled flow is reached, read in bounded pages, so flows that reject an event never hide a later one. A failure to read the flows, or to write a row, is recorded in dispatch health with a stable code and no content.
- Publishing and planning both apply the static destination policy: https only, no user information or fragment, no local names or non-public IP literals, no repeated query keys. They also apply the header policy: token names, no duplicates, no control characters, reserved names refused, including the idempotency and API-key headers; the receiver-idempotency header itself follows the same rules. Query keys may not repeat or collide with the URL's own keys, checked at publish. Query values are compiled and percent-encoded. JSON, form and text bodies are exact bytes, with fixed content types, and at most 512 KiB once encoded.
- The frozen request (method, URL, headers, content type, base64 body, timeout, authentication type and credential ID, never the secret) is encrypted and bound to its delivery. No plaintext URL is stored, and key rotation reseals it.
- Migration 2 creates the deliveries table of ARCHITECTURE.md §11, and an existing version 1 site upgrades. Each flow and event identity writes one row, under a unique dedupe hash. Concurrent writers leave one row, and the first write wins. Two flows on one event are independent.
- A flow that cannot be prepared (missing data under `error`, a policy violation, an oversized body, a revoked or wrongly typed credential, an unreadable definition) gets a terminal `preparation_failed` row with its code and no request. The other flows still queue.
- PHPCS, PHPStan level 8, the unit suite, the JS checks, the integration jobs and the activation matrix pass.

**2C** (proposed in the 2C pull request with ADR-0017, for decision D25 at its first review)
- Action Scheduler 3.9.3 is bundled through Composer and loaded from the plugin's main file; the plugin uses only its stable `as_*` functions, after `action_scheduler_init`, in group `webhook_craft`. Jobs carry only a delivery ID. A scheduling failure is recorded in health and never fails a delivery. Activation with and without WooCommerce still passes.
- Migration 3 creates the attempts table (unique delivery and attempt number); a version 2 site upgrades with its deliveries kept.
- A claim moves a due, waiting delivery with attempts left to `sending` with a random lease token and inserts its attempt, in one session-guarded transaction committed before any send. Of two concurrent claims exactly one wins. Final writes are fenced on the lease token; a stale writer changes nothing and is recorded in health.
- The worker sends only through the transport contract, with the frozen method, URL, body bytes and timeout, the delivery and event ID headers, the idempotency key only when receiver idempotency is asserted, and authentication from the credential's current secret. Retries send identical bytes after the flow is edited or republished. A disabled or deleted flow cancels, a revoked credential blocks, a closed send gate holds the delivery without an attempt, and an unreadable request is never sent.
- Outcomes follow ADR-0017 §5: 2xx delivered; 3xx and other 4xx failed; 408, 429 and 5xx retried only under `at_least_once` or asserted receiver idempotency; proven not-sent retried; unknown outcomes never resent under `safe_only`; out of attempts, failed or unknown by the last result. Backoff 60/300/900/3600 s with bounded jitter; a valid `Retry-After` is honoured within 1 s–24 h.
- The watchdog turns expired leases into `unknown` (never resent) and reschedules due deliveries, in bounded batches.
- History lists deliveries and attempts with safe columns only: never the request, URL, headers, body or idempotency key.
- Background re-encryption runs only while a previous key is ready, in cursor-resumed batches, and removes itself when nothing is pending.
- No test sends HTTP: integration tests use a fake transport and fail on any WordPress HTTP request. Production registers no delivery or watchdog hook until 2D.
- PHPCS, PHPStan level 8, the unit suite, the JS checks, the integration jobs and the activation matrix pass.

**2D** criteria are those of ARCHITECTURE.md §17.2 for transport and SSRF (resolution-time checks, address pinning, no redirects, TLS verification, bounded responses) and D23. They are detailed in this plan before the checkpoint starts.

## Runtime dependencies

Only `woocommerce/action-scheduler` (D12, D24) is approved; it is added in 2C at 3.9.3, the last line that supports the WordPress 6.6 floor (ADR-0017 §2). Any other runtime dependency needs the product owner's approval first, with an evaluation of alternatives, size, transitive dependencies, licence and maintenance.
