# Status: Webhook Craft

_Last updated: 2026-12-18 by Claude (checkpoint 2C round 2 handed over for review)_

## Now
- **Milestone:** Phase 2: durable standalone delivery (issue #3), in checkpoints 2A, 2B, 2C and 2D (`docs/PHASE_2_PLAN.md`; 2C/2D split by D22)
- **Active task:** checkpoint 2C (queue, worker, retry, watchdog), PR #22 (draft), round 2 of 3; CI green; no CI-fix attempts used.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions.

## Next step
- Reviewer: Codex reviews PR #22 at the round-2 head (`$ai-review 22`).

## Open decisions
- None. D22–D25 are recorded on PR #22 (D25: B, ADR-0017 accepted with the round-0 corrections).

## Recently done
- 2026-12-18 2C round 2 (`69dc109`): round-1 finding F2 fixed (JSON objects no longer pass for header lists); 100 integration tests green.
- 2026-12-18 2C round 1 (`2f67e37`): review findings F1–F6 fixed (credential bound to the encrypted request, strict decoding, deactivation cleanup, rotation health, DB-failure tests, completed rotation stays stopped); 99 integration tests green.
- 2026-12-18 Checkpoint 2C implemented (PR #22): Action Scheduler 3.9.3 via Composer (D24), attempts table (schema 3), claim/lease/fenced finish, worker with fake transport, classifier and retry, watchdog, safe history, background re-encryption; 87 integration tests green.
- 2026-12-18 Checkpoint 2B merged (PR #21, `1523c6a`) after the round-1 Codex review approved `58dcbfb`.
- 2026-12-18 Checkpoint 2A merged (PR #20, `e396fca`) after the round-3 Codex review approved `a6480c9`.
- 2026-12-18 Phase 2 decisions D11–D15 given by the product owner.
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`). Phase 1 complete.

## Notes for the next session
- Phases 2–8 are authorized (`.ai/policy.md`); each checkpoint still stops for review.
- After each handover, Claude launches the Codex review itself and reports the verdict; the product owner still decides and merges.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm. php-wasm has no ext-sodium, so the local vault tests use sodium_compat. CI is authoritative, and the integration suite runs only there.
