# Status: Webhook Craft

_Last updated: 2026-12-18 by Claude (checkpoint 2A round 3 handed over for review)_

## Now
- **Milestone:** Phase 2: durable standalone delivery (issue #3), in checkpoints 2A, 2B and 2C (`docs/PHASE_2_PLAN.md`)
- **Active task:** checkpoint 2A (storage and vault). PR #20 (draft), round 3 of 3 (the last automatic round); CI green; no CI-fix attempts used in this round.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions.

## Next step
- Reviewer: run `$ai-review 20` in Codex on the round-3 head. Any further findings need the product owner's direction (round limit reached).

## Open decisions
- None. D11–D18 are recorded on PR #20 (D16 A and D18 A: release-zip exclusions; D17 B: ADR-0015 accepted with corrections).

## Recently done
- 2026-12-18 PR #20 round 3: F11 remaining window closed (each schema change prepared on the lock-owning session, then executed); F14 D17 attribution corrected; 45 integration tests.
- 2026-12-18 PR #20 round 2: Codex findings F10–F13 addressed (session-guarded publish writes, lock ownership on every migration step and the version write, column attribute and index prefix checks, publish result built from written values); D18 recorded; 44 integration tests.
- 2026-12-18 PR #20 round 1: Codex findings F1–F9 addressed (disposable integration site, checked database results, session-locked and verified migrations, cursor-paged fenced rotation, checked publishing, revision ownership, idempotent revocation); D16 and D17 applied; 39 integration tests.
- 2026-12-18 Checkpoint 2A implemented (PR #20): migrations, vault and key rotation, flow and credential repositories, flow lifecycle, integration suite (23 tests on WP 6.6/PHP 8.1 and latest/PHP 8.3).
- 2026-12-18 Phase 2 decisions D11–D15 given by the product owner (checkpoints, Action Scheduler, previous-key rotation, integration suite, scoped database sniff exclusion).
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`) after the round-2 Codex review approved `dcc68c3`. Phase 1 complete.
- 2026-12-17 PR #18 round 2: Codex findings F7 (rounded decimals charged to the data budget) and F8 (ADR-0014 size wording) addressed.
- 2026-12-17 PR #18 round 1: Codex findings F1–F6 addressed; ADR-0014 accepted with corrections (D9 B); WP-CLI memory limit raised in the latest activation job (D10 A).
- 2026-12-17 Checkpoint 1C implemented (PR #18): flow and node compiler, policies, map/filter, redacted trace; the pilot fixture compiles byte for byte with the expected trace.
- 2026-12-17 Checkpoint 1B merged (PR #16, `4526269`) after the round-2 Codex review approved `ca3b64a`.
- 2026-12-17 PR #16 round 2: Codex findings F9 (string inputs bounded before transformers) and F10 (null-only template tokens rejected) addressed.

## Notes for the next session
- Phases 2–8 are authorized (`.ai/policy.md`); each checkpoint still stops for review.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm. php-wasm has no ext-sodium, so the local vault tests use sodium_compat, which is looser than native libsodium (it accepted an 8-byte BLAKE2b output). CI is authoritative, and the integration suite runs only there.
