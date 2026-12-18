# ADR-0015: Storage, vault and key rotation (checkpoint 2A)

- Status: **Accepted with corrections** (product-owner decision D17: B, 2026-12-18, PR #20). It records decisions D13 (rotation), D14 (integration tests) and D15 (database sniffs). The corrections for Codex review findings F1–F9 (review of `869cfb5`) F10–F13 (review of `4d7dbf6`) and F11's remaining window (review of `b317197`) are folded into sections 2–7. They are implementation corrections within D17's scope. Decisions D16 and D18 keep the integration test configuration out of the release zip.
- Date: 2026-12-18
- Relates to: ARCHITECTURE.md §11, §12 and §15; ADR-0002 (master key, rotation deferred to Phase 2); `docs/PHASE_2_PLAN.md` checkpoint 2A.

## Context

Phase 2 is the first phase that stores data. ARCHITECTURE.md fixes the tables, the requirement for authenticated encryption with context binding and an external key, and the migration rules. It leaves open the ciphertext format, how rotation works, how migrations are locked, and how definitions are checked for integrity.

## Decision

### 1. Vault

- **Algorithm.** XChaCha20-Poly1305 (IETF) through the sodium API, with a random 24-byte nonce per record. WordPress bundles sodium_compat, so it works without the sodium extension; it is faster with it.
- **Format.** `wcv1.<key id>.<base64url(nonce || ciphertext)>`. The prefix versions the format.
- **Keys.** A master key is never used directly. Each configured key yields an encryption key, `BLAKE2b(key = master, message = "webhook_craft:vault-key:v1", 32 bytes)`, and a public key ID, `hex(BLAKE2b(key = master, message = "webhook_craft:key-id:v1", 16 bytes))`, 32 hex characters; 16 bytes is the shortest output native libsodium allows. The ID tells keys apart and reveals nothing about them.
- **Context binding.** The associated data is the format, the key ID and the record's context: `flow:<uuid>:draft`, `flow:<uuid>:revision:<n>`, or `credential:<uuid>:secret`. A ciphertext copied to another record, column or key ID fails authentication.
- **Fail closed.** No ready key (`webhook_craft_vault_unavailable`), a malformed value (`…_malformed`), an unknown key ID (`…_key_unknown`) and failed authentication (`…_decrypt_failed`) are exceptions with stable codes and no content.
- **Wiping.** Key material is wiped with `sodium_memzero` when the extension is loaded. sodium_compat cannot wipe memory and throws from that function, so without the extension the variable is only cleared. This also fixes the Phase 0 readiness check, which called it whenever the function existed.

### 2. Key rotation (decision D13)

1. Set the new key as `WEBHOOK_CRAFT_MASTER_KEY` and the old key as `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS`. Each can be a constant or an environment variable, like the current key.
2. New records use the new key. Existing records still decrypt with the previous key.
3. `VaultRotation::reseal_batch( $limit, $cursor )` reseals drafts, definitions and credential secrets with the new key:
   - **bounded:** at most `$limit` record IDs per column are read, then each record on its own;
   - **cursor-paged:** each column resumes after the last ID the previous batch scanned. A record that no configured key can decrypt is counted as `failed`, stays pending, and never blocks the records after it. A batch reports `complete` when every column has been scanned to the end (F7);
   - **fenced:** a record is replaced only if its ciphertext is still, byte for byte, the one that was read. Otherwise it is counted as `skipped`. A credential's ciphertext and key ID change in the same statement (F8);
   - content, checksums and lock versions do not change.
4. **Retiring the previous key.** Remove it only when a full scan is `complete` and `pending()` reports zero for every column.
   - A failed count or batch query is `webhook_craft_database_error`, never a zero count (F2).
   - A record that stays pending, for example an unreadable one, keeps the previous key needed until it is repaired or deleted.

In 2A the rotation service and its pending counts exist. 2C runs it in background batches through Action Scheduler. Until then, it has no trigger in production.

### 3. Schema and migrations

- **Tables.** They follow ARCHITECTURE.md §11. 2A adds `flows`, `flow_revisions` and `credentials`. The deliveries and attempts tables arrive in 2B and 2C as later migrations, with the code that uses them.
  - `credentials.key_version` holds the key ID used for the secret.
  - `flow_revisions.schema_version` is a small integer.
  - Ciphertext columns are `LONGTEXT CHARACTER SET ascii COLLATE ascii_bin`, so comparisons and prefix matches are byte for byte.
- **Lock (F6).** The migrator holds a database session lock (`GET_LOCK`) for its whole run. The lock is named for the database and table prefix.
  - The server releases it when the connection ends. It never expires while its owner is alive, and only its owner can release it.
  - So a slow migrator can neither be overtaken nor release a successor's lock.
  - Under the lock, the stored version is read again from the database, not the option cache.
  - **Lost sessions (F11).** wpdb reconnects after "server has gone away", and the new session does not hold the lock. So ownership (`IS_USED_LOCK(name) = CONNECTION_ID()`) is checked before each step. The version write is a single statement guarded on that ownership and on the previous stored version. A migrator that lost its lock cannot advance the version, and its successor keeps its own lock.
  - **Schema changes under the lock (F11).** dbDelta only works out the changes. A `query` filter, active only while dbDelta runs, takes each statement that would write and returns an empty query, so dbDelta's connection runs nothing. The migrator runs the change itself: it prepares it as a statement of its own session (`PREPARE`), checks ownership, then runs `EXECUTE`. Prepared statements belong to their session. A replayed `PREPARE` lands on a new session and fails the ownership check, and a replayed `EXECUTE` finds no statement. Either way the run stops, so no change is made without the lock, and the next run repeats the step under a fresh lock.
- **Steps (F5, F12).** Each migration is applied with dbDelta. Then every table is checked against `Schema::expected()`:
  - InnoDB;
  - every column's data type, character length, sign, nullability and auto-increment;
  - the binary cipher columns;
  - every index with its uniqueness, its column order and full columns (no prefix lengths, which dbDelta ignores).

  Only then is `webhook_craft_db_version` raised, by the guarded write above, and read back from the database.
  - Any failure stops the run with the previous version recorded, so the next attempt repeats the step.
- **Status.** A schema newer than the code (`newer`) or an unreadable stored version (`unknown`) is never touched.
  - Activation and boot apply pending migrations. The health screen shows the status.
  - Persistence and delivery code must check for `current` before use (2B and 2C).

### 4. Flows and revisions

- **Optimistic locking.** Every write names the `lock_version` it read. A stale version is `webhook_craft_flow_conflict`, and nothing is written. A failed query is `webhook_craft_database_error`, never a conflict or "not found".
- **Publishing (F3, F10, F13)** runs as one transaction, and every step is checked:
  1. `START TRANSACTION`; if it fails, nothing is written;
  2. a guarded lock bump;
  3. `MAX(revision_no) + 1 … FOR UPDATE`, which must return an integer;
  4. the revision insert;
  5. the active-revision pointer, guarded on the new lock version, which must change exactly one row;
  6. `COMMIT`.

  A failed step rolls back. A failed `COMMIT` is `webhook_craft_commit_uncertain`: the outcome is then unknown, and the caller must read the flow again before retrying. The unique `(flow_id, revision_no)` index is the last guard against duplicate numbers.

  - **Reconnection (F10).** wpdb reconnects and replays a statement when the server has gone away, and a replayed statement would run on a new session, outside the transaction, and autocommit. So the session ID is read before `START TRANSACTION` and checked after it. Every write is guarded in SQL on that session (`CONNECTION_ID() = <id>`; the insert is `INSERT … SELECT … WHERE CONNECTION_ID() = <id>`), so a replayed write changes nothing and is reported as `webhook_craft_database_error`. A `COMMIT` that ran on another session is `webhook_craft_commit_uncertain`.
  - **The result (F13)** is built from the values written, not read back after `COMMIT`, so a committed publish is never reported as a failure.
- **Revisions are insert-only.** Each holds canonical JSON, the compact `JsonSerializer::for_configuration()` form. Its SHA-256 checksum is verified on every load (`webhook_craft_revision_corrupt`) and never exposed. A plain hash, rather than a keyed one, keeps checksums stable across key rotation; it is stored next to ciphertext that is far too large to guess.
- **Ownership (F9).** A flow's active revision must belong to that flow; this is checked before anything is decrypted (`webhook_craft_revision_mismatch`).
- **Deleting is soft.** The flow is disabled and hidden, and its revisions stay for history.
- **Lifecycle.**
  - Publishing validates with the authoritative validator. When authentication is not `none`, the credential reference must be the UUID of an active credential of the same type (`webhook_craft_credential_unavailable` at `/destination/authentication/credential`).
  - Enabling needs a ready master key and an active revision of the same flow that still validates now, against the current catalog and credentials.
  - Drafts must be JSON objects within the configuration limits. The draft validator is Phase 3.

### 5. Credentials

- **Types** (ARCHITECTURE.md §10): `bearer` `{token}`, `basic` `{username, password}`, and `api_key_header` with a public `{header}` and a secret `{value}`.
- **Secret values** are 1–4096 bytes:
  - header text is visible ASCII and inner spaces only, so no CR, LF or control characters;
  - Basic parts are UTF-8 without control characters, and the username has no colon.
- **Header names** are RFC 7230 tokens and never reserved. Reserved names cover authentication, hop-by-hop and transport-managed headers, plus the plugin's own identifiers.
- **Changes.** Type and public configuration never change. Rotating the secret is allowed, and queued retries use the rotated secret, as §10 intends.
- **Revocation (F4)** is permanent and blocks reading the secret.
  - Revoking a revoked credential succeeds and keeps the first revocation time.
  - `revoke()` never returns an active record: a failed write is `webhook_craft_database_error`.
  - A failed rotation or secret read is a database error, never "revoked".

### 6. Database errors

`Persistence\Database` checks every `wpdb` result. A failed query (`false`, or a set `last_error`) is `webhook_craft_database_error`, and an aggregate must be a non-negative integer. No message carries SQL, database error text or content.

### 7. Tests and lint (decisions D14, D15 and D17)

- **A disposable site (F1).** The integration suite runs only in its own wp-env environment, `.wp-env.integration.json`, which has its own containers and database. The bootstrap refuses any site that does not define `WEBHOOK_CRAFT_INTEGRATION_SITE` as true in a `local` environment, before a single test runs, so the normal development site is never touched.
  - CI also runs the suite against the development environment and checks that it refuses and leaves a sentinel row intact.
  - The suite uses synthetic keys only.
- **Failure paths.** A second database connection (`tests/Integration/Connection`) injects failed queries and acts in the middle of an operation. It covers failed counts, reads and writes, each publish step, revocation, lock contention between connections, competing publishes, and concurrent secret changes during rotation.
- **Lint.** `WordPress.DB.DirectDatabaseQuery` is excluded only for the persistence layer and the integration tests: the plugin's own tables are always read fresh. Every query uses `prepare()` with `%i` table placeholders, and the PreparedSQL sniffs stay on everywhere.
- **Exceptions** follow the D5 pattern: stable codes built by factories or literal codes (`PersistenceException::raise()`, `VaultException::raise()`, `FlowPublishException::raise()`). There are no suppressions.

## Consequences

- A database backup is useless without the master key. Rotation needs both keys configured until it completes, and the operator documentation says so.
- A plain SHA-256 checksum allows equality checks between revisions with access to the database; it reveals nothing about content that is not already there.
- The integration suite only runs in CI and in its own wp-env environment, not in the pure unit run.
- A failed `COMMIT` leaves the caller to reconcile by reading the flow again; the outcome is reported, never guessed.
