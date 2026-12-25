# Status: Webhook Craft

_Last updated: 2026-12-25 by Claude (admin UX redesign part 4, round 1)_

## Now
- **Milestone:** Core beta (Phases 0–6) complete: 6C merged 2026-12-24 (PR #47, `445eed4`); issue #7 closed. Phase 7 (issue #8) is paused: its plan draft is parked on the local branch `docs/8-phase-7-plan` (not pushed); D93–D97 not yet asked.
- **Active task:** Admin UX redesign (issue #48). Part 1 (flows list) merged as PR #49 (`82155d0`). Part 2a (editor shell) merged as PR #50 (`b57a9a3`). Part 2b (section contents) merged as PR #51 (`b2d8e8a`). Part 3 (add-flow wizard) merged as PR #52 (`68a11e9`). Part 4 (formatting drawer): branch `feat/48-ux-format-drawer`, draft PR #53 (round 1), the last part.
- **Product-owner decision (2026-12-25):** the formatting drawer shows each step's value for synthetic samples only; with a real record, only the type. Recorded in PR #53 as decision D100 (A): the ADR-0014 §5 amendment and decision log row D18.
- **CI:** GitHub Actions on the exact head is required.
- **Follow-ups:** The admin menu still uses the `dashicons-randomize` icon (`src/Admin/AdminPage.php`); WordPress 7.2 deprecates Dashicons, to be replaced once the 7.2 menu-icon guidance is confirmed. Before the repository goes private again: fix the GitHub payment method and set a budget. Before any WordPress.org submission (not authorized): confirm the `wpvibes` contributor username; decide whether the zip ships `composer.json`.

## Next step
- Codex reviews PR #53 once CI passes; the product owner merges. That completes issue #48.

## Open decisions
- None.

## Recently done
- 2026-12-25 PR #53 round 1: D100: A recorded; the drawer shows only results of the current preview (F1) and keeps the results of steps before a mismatch (F2).
- 2026-12-25 Redesign part 4 handed over (round 0, PR #53): payload field drawer, per-step sample values (synthetic only), grouped step picker, mismatch fix.
- 2026-12-25 Redesign part 3 merged (PR #52, `68a11e9`) after the round-1 Codex review approved `57dd3ea`; CI 28/28.
- 2026-12-25 PR #52 round 1: a field ticked or unticked while the sample check runs keeps that choice (F1); after a failed publish or enable, the done screen shows the state read back, or says it is unknown (F2).
- 2026-12-25 Redesign part 3 handed over (round 0, PR #52): add-flow wizard, starter examples, `POST /flows` with an optional definition.
- 2026-12-25 Redesign part 2b merged (PR #51, `b2d8e8a`) after the round-1 Codex review approved `0d64bde`; CI 28/28.
- 2026-12-25 PR #51 round 1: the conditions set aside for "every event" are kept by the editor, so leaving the section or the JSON view no longer loses them (F1).
- 2026-12-25 Redesign part 2b handed over (round 0, PR #51): trigger card and picker, every-event or matching-events choice, payload field cards.
- 2026-12-25 Redesign part 2a merged (PR #50, `b57a9a3`) after the round-3 Codex review approved `2704f39`; CI 28/28.
- 2026-12-25 PR #50 round 3: the browser test scans the revisions list, the read-only revision and the discard dialog (F3).
- 2026-12-25 PR #50 round 2: each section's name is its title and summary, and the status chip's name holds its text, so axe's label-content-name-mismatch passes (F2).
- 2026-12-25 PR #50 round 1: a discard that succeeded is kept when reading the live version fails; Reload only reads again, and saving, publishing and the switch wait for it (F1).
- 2026-12-25 Redesign part 2a handed over (round 0, PR #50): editor header bar, status chip, sections with summaries, review edits, read-only revisions, discard; D99 (`@wordpress/icons`).
- 2026-12-25 Redesign part 1 merged (PR #49, `82155d0`) after the round-1 Codex review approved `df28267`; CI 28/28.
- 2026-12-25 PR #49 round 1: D98: A recorded; delivery totals no longer called "sent" (F1); unreadable history shows Unknown (F2).
- 2026-12-25 Redesign part 1 handed over (round 0, PR #49): flows list with tabs and counts, last delivery, duplicate; drafts equal to the published revision no longer kept.
- 2026-12-25 Phase 6 complete: PR #47 merged (`445eed4`), issue #7 closed; redesign previews approved (issue #48).
- 2026-12-24 PR #47 round 1: D91: A, D92: A; agent guide states what read tools return (F1); tests for beta gaps 1–8; the registry refuses an entry that froze it while registering.
- 2026-12-24 6C handed over (round 0, PR #47): MCP switch, MCP Adapter job, hostile-input tests, `docs/AGENT_ACCESS.md`, core beta review recorded in `docs/IMPLEMENTATION_STATUS.md`; notice and flow-builder spacing fixed.
