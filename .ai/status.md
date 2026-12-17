# Status: Webhook Craft

_Last updated: 2026-12-17 by Claude (checkpoint 1C merged; Phase 1 complete)_

## Now
- **Milestone:** Phase 1: typed data transformation and payload compiler (issue #2, open)
- **Active task:** none. Phase 1 is complete (checkpoints 1A, 1B and 1C merged) and stops for review.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions. Flow JSON cannot create such references.

## Next step
- Product owner: review Phase 1, close issue #2 if satisfied, and decide whether to authorize Phase 2 (durable standalone vertical slice).

## Open decisions
- None. D7–D10 are recorded on PR #18.

## Recently done
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`) after the round-2 Codex review approved `dcc68c3`. Phase 1 complete.
- 2026-12-17 PR #18 round 2: Codex findings F7 (rounded decimals charged to the data budget) and F8 (ADR-0014 size wording) addressed.
- 2026-12-17 PR #18 round 1: Codex findings F1–F6 addressed; ADR-0014 accepted with corrections (D9 B); WP-CLI memory limit raised in the latest activation job (D10 A).
- 2026-12-17 Checkpoint 1C implemented (PR #18): flow and node compiler, policies, map/filter, redacted trace; the pilot fixture compiles byte for byte with the expected trace.
- 2026-12-17 Checkpoint 1B merged (PR #16, `4526269`) after the round-2 Codex review approved `ca3b64a`.
- 2026-12-17 PR #16 round 2: Codex findings F9 (string inputs bounded before transformers) and F10 (null-only template tokens rejected) addressed.
- 2026-12-17 PR #16 round 1: Codex findings F1–F8 addressed; ADR-0013 accepted (D4).
- 2026-12-17 Checkpoint 1B implemented (PR #16). `phone.normalize` deferred to Phase 4 by product-owner decision A; runtime dependency policy added to the Phase 1 plan.
- 2026-12-17 PR #14 merged (`3399893`): flow-wide missing-value policy in static type inference, `TransformerDefinition::returns_missing`.
- 2026-12-17 Checkpoint 1A merged (PR #11, `58b8beb`). D1 (A), D2 (A) and D3 (B) recorded on PR #11.

## Notes for the next session
- Phase 1 is complete. Phases 2–8 are not authorized.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm (PHPCS needs `Generic.PHP.Syntax` excluded locally); the locked PHPUnit 10.5.67 phar also runs there. CI stays authoritative.
