# Status: Webhook Craft

_Last updated: 2026-12-17 by Claude (PR #14 round 2 handover)_

## Now
- **Milestone:** Phase 1: typed data transformation and payload compiler (issue #2, open)
- **Active task:** 1A post-merge fix. Branch `fix/flow-missing-policy-type-inference`, PR #14 (draft): the flow-wide `missing_value_policy` in static type inference ([r4958852717](https://github.com/anandau/webhook-craft/pull/11#discussion_r4958852717)).
- **State:** correction round 2 of 3 pushed (F2: missing through transform chains; F3: single length-checked template parse). Awaiting Codex review.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions. Flow JSON cannot create such references.

## Next step
- Codex: run `$ai-review 14` on the new head. Then the product owner merges PR #14.
- Checkpoint 1B starts only after the product owner approves its start (D2). Recommended: merge PR #14 first.

## Open decisions
- Start of checkpoint 1B (needs a product-owner approval; `.ai/policy.md` still lists 1B and 1C as not authorized, and only the product owner updates it).

## Recently done
- 2026-12-17 PR #14 round 2: `TransformerDefinition::returns_missing`, missing tracked through transform chains, the second template parse removed.
- 2026-12-17 Records for checkpoint 1A merged (PR #13).
- 2026-12-17 Checkpoint 1A merged (PR #11, `58b8beb`). D1 (A), D2 (A) and D3 (B) recorded on PR #11.

## Notes for the next session
- `.ai/policy.md` still describes 1A as "in progress as PR #11". Only the product owner edits that file.
- No local PHP or Docker daemon. PHP tests can run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; CI stays authoritative for PHPCS, PHPStan and PHPUnit.
