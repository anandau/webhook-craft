# Phase 2 plan: durable standalone delivery

Issue: #3. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). The phase is split into three reviewed checkpoints by decision D11 (2026-12-18). Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources: ARCHITECTURE.md §3, §6.1, §10–§12, §15, §16 B and §17.2; accepted ADR-0002 (master key), ADR-0003 (event capture) and ADR-0004 (outbox and retry); ADR-0014 (compiler). Phase 2 is the first phase that writes to the database. It sends no request to a real endpoint: every test uses fake HTTP and DNS adapters, and no transport is exposed until the 2C safety gates pass.

## Product-owner decisions for Phase 2

| ID | Decision | Choice |
|---|---|---|
| D11 | Checkpoints | 2A storage and vault, 2B capture and request plan, 2C delivery, each reviewed separately |
| D12 | Queue | Bundle `woocommerce/action-scheduler` as a runtime dependency (GPL-3.0-or-later, no transitive runtime dependencies), loaded so it coexists with WooCommerce's copy. Added in 2C, with an ADR that records the evaluation and the shipped size |
| D13 | Key rotation | Previous-key slot: `WEBHOOK_CRAFT_MASTER_KEY` encrypts; optional `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS` only decrypts while records are re-encrypted |
| D14 | Tests | A WordPress integration suite (`phpunit.integration.xml.dist`, `composer test:integration`) that runs in wp-env in a new CI job on WP 6.6 / PHP 8.1 and latest / PHP 8.3. The unit suite and existing checks are unchanged |
| D15 | Lint | `WordPress.DB.DirectDatabaseQuery` excluded only for `src/Infrastructure/Persistence/*` and `tests/Integration/*`; every query still uses `$wpdb->prepare()` with `%i` table placeholders, and the PreparedSQL sniffs stay on |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **2A** Storage and vault | Ordered, locked schema migrations (flows, revisions, credentials); encrypted vault (XChaCha20-Poly1305, context binding, key IDs) and key rotation (D13); flow repository with optimistic locking, encrypted drafts and immutable checksummed revisions; credential vault (write-only secrets, rotation, revocation); flow lifecycle (publish validates against the catalog and credential; enable needs a ready key and a still-valid revision); integration suite and CI job (D14); database schema status on the health screen | Triggers, deliveries, queue, transport, REST, UI editing |
| **2B** Capture and request plan | `wp.post.published` trigger adapter and WordPress post data provider; event sink (per-flow isolation, no HTTP on the source path); request planner (URL policy, headers, serializers for JSON, form and text bodies, exact frozen bytes); delivery table migration; outbox insert with unique per-flow dedupe; preparation-failure records | Scheduling, workers, sending |
| **2C** Delivery | Action Scheduler (D12); worker with atomic claim, lease token, fenced final writes and attempt records; safe transport through `wp_safe_remote_request` with an injected fake in tests; SSRF policy with fake DNS; response classifier and conservative retry (`safe_only` default, `unknown` for ambiguous outcomes); watchdog; delivery history query service; background vault re-encryption batches | REST, UI, replay UI, retention, privacy erasure (Phase 3 and Phase 5) |

## Acceptance criteria

**2A**
- Migrations create InnoDB tables with the documented unique indexes, record `webhook_craft_db_version` only after the tables exist, repeat safely after an interruption, never run twice at once (an expiring lock row), and leave a newer schema untouched. Activation and boot apply pending migrations; the health screen reports `current`, `pending` or `newer`.
- The vault rejects a missing or malformed key, an unknown key ID, a tampered or relabelled ciphertext and a ciphertext moved to another record; it never encrypts without a ready key. Rotation reseals drafts, definitions and credential secrets in bounded, fenced batches; after it, the previous key can be removed. No plaintext URL, token or definition is stored.
- Flow writes are guarded by `lock_version`; a stale write changes nothing. Publishing is one transaction: lock, next revision number, revision insert, active pointer; a failure rolls everything back. Definitions are checksummed and verified on load. Deletes are soft.
- Credentials validate per type (no CR, LF or control characters in header text, no reserved header names); type and public configuration never change; revoked credentials cannot be read or rotated.
- Publishing rejects definitions that fail the authoritative validator, or that reference a missing, revoked or wrongly typed credential. Enabling needs a ready master key and a revision that still validates against the current catalog.
- PHPCS, PHPStan level 8, the unit suite, the JS checks, the new integration jobs and the existing activation matrix pass.

**2B** and **2C** criteria are those of ARCHITECTURE.md §17.2 for their scope (event semantics, dedupe, concurrency, crash windows, retry, SSRF, encryption and redaction). They are detailed in this plan before each checkpoint starts.

## Runtime dependencies

Only `woocommerce/action-scheduler` (D12) is approved, for 2C. Any other runtime dependency needs the product owner's approval first, with an evaluation of alternatives, size, transitive dependencies, licence and maintenance.
