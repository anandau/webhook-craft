# Status: Webhook Craft

_Last updated: 2026-12-17 by Claude (checkpoint 1B round-2 handover)_

## Now
- **Milestone:** Phase 1: typed data transformation and payload compiler (issue #2, open)
- **Active task:** checkpoint 1B (transformers, templates, conditions), PR #16 (draft), branch `feature/phase-1b-transformers-conditions`.
- **Round:** 2 of 3 (Codex review of `1bec7a1` addressed).
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions. Flow JSON cannot create such references.

## Next step
- Reviewer: run `$ai-review 16` in Codex on the new head.

## Open decisions
- None. D4 (A), D5 (C) and D6 (A) were recorded on PR #16.

## Recently done
- 2026-12-17 PR #16 round 2: Codex findings F9 (string inputs bounded before transformers) and F10 (null-only template tokens rejected) addressed.
- 2026-12-17 PR #16 round 1: Codex findings F1–F8 addressed; ADR-0013 accepted (D4).
- 2026-12-17 Checkpoint 1B implemented (PR #16). `phone.normalize` deferred to Phase 4 by product-owner decision A; runtime dependency policy added to the Phase 1 plan.
- 2026-12-17 PR #14 merged (`3399893`): flow-wide missing-value policy in static type inference, `TransformerDefinition::returns_missing`.
- 2026-12-17 Checkpoint 1A merged (PR #11, `58b8beb`). D1 (A), D2 (A) and D3 (B) recorded on PR #11.

## Notes for the next session
- Checkpoint 1C is not authorized.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm (PHPCS needs `Generic.PHP.Syntax` excluded locally); the locked PHPUnit 10.5.67 phar also runs there. CI stays authoritative.
