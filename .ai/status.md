# Status: Webhook Craft

_Last updated: 2026-12-18 by Claude (checkpoint 2D in review)_

## Now
- **Milestone:** Phase 2: durable standalone delivery (issue #3), in checkpoints 2A, 2B, 2C and 2D (`docs/PHASE_2_PLAN.md`; 2C/2D split by D22)
- **Active task:** checkpoint 2D (transport, SSRF checks, send gate, production wiring), draft PR #23, round 2 (F1 environment proxies; F3 fail-safe resume hold). Required checks are confirmed per head in the handover.
- **Other follow-up:** low-priority note from the PR #11 round-3 review: references retained by trusted PHP extensions.

## Next step
- Reviewer: Codex reviews round 2 of PR #23 at its head (Claude launches it). Then the product owner merges if approved.

## Open decisions
- None. D26–D30 recorded on PR #23 (D30: B, ADR-0018 accepted with corrections).

## Recently done
- 2026-12-18 Checkpoint 2D opened as PR #23; D26–D28 given, D29 delegated and agreed by Claude and Codex (one inline cURL ignore, pin fails closed); round-0 review found F1 (proxy environment variables); D30: B; fixed in round 1; round-1 review found F3 (resume hold could be skipped), fixed in round 2, 126 integration tests green at `f6f1e9b`.
- 2026-12-18 Checkpoint 2C merged (PR #22, `8a141d7`) after the round-2 Codex review approved `2b7eff1`; ADR-0017 accepted with corrections (D25 B); 100 integration tests green.
- 2026-12-18 Checkpoint 2B merged (PR #21, `1523c6a`) after the round-1 Codex review approved `58dcbfb`.
- 2026-12-18 Checkpoint 2A merged (PR #20, `e396fca`) after the round-3 Codex review approved `a6480c9`.
- 2026-12-18 Phase 2 decisions D11–D15 given by the product owner.
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`). Phase 1 complete.

## Notes for the next session
- Phases 2–8 are authorized (`.ai/policy.md`); each checkpoint still stops for review.
- After each handover, Claude launches the Codex review itself and reports the verdict; the product owner still decides and merges.
- No local PHP or Docker daemon. PHP tests run under `@php-wasm/node` (PHP 8.1/8.4) with a small PHPUnit shim; PHPStan and PHPCS also run under php-wasm. php-wasm has no ext-sodium, so the local vault tests use sodium_compat. CI is authoritative, and the integration suite runs only there.
