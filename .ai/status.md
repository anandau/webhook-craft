# Status: Webhook Craft

_Last updated: 2026-12-17 by Claude (after the PR #14 merge)_

## Now
- **Milestone:** Phase 1: typed data transformation and payload compiler (issue #2, open)
- **Active task:** none. Checkpoint 1A and its post-merge fix are merged.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions. Flow JSON cannot create such references.

## Next step
- Product owner: decide whether checkpoint 1B starts (D2 requires a separate start approval) and record it in `.ai/policy.md`.
- When 1B implements `collection.first`/`collection.last`, they must declare `returns_missing: true` (PR #14 review note).

## Open decisions
- Start of checkpoint 1B (needs a product-owner approval; `.ai/policy.md` still lists 1B and 1C as not authorized, and only the product owner updates it).

## Recently done
- 2026-12-17 PR #14 merged (`3399893`, approved by Codex in round 2): flow-wide missing-value policy in static type inference, `TransformerDefinition::returns_missing`.
- 2026-12-17 Records for checkpoint 1A merged (PR #13).
- 2026-12-17 Checkpoint 1A merged (PR #11, `58b8beb`). D1 (A), D2 (A) and D3 (B) recorded on PR #11.

## Notes for the next session
- `.ai/policy.md` still describes 1A as "in progress as PR #11". Only the product owner edits that file.
- No local PHP or Docker daemon. PHP tests can run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; CI stays authoritative for PHPCS, PHPStan and PHPUnit.
