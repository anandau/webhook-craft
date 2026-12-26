# Status: Webhook Craft

_Last updated: 2026-12-26 (after the alpha release)_

## Now
- **Milestone:** Core beta (Phases 0–6) and the admin UX redesign (issue #48, PRs #49–#53, `6622511`) are complete. Phase 7 (issue #8): 7A, 7B and 7C merged (PR #56, `01087de`); D97 still open, so issue #8 stays open.
- **Active task:** None. Alpha 0.1.0-alpha.1 released to the team (issue #57 closed).
- **CI:** GitHub Actions on the exact head is required; a WordPress 7.0 integration job is added (D93).
- **Follow-ups:** The admin menu still uses the `dashicons-randomize` icon (`src/Admin/AdminPage.php`); WordPress 7.2 deprecates Dashicons, to be replaced once the 7.2 menu-icon guidance is confirmed. Before the repository goes private again: fix the GitHub payment method and set a budget. Before any WordPress.org submission (not authorized): confirm the `wpvibes` contributor username; decide whether the zip ships `composer.json`.

## Next step
- D97: the product owner connects a real AI provider on the local site (port 8896); Claude then runs Create with AI and Ask AI with made-up data and records the result. Then issue #8 (Phase 7) can be closed. Alpha feedback arrives through the team's channel.

## Open decisions
- None.

## Recently done
- 2026-12-26 Alpha 0.1.0-alpha.1 released: PR #58 merged (`c115dc2`), tag `v0.1.0-alpha.1` CI passed, zip shared privately; issue #57 closed. Claude Code references removed from GitHub PRs, issues and comments.
- 2026-12-26 Alpha round 1: CI runs in full on `v*` tag pushes, so the tag builds its own release-zip (review F1).
- 2026-12-26 D103: alpha plan chosen (private zip, test sites only, team channel, AI experimental); issue #57.
- 2026-12-26 Phase 7C merged (PR #56, `01087de`).
- 2026-12-26 Phase 7C round 1: disclosure wording corrected (request and typed text sent as typed; a retry may be billed).
- 2026-12-26 Phase 7C handed over (round 0, PR #56): hostile-input tests, AI disclosure, `docs/AI_ASSISTANT.md`, launch candidate review.
- 2026-12-26 Phase 7B merged (PR #55, `1812959`).
- 2026-12-26 Phase 7B round 1: Apply saves the draft at the proposal's lock (D102: A); review shows every step setting.
- 2026-12-26 Phase 7B handed over (round 0, PR #55): Create with AI, Ask AI on a field, review and apply; browser tests with an in-memory provider.
- 2026-12-26 Phase 7A merged (PR #54, `fd275c8`).
- 2026-12-26 Phase 7A round 1 handed over: review findings F1–F3 fixed, offline test of the real AI Client adapter added; CI green.
- 2026-12-26 D101: A: ADR-0032 accepted.
- 2026-12-25 Phase 7A handed over (round 0, PR #54): AI Client adapter, availability, switch and Settings card, `POST /ai/proposals`, schema v7 request log and hourly limit, WordPress 7.0 CI job.
- 2026-12-25 Phase 7 plan decided: D93–D97 all A.
- 2026-12-25 Admin UX redesign complete: part 4 merged (PR #53, `6622511`); issue #48 closed.
- 2026-12-25 Redesign part 3 merged (PR #52, `68a11e9`).
- 2026-12-25 Redesign part 2b merged (PR #51, `b2d8e8a`).
- 2026-12-25 Redesign part 2a merged (PR #50, `b57a9a3`).
- 2026-12-25 Redesign part 1 merged (PR #49, `82155d0`).
- 2026-12-25 Phase 6 complete: PR #47 merged (`445eed4`), issue #7 closed.
