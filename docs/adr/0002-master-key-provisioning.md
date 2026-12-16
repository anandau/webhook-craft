# ADR-0002: Master key provisioning

- Status: Accepted 2026-12-16 as part of the Phase 0 architectural baseline (final review of PR #10 at `70d7899`). Phase 0 implements only the readiness check. Key rotation is deferred to Phase 2.
- Date: 2026-12-16

## Context

Destination URLs, drafts, request plans and credentials must be encrypted at rest (ARCHITECTURE.md §11, §12). The key must live outside the database, and there must be no insecure fallback.

## Decision

- The key comes from `WEBHOOK_CRAFT_MASTER_KEY`: a PHP constant (for example in `wp-config.php`) or, if no constant is defined, an environment variable. It is 32 random bytes, base64 encoded. Example generation: `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`.
- There is no fallback to WordPress salts, no key generated into the database, and no key written next to the ciphertext.
- Phase 0 ships `MasterKeyReadiness`, which classifies the configured value as `ready`, `missing` or `malformed` and shows only that status on the health screen. The value is never shown, logged or sent to the browser. Decoded bytes are wiped with `sodium_memzero` where available.
- Encryption itself (libsodium secretbox or AEAD, a random nonce for each record, a key version, context binding) is **Phase 2**. While no key is ready, live flow activation stays blocked.

## Open questions

- Rotation UX: a key-version list (for example `WEBHOOK_CRAFT_MASTER_KEYS` holding versioned keys) versus a single key plus a re-encryption command. **Addressed in Phase 2**, together with the vault, because rotation depends on the ciphertext format (key version, context binding).
- A lower-friction provisioning option for managed hosts before commercial launch (§19).
- Backup and restore documentation: a database backup is useless without the external key.

## Accepted decisions

1. Preserve external master-key provisioning (constant or environment variable, no database or salt fallback) for the MVP.
2. Address key rotation during Phase 2.
