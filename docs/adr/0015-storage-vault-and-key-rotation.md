# ADR-0015: Storage, vault and key rotation (checkpoint 2A)

- Status: **Proposed**. It records product-owner decisions D13 (rotation), D14 (integration tests) and D15 (database sniffs), given 2026-12-18 before implementation. The design details below need acceptance.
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
3. `VaultRotation` reseals drafts, definitions and credential secrets with the new key:
   - in bounded batches, in ID order;
   - each update is fenced on the old ciphertext, so a concurrent write is never overwritten;
   - content, checksums and lock versions do not change;
   - a record no configured key can decrypt is counted and left alone.
4. When nothing is pending, the previous key can be removed.

In 2A the rotation service and its pending counts exist. 2C runs it in background batches through Action Scheduler. Until then, it has no trigger in production.

### 3. Schema and migrations

- The tables follow ARCHITECTURE.md §11. 2A adds `flows`, `flow_revisions` and `credentials`. The deliveries and attempts tables arrive in 2B and 2C as later migrations, with the code that uses them.
  - `credentials.key_version` holds the key ID used for the secret.
  - `flow_revisions.schema_version` is a small integer.
- Migrations are ordered. Each one is applied with dbDelta, its tables are verified, and only then is `webhook_craft_db_version` raised. An interrupted step repeats safely.
- **Lock.** An expiring row (`webhook_craft_migration_lock`, 300 s) is inserted with `INSERT IGNORE` straight into the options table, so only one concurrent migrator wins. `add_option()` is not atomic for this. A stale lock is deleted first.
- A schema newer than the code is never touched. Activation and boot apply pending migrations, and the health screen shows `current`, `pending` or `newer`. Persistence and delivery code must check for `current` before use (2B and 2C).

### 4. Flows and revisions

- **Optimistic locking.** Every write names the `lock_version` it read. A stale version is `webhook_craft_flow_conflict`, and nothing is written.
- **Publishing** runs as one transaction:
  1. a guarded lock bump;
  2. `MAX(revision_no) + 1 … FOR UPDATE`;
  3. the revision insert;
  4. the active-revision pointer.

  Any failure rolls everything back.
- **Revisions are insert-only.** Each holds canonical JSON, the compact `JsonSerializer::for_configuration()` form. Its SHA-256 checksum is verified on every load (`webhook_craft_revision_corrupt`) and never exposed. A plain hash, rather than a keyed one, keeps checksums stable across key rotation; it is stored next to ciphertext that is far too large to guess.
- **Deleting is soft.** The flow is disabled and hidden, and its revisions stay for history.
- **Lifecycle.**
  - Publishing validates with the authoritative validator. When authentication is not `none`, the credential reference must be the UUID of an active credential of the same type (`webhook_craft_credential_unavailable` at `/destination/authentication/credential`).
  - Enabling needs a ready master key and an active revision that still validates now, against the current catalog and credentials.
  - Drafts must be JSON objects within the configuration limits. The draft validator is Phase 3.

### 5. Credentials

- **Types** (ARCHITECTURE.md §10): `bearer` `{token}`, `basic` `{username, password}`, and `api_key_header` with a public `{header}` and a secret `{value}`.
- **Secret values** are 1–4096 bytes:
  - header text is visible ASCII and inner spaces only, so no CR, LF or control characters;
  - Basic parts are UTF-8 without control characters, and the username has no colon.
- **Header names** are RFC 7230 tokens and never reserved. Reserved names cover authentication, hop-by-hop and transport-managed headers, plus the plugin's own identifiers.
- **Changes.** Type and public configuration never change. Rotating the secret is allowed, and queued retries use the rotated secret, as §10 intends. Revocation is permanent and blocks reading the secret.

### 6. Tests and lint (decisions D14 and D15)

- The integration suite loads WordPress inside wp-env and refuses to run unless the environment type is `local` or `development`. It uses synthetic keys only.
- `WordPress.DB.DirectDatabaseQuery` is excluded only for the persistence layer and the integration tests: the plugin's own tables are always read fresh. Every query uses `prepare()` with `%i` table placeholders, and the PreparedSQL sniffs stay on everywhere.
- Exceptions follow the D5 pattern: stable codes built by factories (`PersistenceException::raise()`, `VaultException::raise()`, `FlowPublishException::raise()`). There are no suppressions.

## Consequences

- A database backup is useless without the master key. Rotation needs both keys configured until it completes, and the operator documentation says so.
- A plain SHA-256 checksum allows equality checks between revisions with access to the database; it reveals nothing about content that is not already there.
- The integration suite only runs in CI and in wp-env, not in the pure unit run.
