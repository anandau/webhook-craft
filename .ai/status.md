# Status: Webhook Craft

_Last updated: 2026-12-18 by Claude (checkpoint 2B round 1 handed over for review)_

## Now
- **Milestone:** Phase 2: durable standalone delivery (issue #3), in checkpoints 2A, 2B and 2C (`docs/PHASE_2_PLAN.md`)
- **Active task:** checkpoint 2B (capture and request plan), PR #21 (draft), round 1 of 3; CI green; no CI-fix attempts used in this round.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions.

## Next step
- Reviewer: Codex reviews PR #21 at the round-1 head (`$ai-review 21`). Then the product owner merges if approved.

## Open decisions
- None. D19–D21 are recorded on PR #21 (D21 B: ADR-0016 accepted with the round-0 corrections).

## Recently done
- 2026-12-18 PR #21 round 1: Codex findings F1–F4 addressed (every enabled flow dispatched in bounded pages, bounded encoded bodies, receiver-idempotency header checked, query-key collisions rejected at publish); D21 B applied.
- 2026-12-18 Checkpoint 2B implemented: `wp.post.published` trigger and providers, isolated dispatch with no HTTP, URL/header/body policies and request planner, encrypted frozen requests, deliveries table and per-flow dedupe outbox, preparation-failure rows.
- 2026-12-18 Checkpoint 2A merged (PR #20, `e396fca`) after the round-3 Codex review approved `a6480c9`.
- 2026-12-18 PR #20 rounds 1–3: Codex findings F1–F14 addressed; D16–D18 recorded; 45 integration tests.
- 2026-12-18 Checkpoint 2A implemented (PR #20): migrations, vault and key rotation, flow and credential repositories, flow lifecycle, integration suite.
- 2026-12-18 Phase 2 decisions D11–D15 given by the product owner (checkpoints, Action Scheduler, previous-key rotation, integration suite, scoped database sniff exclusion).
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`). Phase 1 complete.

## Notes for the next session
- Phases 2–8 are authorized (`.ai/policy.md`); each checkpoint still stops for review.
- After each handover, Claude launches the Codex review itself and reports the verdict; the product owner still decides and merges.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm. php-wasm has no ext-sodium, so the local vault tests use sodium_compat. CI is authoritative, and the integration suite runs only there.
