# Status: Webhook Craft

_Last updated: 2026-12-17 by Claude (workflow setup)_

## Now
- **Milestone:** Phase 1: typed data transformation and payload compiler (issue #2)
- **Active task:** checkpoint 1A. Branch `feature/phase-1-core-engine`, PR #11 (draft)
- **State:** awaiting independent review. No Codex review of PR #11 exists yet under this workflow; the earlier orchestrator review was simulated.
- **Head:** `b8f3d78b805e13b8a502b31c6b1cd672d30c4686` (all 6 required checks passed)

## Next step
- Codex, in a checkout of `feature/phase-1-core-engine`: run `$ai-review 11`.

## Open decisions
- Prepared but not yet posted on PR #11:
  - **D1:** accept ADR-0011 and ADR-0012, and ADR-0010's direction for 1B, plus the register and decision-log records;
  - **D2:** the 1A/1B/1C checkpoint plan;
  - **D3:** the narrow PHPCS and PHPStan exceptions.
- Source: `ai-dev-orchestrator/docs/decisions/webhook-craft-pr11.md`.

## Recently done
- 2026-12-16 Phase 0 accepted (PR #10).
- 2026-12-17 AI workflow set up (this file, `.ai/project.md`, `.ai/policy.md`, PR template, `AGENTS.md` workflow section).

## Notes for the next session
- PR #11's branch predates `.ai/`. The skills read these files from `origin/main` once this setup is merged. Until then, read them from the setup PR's branch.
