# Status: Webhook Craft

_Last updated: 2026-12-25 by Claude (admin UX redesign part 2a, round 3)_

## Now
- **Milestone:** Core beta (Phases 0–6) complete: 6C merged 2026-12-24 (PR #47, `445eed4`); issue #7 closed. Phase 7 (issue #8) is paused: its plan draft is parked on the local branch `docs/8-phase-7-plan` (not pushed); D93–D97 not yet asked.
- **Active task:** Admin UX redesign (issue #48). Part 1 (flows list) merged as PR #49 (`82155d0`). Part 2a (flow editor shell): branch `feat/48-ux-flow-editor`, draft PR #50, round 3 (the last automatic round); D99 (`@wordpress/icons`) recorded. Then 2b (section contents), 3 (add-flow wizard) and 4 (field formatting), one at a time.
- **Product-owner decision (2026-12-25):** the formatting drawer shows each step's value for synthetic samples only; with a real record, only the type (amends ADR-0014 D8; recorded in part 4).
- **CI:** GitHub Actions on the exact head is required.
- **Follow-ups:** The admin menu still uses the `dashicons-randomize` icon (`src/Admin/AdminPage.php`); WordPress 7.2 deprecates Dashicons, to be replaced once the 7.2 menu-icon guidance is confirmed. Before the repository goes private again: fix the GitHub payment method and set a budget. Before any WordPress.org submission (not authorized): confirm the `wpvibes` contributor username; decide whether the zip ships `composer.json`.

## Next step
- Codex reviews PR #50 round 3; the product owner merges. Then part 2b.

## Open decisions
- None.

## Recently done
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
- 2026-12-24 Checkpoint 6B merged (PR #45, `ffc374e`) after the round-1 Codex review approved `9ab3b82`.
- 2026-12-24 PR #45 round 1: URL and email segments withheld in agent issue locations (F1); withheld object keys never collide with kept placeholder-like keys (F2); CI 25/25 on `8393010`.
- 2026-12-24 6B handed over (round 0, PR #45) after `main` was merged in; CI 25/25 on `86bc44f`.
- 2026-12-24 Usability fixes merged (PR #46, `ca0ed0e`) after the round-2 Codex review approved `f9bcc3a`; CI 25/25; `main` merged into 6B.
- 2026-12-24 PR #46 round 2: the credential insert itself checks the name lock and the name, so a statement replayed after a reconnect stores nothing (F3); CI 25/25 on `7042530`.
- 2026-12-24 PR #46 round 1: null any-value options kept (F1); badge count cached as an array across requests (F2); credential creates serialized by a session lock, `webhook_craft_credential_busy` (F3); walkthrough video delivered; CI 25/25 on `4d44b83`.
- 2026-12-24 PR #46 handed over (round 0): 29 of 31 findings fixed (UX-29 no change, UX-30 for the 6C docs); three browser-test updates for the new editor; CI 25/25 on `b685b73`.
- 2026-12-24 Usability fixes PR #46 opened: D87 (separate PR now), D88 (access stays admin-only; role-editor docs), D89 (new `order.billing.phone_e164` field), D90 (video narration with edge-tts Emma).
- 2026-12-23 Usability test on a local dummy site: 31 findings (report artifact); 6B draft PR #45 opened, ADR-0030 accepted (D85: A, D86: A).
- 2026-12-23 Checkpoint 6A merged (PR #44, `a96f054`) after the round-2 Codex review approved `6e76546`; CI 25/25.
- 2026-12-23 PR #44 round 2: transform-data withholds outputs that hold a URL or email, even the agent's own (F3, product owner: option A); CI 25/25.
- 2026-12-23 PR #44 round 1: agent previews read nothing from the site and answer without URLs or emails (F1); expired agent audit rows drain in continued passes (F2); two CLI reconcile tests fixed (deliveries queued at the fixed 2026-12-16 test date expired at the real-clock claim); CI 25/25.
- 2026-12-23 6A handed over (round 0, PR #44): eight discovery tools on WordPress 6.9+, off by default, audited, 60-per-minute quota, schema v6; D83: A (ADR-0029 accepted); D84 withdrawn (function_exists guards instead of ignore comments); CI 25/25.
- 2026-12-22 Phase 6 plan merged (PR #43).
- 2026-12-22 PR #43 round 3: refusal deduplication removed; each refused call writes its own audit row (round-2 F1).
- 2026-12-22 PR #43 round 2: quota charged once per call in the execute callback (F1); error table per channel (F2); D81 amended by the product owner (F3: B, calls refused for invalid input before plugin code runs are not audited).
- 2026-12-22 PR #43 round 1: D77–D82: A (product owner); F1 (rate limit counted atomically in a database table, fails closed) and F2 (audit coverage and error codes as core reports them on 6.9–7.2; a pinned WordPress 6.9 integration job) fixed in the plan.
- 2026-12-22 Phase 6 plan drafted (PR #43): 6A abilities adapter (discovery, validation, transform, synthetic preview), 6B read/draft/log tools, 6C MCP opt-in and the core beta review; D77–D82 requested.
- 2026-12-22 Checkpoint 5D merged (PR #42, `d3d892b`) after the round-1 Codex review approved `5e6ebb6`; CI 24/24. Phase 5 complete.
- 2026-12-22 PR #42 round 1: release job activates once with no fallback (cause: wp-env-mounted WooCommerce 11.4.1; now installed by WP-CLI); readme delivery semantics per §11.3 and ADR-0004.
- 2026-12-22 5D handed over (round 0, PR #42): release zip script, install-from-zip CI with smoke test and Plugin Check 2.2.0 (0 errors after D76: A), LICENSE, readme.txt, OPERATIONS, COMPATIBILITY, PLUGIN_CHECK docs.
- 2026-12-21 Checkpoint 5C merged (PR #41, `4842834`) after the round-1 Codex review approved `f13fef6`.
- 2026-12-21 PR #41 round 1: reconcile failures fail the command with partial counts (F1); all 8 health queries observed and bounded (F2); CI 20/20.
- 2026-12-21 5C handed over (round 0, PR #41): WP-CLI, diagnostics download, bounded-query tests, PERFORMANCE.md (capture overhead again, DataViews measurement), 6.6 button warning fixed; D75: A (WP-CLI stubs, dev only); CI 20/20.
- 2026-12-21 Checkpoint 5B merged (PR #40, `50d974e`) after the round-1 Codex review approved `2650fc2`.
- 2026-12-21 PR #40 round 1: eraser done only when nothing is left (F1); unreadable subject keeps nothing personal and sends nothing (F2); reveal audit cannot outlive its delivery (F3); ADR-0028 accepted; CI 20/20.
- 2026-12-21 D74: B (product owner): ADR-0028 with F1–F3 corrected; extremely rare cases logged and accepted.
- 2026-12-21 5B handed over (round 0, PR #40): data subjects (HMAC + encrypted identity, schema v5), WordPress exporter and eraser, erased requests never replayed/revealed/sent, audited reveal, privacy policy text; ADR-0028 proposed (D74); CI 20/20.
- 2026-12-21 Checkpoint 5A merged (PR #39, `af1c896`) after the round-3 Codex review approved `faba683`.
- 2026-12-21 PR #39 round 3: expired-delivery count in health limited to the retention window in its query (D73); CI 20/20.
- 2026-12-21 D73: A (product owner): one more round after the round-2 review of `c91b016` (changes_required, F5 window).
- 2026-12-21 PR #39 round 2: F4 (replay row written only on the session holding the lock) and F5 (expired waiting deliveries counted from the outbox, over the retention period) fixed per D72; CI 20/20.
- 2026-12-21 D72 (product owner): F4: A, F5: A. Round-1 Codex review of `a241380`: changes_required with F4, F5.
- 2026-12-21 PR #39 round 1: F1 (expiry at the claim), F2 (replay and purge serialized), F3 (bounded family reads) fixed; D71: B corrections applied (strict 200 batch, cursor, oversized families reported); ADR-0027 accepted with corrections; CI 20/20.
- 2026-12-21 D71: B (product owner). Round-0 Codex review of `196d76b`: decision_required with F1–F3.
- 2026-12-21 5A handed over (round 0, PR #39): retention settings, expiring waiting work, whole-family purge (F1), uninstall opt-in, Data card, ADR-0027 proposed (D71); CI 20/20 (one browser-test login timeout on WP latest passed on re-run).
- 2026-12-21 Phase 5 plan merged (PR #38, `6266c83`) after the round-1 Codex review approved `514e16d`.
- 2026-12-21 D66: A, D67: A, D68: B, D69: A, D70: A (Phase 5 plan); round-0 review findings F1–F3 fixed in the plan.
- 2026-12-21 D65 docs merged (PR #37, `78bbe8b`) after Codex approved; Phase 5 plan drafted.
- 2026-12-21 D65: no live-site pilot (product owner). Docs no longer name a pilot store or require a live pilot; the provider-questions doc is removed. Issue #5 closed with its evidence.
- 2026-12-21 Checkpoint 4D merged (PR #36, `08e7846`) after the round-1 Codex review approved `109821a`; CI 20/20. Phase 4 complete.
- 2026-12-21 D64: A (ADR-0026 accepted). The round-0 Codex review of `b0072a1` found no findings (decision_required only).
- 2026-12-20 4D handed over (round 0): `wp.post.updated`, `wp.user.registered`, `wp.comment.approved`, user and comment fields and samples, ADR-0026 proposed (D64); CI 20/20.
- 2026-12-20 Checkpoint 4C merged (PR #35, `5dfd0c4`) after the round-2 Codex review approved `b8fe0bb`; CI 20/20.
- 2026-12-20 PR #35 round 2: F3 fixed (the WooCommerce integration job's matrix restored as on main; round 1 had duplicated two of its cells). Round 1 was approved at `e143e72` with F3 as non-blocking.
- 2026-12-20 PR #35 round 1: F1 (checkout browser tests in all four D55 cells: 9.0 and latest, HPOS on and off) and F2 (axe scans of the flow list, Add flow dialog and Destination tab) fixed; D63: A (checkout site config excluded from releases).
- 2026-12-20 4C handed over (round 0): checkout browser tests (7 per cell; WooCommerce 9.0 HPOS off, latest HPOS on), the pilot payload built and previewed in the editor, status selectors, a provider-questions doc (removed 2026-12-21, D65). Found and fixed: block orders on WooCommerce 9.0 queued nothing; preview warning text; keyboard scrolling of the payload.
- 2026-12-20 Checkpoint 4B merged (PR #34, `c7b12fb`) after the round-1 Codex review approved `a1f1933`; CI 16/16.
- 2026-12-20 PR #34 round 1: F1 fixed (real-order samples need permission to edit that order; denied orders are not listed and are refused for previews and test sends). D59 approved, D60: A, D61: A (ADR-0025 accepted with corrections), D62: A.
- 2026-12-20 4B handed over (round 0): WooCommerce adapter, five order triggers, 39 order fields, real-order samples, HPOS and checkout-blocks compatibility, ADR-0025 proposed; WooCommerce suite green on 9.0 and 11.4.1 with HPOS on and off; one-flow capture p95 9–16 ms (`docs/PERFORMANCE.md`).
- 2026-12-20 Checkpoint 4A merged (PR #33, `da70efc`) after the round-1 Codex review approved `c833b04`; CI 13/13.
- 2026-12-20 PR #33 round 1: F1 fixed (`script`/`style` only as whole tag names); D57: B1 (phone alone needs mbstring or iconv; refused with `webhook_craft_phone_unavailable`, reported in health, CI checks under `php -n`); D58 (CI checks the shipped files; zip and Plugin Check in Phase 5). ADR-0024 accepted with corrections.
- 2026-12-20 4A handed over (round 0): 16 transformers completing §8, `phone.normalize` on the prefixed library (D54), ADR-0024 proposed; Phase 4 plan merged (PR #32, `f5ea5a5`).
- 2026-12-20 PR #32 round 1: F1 fixed (4B measures capture overhead: one-flow, 10-line p95 against the 100 ms target, and a 10-flow, 100-line profile).
- 2026-12-20 Phase 4 plan drafted: checkpoints 4A–4D; D53 (WordPress triggers in 4D), D54 (libphonenumber-for-php-lite 9.0.45, prefixed with Strauss), D55 (WooCommerce 9.0 and latest, HPOS on and off), D56 (real browser checkout tests). Issue #4 closed.
- 2026-12-20 Checkpoint 3D2 merged (PR #31, `23ed0e6`) after the round-1 Codex review approved `d1a4624`. Phase 3 complete.
- 2026-12-20 PR #31 round 1: F1 (every dialog and panel scanned) and F2 (every credential answer and field checked for the secrets) fixed; D52: A, ADR-0023 accepted with corrections (Claude+Codex under the PO's delegation); CI 13/13.
- 2026-12-20 3D2 handed over (round 0): 9 Playwright tests with axe scans, green on WP 6.6 and latest; D48–D50 (PO), D51 (Claude+Codex under the PO's delegation); PR #28 (D44) merged as `08dded1`.
- 2026-12-20 Checkpoint 3D1 merged (PR #30, `562b913`) after the round-2 Codex review approved `68f8812`; 177 Jest, 174 integration tests; CI 8/8.
- 2026-12-20 D47: all admin dates in the WordPress site timezone (never the browser's). PR #30 round 2: F4 fixed with it; 177 Jest tests.
- 2026-12-19 PR #30 round 1: F1 (test sends name the confirmed revision; another is a 409, nothing queued), F2 (confirmation reads the published revision and host when it opens) and F3 (any field edit drops the preview and its marks) fixed; 172 Jest, 173 integration tests; CI 8/8.
- 2026-12-19 D46: 3D split in two (3D1 operations screens and preview steps; 3D2 Playwright browser tests). 3D1 handed over (round 0); 169 Jest tests.
- 2026-12-19 Checkpoint 3C2 merged (PR #29, `67a8108`) after the round-2 Codex review approved `3a69e96`; 139 Jest tests; local CI matrix 8/8 passed under D45.
- 2026-12-19 PR #29 round 2: F4 fixed (line breaks kept in text values, templates and text options, such as a join separator); 139 Jest tests.
- 2026-12-19 PR #29 round 1: F1 (null kept when a fixed value's type is set to null) and F2 (empty text kept for required transformer options, such as an empty replacement) fixed with regression tests; 137 Jest tests; implementation status updated.
- 2026-12-19 3C2 handed over (round 0): conditions and payload builders with type-filtered transformers and comparisons; 135 Jest tests; local CI matrix under D45.
- 2026-12-19 D44 (CI cost) and D45 (temporary local-CI rule during the Actions billing outage) recorded on PR #28; local matrix 8/8 passed at `546b927`.
- 2026-12-19 Checkpoint 3C1 merged (PR #27, `46cef5b`) after the round-2 Codex review approved `c5e070f`; 112 Jest tests, 172 integration tests green.
- 2026-12-19 PR #27 round 2: F8 fixed (-0 refused in whole-number fields); 112 Jest tests.
- 2026-12-19 PR #27 round 1: F1–F7 fixed (per-field drafts, publish blocked by text that is not accepted, leave guard, name kept, list order); 110 Jest tests; CI 8/8 green.
- 2026-12-19 D42: A (ADR-0022 accepted; DataViews 22.3.1 bundled). D43: 3C split into 3C1 and 3C2. 3C1 handed over on PR #27 (round 0); CI 8/8 green, 172 integration tests.
- 2026-12-19 Checkpoint 3B2 recorded complete on main (`5a6876e`).
- 2026-12-19 Checkpoint 3B2 merged (PR #26, `1bb20ff`) after the round-1 Codex review approved `35ff3ce`; ADR-0021 accepted with corrections (D41 B, option 1); 169 integration tests green.
- 2026-12-19 D41: B with option 1 (ADR-0021 accepted with corrections). Round 1 fixes F1–F3 of the 3B2 round-0 review; 169 integration tests green.
- 2026-12-19 Checkpoint 3B1 merged (PR #25, `1c9c931`) after the round-1 Codex review approved `8d86b34`; ADR-0020 accepted with corrections (D40 B); 155 integration tests green.
- 2026-12-19 D40: B (ADR-0020 accepted with corrections). Round 1 fixes F1–F2 of the 3B1 round-0 review.
- 2026-12-19 Phase 3 decisions D36–D39 given (pause holds and resume is a review; test sends from the active revision under the same gate; reveal deferred to Phase 5; 3B split).
- 2026-12-18 Checkpoint 3A merged (PR #24, `f0908cf`) after the round-1 Codex review approved `d4a507f`; ADR-0019 accepted with corrections (D35 B); 145 integration tests green.
- 2026-12-18 D35: B (ADR-0019 accepted with corrections). Round 1 fixes F1–F3 of the round-0 review.
- 2026-12-18 Phase 3 decisions D31–D34 given (four checkpoints; Playwright; bundle DataViews after an evaluation ADR; WordPress floor stays 6.6). Checkpoint 3A PR #24 opened.
- 2026-12-18 Checkpoint 2D merged (PR #23, `f901e79`) after the round-2 Codex review approved `723ceb1`; ADR-0018 accepted with corrections (D30 B); 126 integration tests green. Phase 2 complete. Live-endpoint pinning test still needed before any live traffic.
- 2026-12-18 Checkpoint 2C merged (PR #22, `8a141d7`) after the round-2 Codex review approved `2b7eff1`; ADR-0017 accepted with corrections (D25 B); 100 integration tests green.
- 2026-12-18 Checkpoint 2B merged (PR #21, `1523c6a`) after the round-1 Codex review approved `58dcbfb`.
- 2026-12-18 Checkpoint 2A merged (PR #20, `e396fca`) after the round-3 Codex review approved `a6480c9`.
- 2026-12-18 Phase 2 decisions D11–D15 given by the product owner.
- 2026-12-17 Checkpoint 1C merged (PR #18, `8ee14c8`). Phase 1 complete.

## Notes for the next session
- Phases 2–8 are authorized (`.ai/policy.md`); each checkpoint still stops for review.
- After each handover, Claude launches the Codex review itself and reports the verdict; the product owner still decides and merges.
- No local PHP. PHPCS runs under `@php-wasm/node`; PHPStan and PHPUnit (unit and integration) run in the `wp-env-webhook-craft-mcp` CLI container on the `wcux` colima VM (WP 6.6.2, PHP 8.1; agent-tool group excluded). Remove leftover `*@example.test` users before an integration run there. CI on GitHub is authoritative.
