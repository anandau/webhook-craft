# Implementation status

Status (18 December 2026): **Phase 0 is complete and accepted** (PR #10, ADR-0001 to ADR-0009). **Phase 1 checkpoint 1A is complete: the round-3 Codex review approved `09aa81c`, and PR #11 was squash-merged as `58b8beb` on 17 December 2026.** Codex findings F2–F16 were addressed and product-owner decisions D1–D3 applied. The post-merge finding (flow-wide missing-value policy in type inference) was fixed in PR #14. **Checkpoint 1B is complete: the round-2 Codex review approved `ca3b64a`, and PR #16 was squash-merged as `4526269` on 17 December 2026**; Codex findings F1–F10 were addressed and product-owner decisions D4–D6 applied; `phone.normalize` moved to Phase 4 by product-owner decision. **Checkpoint 1C is complete: the round-2 Codex review approved `dcc68c3`, and PR #18 was squash-merged as `8ee14c8` on 17 December 2026**; Codex findings F1–F8 were addressed and product-owner decisions D7 and D8 settle missing condition operands and the trace, D9 accepts ADR-0014 with the Codex corrections, and D10 raises the WP-CLI memory limit in the latest activation job. **Phase 1 is complete.** Phase 2 (issue #3) is in progress in four checkpoints (`docs/PHASE_2_PLAN.md`; 2C split into 2C and 2D by D22). **Checkpoint 2A (storage and vault) is complete: the round-3 Codex review approved `a6480c9`, and PR #20 was squash-merged as `e396fca` on 18 December 2026.** **Checkpoint 2B (capture and request plan) is complete: the round-1 Codex review approved `58dcbfb`, and PR #21 was squash-merged as `1523c6a` on 18 December 2026** (ADR-0016 accepted with corrections, D21 B). **Checkpoint 2C (queue and worker) is complete: the round-2 Codex review approved `2b7eff1`, and PR #22 was squash-merged as `8a141d7` on 18 December 2026** (ADR-0017 accepted with corrections, D25 B). **Checkpoint 2D (transport, SSRF checks, send gate) is complete: the round-2 Codex review approved `723ceb1`, and PR #23 was squash-merged as `f901e79` on 18 December 2026** (ADR-0018 accepted with corrections, D30 B; findings F1 environment proxies and F3 fail-safe resume hold addressed). **Phase 2 is complete.** Nothing is deployed; deliveries are sent only from an opted-in production site (D23).

- [x] Phase 0: Foundation (complete; accepted 2026-12-16; PR #10; closes issue #1)
- [x] Phase 1: Core engine (complete 2026-12-17; plan: `docs/PHASE_1_PLAN.md`)
  - [x] 1A: data resolution, validation, strict JSON, serialization, evaluation context (approved in round 3, merged through PR #11 as `58b8beb`)
  - [x] 1B: transformers, templates, conditions (approved in round 2, merged through PR #16 as `4526269`; ADR-0013 accepted)
  - [x] 1C: payload compilation, iteration, trace, end-to-end fixture (approved in round 2, merged through PR #18 as `8ee14c8`; ADR-0014 accepted with corrections, D9)
- [x] Phase 2: Durable standalone vertical slice (plan: `docs/PHASE_2_PLAN.md`)
  - [x] 2A: storage, vault, key rotation, flow and credential repositories (approved in round 3, merged through PR #20 as `e396fca`; ADR-0015 accepted with corrections, D17)
  - [x] 2B: capture and request plan (approved in round 1, merged through PR #21 as `1523c6a`; ADR-0016 accepted with corrections, D21)
  - [x] 2C: queue, worker, retry, watchdog, history, rotation batches (approved in round 2, merged through PR #22 as `8a141d7`; ADR-0017 accepted with corrections, D25)
  - [x] 2D: WordPress transport, SSRF resolution checks, send gate (D23), production delivery wiring (approved in round 2, merged through PR #23 as `f901e79`; ADR-0018 accepted with corrections, D30)
- [x] Phase 3: React admin (plan: `docs/PHASE_3_PLAN.md`; complete 2026-12-20)
  - [x] 3A REST core (complete 2026-12-18; PR #24; ADR-0019 accepted with corrections, D35 B)
  - [x] 3B1 REST operations: credentials, settings, health (complete 2026-12-19; PR #25; ADR-0020 accepted with corrections, D40 B)
  - [x] 3B2 REST operations: deliveries, replay, test sends (complete 2026-12-19; PR #26; ADR-0021 accepted with corrections, D41 B option 1)
  - [x] 3C1 Editor frame: admin shell, flows list, editor tabs, preview (PR #27, `46cef5b`; ADR-0022 accepted, D42 A; split D43)
  - [x] 3C2 Visual builders for conditions and payload (PR #29, `67a8108`; D43)
  - [x] 3D1 Operations UI: deliveries, test sends, credentials, sending and health, preview steps (PR #30, `562b913`; split D46; site-timezone dates D47)
  - [x] 3D2 Browser tests (Playwright, D32) and real-browser checks (PR #31, `23ed0e6`; split D46; D48–D52; ADR-0023 accepted with corrections)
- [x] Phase 4: WooCommerce pilot (plan: `docs/PHASE_4_PLAN.md`; D53–D56; complete 2026-12-21)
  - [x] 4A Converter catalog, with `phone.normalize` (D54, D57, D58; ADR-0024 accepted with corrections; PR #33, `da70efc`)
  - [x] 4B WooCommerce adapter: order fields, triggers, HPOS (D55; ADR-0025 accepted with corrections, D61; D59, D60, D62; capture overhead in `docs/PERFORMANCE.md`; PR #34, `c7b12fb`)
  - [x] 4C Checkout browser tests and pilot payload (D56, D63; PR #35, `5dfd0c4`)
  - [x] 4D WordPress triggers: post updated, user registered, comment approved (D53, D64; ADR-0026 accepted; PR #36, `08e7846`)
- [x] Phase 5: Hardening (plan: `docs/PHASE_5_PLAN.md`; D66–D70; PR #38, `6266c83`)
  - [x] 5A Retention, uninstall and settings (D67, D71–D73; ADR-0027 accepted with corrections; PR #39, `af1c896`)
  - [x] 5B Privacy exporter and eraser, and delivery reveal (D68, D38, D74; ADR-0028 accepted with corrections; PR #40, `50d974e`)
  - [x] 5C Operations and scale: WP-CLI, diagnostic export, bounded queries (D69, D75; PR #41, `4842834`)
  - [x] 5D Release readiness: zip, LICENSE, readme.txt, Plugin Check (D70, D76; PR #42, `d3d892b`)
- [x] Phase 6: Agent-ready core beta (plan: `docs/PHASE_6_PLAN.md`; D77–D82; PR #43, `f6f9899`)
  - [x] 6A Abilities adapter: discovery and synthetic preview tools, switches, quota and audit (ADR-0029 accepted, D83: A; PR #44, `a96f054`)
  - [x] 6B Read, draft and log tools (ADR-0030 accepted, D85: A, D86: A; PR #45, `ffc374e`)
  - [x] Usability fixes from the 2026-12-23 test on a dummy site (31 findings; D87–D90; PR #46, `ca0ed0e`)
  - [x] 6C MCP switch, MCP Adapter test job, hostile-input tests, agent access guide and the core beta review (ADR-0031 accepted, D91: A; D92: A; PR #47, `445eed4`)
- [x] Admin UX redesign (issue #48; D98–D100; PRs #49–#53, `6622511`)
- [ ] Phase 7: AI-assisted launch (plan: `docs/PHASE_7_PLAN.md`; D93–D97)
  - [x] 7A Proposal service: AI Client adapter, availability, settings switch, request log and hourly limit, `POST /ai/proposals` (ADR-0032 accepted, D101: A; PR #54, `fd275c8`)
  - [x] 7B Admin assistant: Create with AI, Ask AI on a field, review and Apply to draft (D102: A; PR #55, `1812959`)
  - [ ] 7C Hardening, privacy and readme disclosure, the real-provider try (D97) and the launch candidate review (in review)
- [ ] Phase 8: Expansion (separately approved)

## Alpha 0.1.0-alpha.1 (issue #57, in review)

- Version 0.1.0-alpha.1 in the plugin header, the version constant, the readme stable tag and `package.json`. `tools/build-zip.sh` accepts a pre-release suffix such as `-alpha.1`.
- Tester guide: `docs/ALPHA_TESTING.md` (install, master key, sending on a test site, a public HTTPS test receiver, 14 test scenarios, known limitations, reporting).
- Decision D103 (log row D20): the zip is shared privately, testing uses test sites with made-up data only, reports go to the team's channel, and the AI assistant is experimental. D97 is still open.
- CI runs on `v*` tag pushes, always in full: the D44 tree-reuse gate applies to branch pushes only, and GitHub does not apply path filters to tags. After merge, with the product owner's OK: push tag `v0.1.0-alpha.1` on main; the `release-zip` artifact of that tag's CI run is the alpha zip.

## Phase 7, checkpoint 7C: what exists (merged, PR #56)

- **Hostile input** (`AiAssistantTest`): instructions in the request text, in a draft's typed payload text and in catalog labels and descriptions stay inside their prompt block (each block opens and closes once; no `<system>` tag gets through) and are sent as data. A model that "obeys" them by proposing a destination with an `Authorization` header, a query address, a credential and an address in a literal gets all of it removed with warnings; no flow, delivery or credential is written, the draft's lock version and definition are unchanged, and no request is sent. A model request has no tools member at all. The flow name is not sent.
- **Hostile output:** a reply too deep (70 levels), with more than 20,000 values, with an integer beyond the safe range, with a duplicate member, an extra member (such as `tool_calls`), two objects, a candidate that is not a string, is a list, or is not JSON (including PHP code), or notes that are not strings, gets one corrective retry and then `webhook_craft_ai_output_invalid`; the reply is never echoed. Unknown trigger, field and transformer IDs and code-like text are validation problems and plain strings, never run; an address in a transformer option is removed.
- **Disclosure:** the suggested privacy policy text has a paragraph on the assistant; `readme.txt` lists the assistant, says what is sent to the AI provider under *External services*, and answers what it needs and sends. `docs/AI_ASSISTANT.md` is the administrator's guide. `docs/COMPATIBILITY.md` notes the WordPress 7.0 floor for the assistant.
- No schema, route or dependency change.

## Launch candidate review (Phases 0–7, 2026-12-26)

Against `docs/ROADMAP.md` *Launch decision* and the Phase 7 gate of ARCHITECTURE.md §18. Phases 0–6 were reviewed in the core beta review below.

| Item | Result |
|---|---|
| §18 Phase 7: fake model tests | Met: `AiAssistantTest` (18 tests), `CandidateCleanerTest`, `ReplyReaderTest`, `JsonPointerTest`, `admin/tests/assistant.test.tsx`, browser tests `assistant.spec.ts` with an in-memory provider |
| §18 Phase 7: schema validation | Met: strict reply format, JSON limits, then the same validation as manual input; the destination is never taken from the model |
| §18 Phase 7: privacy and consent controls | Met: off by default (D94), administrators only, disclosure on the Status card and in the panel, D95 projection, no text kept (D96), suggested policy text, readme *External services* |
| §18 Phase 7: works without AI | Met: CI on WordPress 6.6 and 6.9 (assistant absent) and 7.0 and latest (present but off); browser tests check that nothing is offered until it is ready |
| §18 Phase 7: provider compatibility tested | **Open: D97**, the product owner's one manual try with a real provider on a local site. The adapter is tested end to end against core's AI Client with an in-memory provider |
| Clearance and slug | **Open, product owner.** Not cleared; the readme says pre-release, not for submission |
| Licensing and dependency compliance | Met for the zip: GPL-2.0-or-later plugin; Action Scheduler GPL-3.0-or-later, libphonenumber-lite Apache-2.0 (prefixed), polyfill-mbstring MIT, WordPress packages GPL (`docs/COMPATIBILITY.md`). Apache-2.0 and GPL-3.0 code makes the combined zip effectively GPL-3.0, which "or later" allows. **Open, product owner:** confirm this before submission |
| Readme | Met for a pre-release; AI disclosure added. Contributor username and whether the zip ships `composer.json` remain open (see `.ai/status.md`) |
| Privacy disclosures including AI | Met: suggested policy text, readme, `docs/AI_ASSISTANT.md`. The AI request and agent audit logs hold the requesting administrator's user ID, are removed after the retention period and are not part of the personal-data exporter (logged and accepted as an administrator's own activity record) |
| Documented setup and recovery | Met: readme installation, `docs/OPERATIONS.md` (master key, recovery, held sending, diagnostics), `docs/AGENT_ACCESS.md`, `docs/AI_ASSISTANT.md` |
| Security review | Partly met: each phase's threat checks and hostile-input tests (6C, 7C). **Open:** a release-level security review before public submission (core beta review item 11) |
| Accessibility review | Met by automated axe scans (WCAG 2.1 A and AA) of every screen, panel and dialog in the browser tests, including the assistant. **Open:** a manual screen-reader pass is not done |
| Support and rollback strategy | **Open, product owner.** Diagnostics download and data-kept-on-uninstall exist; no written support channel or rollback procedure for a published release |
| Publishing | Not authorized; nothing submitted or published |

**Needs the product owner before a public launch:** D97 (real-provider try), clearance and slug, the licence confirmation, the release-level security review, a support and rollback plan, and authorization to submit.

## Phase 7, checkpoint 7B: what exists (merged, PR #55)

- **Where it appears:** *Create with AI* beside Add flow on the Flows list, and *Describe it to the AI assistant* on the empty Flows screen; *Ask AI to format this field* in a payload field's drawer. They appear only for users who can manage flows and settings, while the assistant is `ready`. The page's boot data carries the assistant's state (read without contacting a provider), and saving the switch on the Status screen updates it without a reload.
- **Panel:** the request (up to 2,000 characters) with the disclosure naming the providers; then the review: provider and model, still-to-do items (the destination reminder first), assumptions, what was removed, validation problems, changes against the draft, and a preview on made-up sample data (never sends). Ask again keeps nothing; failures show in the panel and never block manual editing.
- **Apply:** *Create draft flow* creates a disabled, unpublished flow from the proposal with an empty destination, and opens it in the editor. *Use these steps and save the draft* saves the draft at once with the proposed steps in that field, at the lock version the proposal was made from (D102); a draft changed since, before or at saving, is refused and nothing is overwritten. Ask AI needs a saved draft: with unsaved changes it explains why it is unavailable. The review lists each proposed step with all its settings, so a setting the sample does not reveal can still be checked. Publishing, switching on, test sends, destinations and credentials stay manual.
- **Tests:** component tests for parsing, the panel, apply, a stale lock, unsaved changes and failures; browser tests with an in-memory provider on the browser-test site (`tests/E2E/ai-provider.php`, a must-use plugin mapped only there) for the unavailable state, create, field formatting, a changed draft and a failed answer, with accessibility checks. They skip before WordPress 7.0.
- No schema, route or dependency change.

## Phase 7, checkpoint 7A: what exists (merged, PR #54)

- **Availability and switch:** `AiAvailability` gives one state (WordPress 7.0+, site AI support, a provider set up in Settings › Connectors, the switch) without contacting a provider. The `ai_assistant` switch is off by default (`PATCH /settings`); `GET /settings` returns the state and the providers' names. Settings has an *AI assistant* card with the disclosure.
- **Adapter:** `WpAiClientGateway` is the only caller of `wp_ai_client_prompt()`: system instruction, JSON reply schema, 4,000 output tokens, 60-second timeout, no tools. Core errors become stable codes; provider messages are never passed on.
- **Proposals:** `POST /webhook-craft/v1/ai/proposals` (flows and settings capabilities, `ready` state) for a new flow, an existing draft at its lock version, or one payload field's transform chain. The reply is read strictly with one corrective retry; destinations, URLs, emails and `[withheld]` placeholders are removed with warnings; the candidate is validated like manual input and diffed by JSON Pointer. It never writes a flow.
- **Sent to the provider:** the request text, the flow schema without destination, the catalog subset, and an existing draft through the agent projection (D95). Never records, deliveries, credentials, destination URLs, the site URL or user details.
- **Log and limit:** schema v7 `webhook_craft_ai_requests`, one row per request with outcome, provider, model and token counts, never text; 10 per administrator per hour (D96); purged with the agent records.
- **CI:** an integration job on WordPress 7.0 (D93).

## Admin UX redesign, part 4: payload field formatting drawer (merged, PR #53)

- **Drawer:** Edit and + Add field open a payload field in a drawer on the right: key, source, formatting steps, missing-value choice and "Sent as". The drawer previews the field alone on the trigger's first synthetic sample (debounced; never sends) and shows each step's result.
- **Steps:** + Add a step lists the steps that take the value so far, grouped (Text, Number, Date, List, Convert, Other), with search, a short example each, and a count of those needing another type. A step that cannot take its input is marked with the reason and a one-click conversion to insert before it; the card says "Not sent: fix its formatting" until then.
- **Server:** the preview trace shows each step's result, personal values included, for synthetic samples only (`EvaluationTrace` `shows_values`; ADR-0014 §5 amendment, decision D18). Real records and the agent tools keep D8. The catalog client reads each transformer's first example.
- No schema or dependency change.

## Admin UX redesign, part 3: add-flow wizard (merged, PR #52)

- **Wizard:** Add flow opens six steps (trigger, conditions, payload, destination, delivery, review) with a steps bar, a payload checklist with a synthetic-sample preview, and a done screen with Send a test now, Open in the editor and Back to all flows. Save as draft and exit creates the flow as it stands.
- **Flows list:** the empty state offers starter examples that open the wizard with their trigger chosen; the Add flow dialog is gone.
- **Server:** `POST /flows` takes an optional `definition`: the flow is created with it as its draft (canonical text, like a saved draft) in one write, and the answer holds its issues. Nothing is published or enabled; the wizard does that with the existing publish and enable routes only when asked.
- No schema or dependency change.

## Admin UX redesign, part 2b: editor sections (merged, PR #51)

- **Trigger:** a summary card with Change trigger…, a searchable dialog of the site's triggers by source (with a live-flow warning), a notice after a change, and a folded list of the data the trigger gives.
- **Conditions:** a choice between every event and only matching events; rule parts in one wrapping row.
- **Payload:** field cards with key, source, transformers by name, type and a personal-data tag; Edit opens a field. A field with an invalid value or a failed preview step opens by itself.
- No server, schema or dependency change.

## Admin UX redesign, part 2a: flow editor shell (merged, PR #50)

- **Editor:** a header bar with a status chip, a Sending switch, Publish or Publish changes and a menu (review edits, view live version, revisions, deliveries, discard edits); the five sections as a side list with one-line summaries.
- **Server:** `POST /flows/{id}/discard` removes the saved draft of a published flow (409 `webhook_craft_never_published` before the first publish, `webhook_craft_nothing_to_discard` without a draft); `GET /flows/{id}/revisions/{revision}` returns one revision of that flow with its definition, read-only (404 `webhook_craft_revision_not_found` for another flow's).
- **Dependency:** `@wordpress/icons` 21.2.1, pinned at the version the bundled components and DataViews already use (product owner, 2026-12-25), replacing Dashicons.

## Admin UX redesign, part 1: flows list (merged, PR #49)

Approved by the product owner on 2026-12-25 ("apply all these interface changes all approved from my side"), from the design previews. Four PRs: flows list, flow editor, add-flow wizard, payload field formatting.

- **List:** summary cards, tabs with counts (hidden at zero), an On switch, status with unpublished edits and a Publish link, When → Where, Last 7 days, Last delivery with the HTTP answer, relative Updated times, a "Showing x–y of z" line, and Duplicate and View deliveries actions.
- **Server:** `GET /flows` takes `view` (`enabled`, `disabled`, `failing`, `unpublished`), returns `views` (the count of each) and each flow's newest live delivery (`deliveries.last`: state, HTTP status, time). `POST /flows/{id}/duplicate` makes a disabled, unpublished copy.
- **Drafts:** a draft equal to the published revision is no longer kept (on save, and on publish when the draft is what was published). Drafts kept by earlier versions are removed once, in bounded passes, the first time the list is read; their update time is kept.

## Phase 6, checkpoint 6C: what exists (in review)

- **MCP switch** (ADR-0031): *Also offer to MCP clients*, off by default, turns no group on. Every tool states `meta.mcp.public`: true only with the switch and its group on for discovery, read and logs; always false for the draft tools. Agent error messages name their code, because MCP clients get only the message.
- **Tests:** `AgentMcpSwitchTest`; `AgentHostileInputTest` (directly and through REST: no capability in four roles, no or forged nonce, forged IDs, malformed IDs, oversized and deep input, instructions hidden in names and values; nothing changes and nothing is sent); the MCP suite `tests/Integration/Mcp` through the MCP Adapter 0.7.4 (CI job `MCP Adapter on WP …`, on 6.9 and latest, and installed on 6.6).
- **Docs:** `docs/AGENT_ACCESS.md`; `readme.txt`, `docs/COMPATIBILITY.md`, `docs/DEVELOPMENT.md` and `docs/OPERATIONS.md` (a pause does not stop a send already in progress).
- **Admin:** the MCP switch; a 16px gap below every notice; one vertical rhythm for the flow builder rows (product owner feedback).

## Core beta review (Phases 0–6, 2026-12-24)

Each gate of ARCHITECTURE.md §17 and the §18 / `docs/ROADMAP.md` phase gates for Phases 0–6 was checked against tests, CI jobs and recorded decisions in the repository. The full item-by-item table (about 130 items, with test names) is in the 6C handover on PR #47. Summary:

| Gate | Result |
|---|---|
| §17.1 Unit tests (resolver, AST, transforms, conditions, compiler, planner, classification) | Met, except: no test registers an extension from inside a registration callback (duplicate IDs and registration after freeze are tested) |
| §17.2 WordPress integration | Met for: WooCommerce absent, migrations and reactivation, post/user/comment semantics, source permissions, classic and block checkout, HPOS on and off, guest and registered, deleted product, Unicode, dedupe, repeated transitions, independent flows, concurrent dedupe and claims, watchdog, lease fencing, frozen retries, credential rotation and revocation, erased requests, encryption and wrong key, nothing plain in tables or job arguments, privacy export and erasure, unauthorized REST, missing nonce, capability combinations, PII redaction, SSRF, invalid scheme and userinfo, CRLF, oversized input, fake DNS and HTTP. Met as changed by decisions: pause holds rather than cancels (D36); response excerpts never stored (D67). **Gaps:** see below, settled by D92 |
| §17.3 Admin browser tests | Met (seeded deliveries instead of sends in the browser site, D50; Publish disabled with the problem on its tab, UX-15). **Gap:** localization only covers dates and WordPress's language; no translated run (accepted for the beta, D92) |
| §17.4 Performance and release | Met: no HTTP on source hooks; p95 capture 6–16 ms (target 100 ms); bounded queues and screens on 10,000 rows; retention batches; no fatals; no external HTTP in CI; every trigger tested; zip installs on clean WordPress; Plugin Check; HPOS declared after both modes; versions recorded. **Open:** a release-level security review before public submission (ROADMAP); CI green on the final 6C head |
| §18 Phases 0–5 | Met. Phase 5 "install on staging" was done as a clean-WordPress zip install in CI (D70) and the local dummy-site usability test; no live site (D65) |
| §18 Phase 6 | Met once PR #47 is green and approved: discovery, read, draft and log tools; permissions; output redaction; no network and no send; MCP opt-in with the adapter tested; works without the adapter |

**Gaps found by the review, and how D92: A settled them** (product owner, 2026-12-24, PR #47):

Covered by new tests in this checkpoint:
1. The WooCommerce `failed` status: a status change only, never paid, cancelled or completed; repeated moves count (`OrderTriggersTest`).
2. A variable product's line item: the parent's product ID, the variation's ID, its own SKU and exact money (`OrderProviderTest`).
3. Booting twice adds no hook callback and no route (`BootAndActivationTest`).
4. Registration from inside a registration: the same ID nested is a duplicate; another ID is fine; an entry that freezes the registry while it registers is not added (`RegistryTest`). Writing this test found that last case was possible; the registry now checks after the entry's code has run.
5. While a request is sent, another session sees the committed claim and can lock the row at once (`DeliveryWorkerTest`).
6. Test sends of a record, before and after its live event, never block or replace the live delivery (`EventDispatcherTest`).
7. Network activation is refused only on a multisite network (`BootAndActivationTest`).
8. Markup saved in a flow name, destination host, credential name or error code is shown as text in the flow list, delivery history and credentials list (`admin/tests/stored-markup.test.tsx`).

Accepted for the beta only:
9. Multisite: no CI job runs a network; documented in `docs/COMPATIBILITY.md`.
10. Localization: checked once translation files exist.
11. A release-level security review before any public submission.

The Phase 5 "install on staging" gate is met by the clean-WordPress zip install in CI (D70) and the dummy-site usability test, as there is no live site (D65).

## Phase 6, checkpoint 6B: what exists (merged)

- Six more agent tools (ADR-0030), each group behind its own switch on the Agent access card, all off by default and independent:
  - **Read flows** (`manage_flows`): `list-flows` and `get-flow`. The destination is never shown, only whether one is set and its method, body format, timeout and authentication type. Typed text is shown, except text holding a URL or an email address (`[withheld]`; D85: A).
  - **Write drafts** (`manage_flows`): `create-draft-flow` (a disabled, unpublished flow) and `update-draft-flow` (lock version required). A candidate with a destination or a `[withheld]` value is refused; the existing destination is kept; the published revision and the enabled state never change.
  - **Delivery logs** (`view_logs`): `get-delivery-logs` and `diagnose-delivery`: states, times, attempts, HTTP status and error codes, and findings by fixed rules. No request, response, URL, header, message, source record or data subject.
- Each audit row records the flow or delivery the call concerns. Every answer gets a final URL and email check.

## Usability fixes: what changed (merged, PR #46)

A usability test on a local dummy site with WooCommerce and a logging receiver found 31 issues (UX-01 to UX-31). The fixes:

- **Status:** outbound delivery shows "On" when sending is allowed (UX-01; the screen read a value the server never sends). Health adds **Overdue deliveries** (due for more than 15 minutes) and **Failed or uncertain (last 24 hours)**, with warnings and a link to the failed deliveries (UX-18, UX-23). The System card keeps versions only (UX-03). The cards load the settings once (UX-28) and have gaps between them (UX-02, UX-04).
- **Admin menu badge:** a count of live deliveries that failed or ended unknown in the last 24 hours, for users who may read the logs; cached for five minutes (UX-23).
- **Flow editor:** issues in plain words with where they are, such as "Destination → Send to (HTTPS address)", and the code beside them (UX-14). Saving shows the problems publishing would refuse, such as a revoked credential, so Publish is never offered for a flow that cannot publish (UX-15). A new flow starts with no trigger chosen and no unsaved marker; triggers are grouped by WooCommerce and WordPress (UX-08, UX-09). The status line no longer says saved and unsaved at once, and Publish is off once the draft is the published revision (UX-16). Long payloads fold into one-line entries (the reference payload is 1,173 px instead of about 7,100 px; UX-12). Query parameters have a builder (UX-10). Method, body format and authentication show words, not codes (UX-11). An h1 names the flow (UX-26). The editor fits a 390 px phone (UX-24). Options with any value type and whitespace-only values are editable and visible (UX-19, UX-20). Plurals fixed (UX-13). One Preview toggle instead of two close controls, and a note on synthetic samples (UX-17).
- **Deliveries:** results in words, such as "HTTP 401 not authorised" (UX-21). A delivery's page names its flow and trigger, and explains failures: rejected credentials, a gone address, rejected data, and a temporary error not retried because the flow's **Retry** setting retries only when it is sure the receiver did nothing (UX-21, UX-22). The "View details" action is always visible (UX-25).
- **Credentials:** a second active credential with the same name is refused (409 `webhook_craft_credential_name_taken`); a revoked credential's name can be reused. The list and the revoke dialog show when each was added. Columns no longer move when the filter changes (UX-06, UX-07). Dialog buttons are spaced and Cancel buttons look the same everywhere (UX-05).
- **Orders:** a new field **Billing phone (international format)**, `order.billing.phone_e164`, formats each number with that order's own billing country; null when the number is not valid (UX-31, D89). 40 order fields.
- **Access:** unchanged, administrators only (D88). `docs/OPERATIONS.md` §10 explains how to give another role, such as a shop manager, read-only delivery logs with a role editor (UX-27).
- **Not changed:** UX-29 (replay keeps a new delivery ID; consistent with the architecture). UX-30 (application passwords need HTTPS) goes into the 6C agent docs.

## Phase 6, checkpoint 6A: what exists (merged)

- Eight read-only agent tools through the WordPress Abilities API (ADR-0029, accepted, D83: A): list triggers, list providers, get a trigger's fields, list transformers, get a transformer, validate a flow, transform data, and preview a payload with a synthetic sample. They need WordPress 6.9 or later; on earlier versions nothing is hooked.
- **Off by default.** The Agent access card on the Status screen has one switch (discovery). A tool whose switch is off is not registered. Tools are offered to PHP and REST (`show_in_rest`), never as public or MCP tools in 6A. Users need `webhook_craft_manage_flows`.
- No tool sends anything or writes a flow, revision, credential or delivery. Previews take only synthetic sample IDs and read nothing from the site: a field the sample does not cover answers from synthetic site values or not at all. They withhold payloads with personal fields or with any URL or email address (such as a sample permalink), keep no URL or email anywhere else in the answer, and return the request without its URL or body. `transform-data` withholds an output that holds a URL or email address, even one the agent supplied (`output_withheld`).
- Each call that reaches plugin code is audited (user, tool, outcome, time; no input or output) and charged to a 60-per-minute per-user quota, counted atomically in the database. Both fail closed. Schema version 6 adds the two tables; the watchdog purges them in passes of up to five batches, and a pass that still finds full batches schedules an immediate continuation, so expired rows drain faster than the tools can add them.
- `GET /health` and the Status screen show availability and the calls of the last 24 hours.
- CI: a new `Integration on WP 6.9 / PHP 8.1` job; ability tests run on 6.9 and latest, the absence test on 6.6 (PHPUnit groups, no skips).

## Phase 5, checkpoint 5D: what exists

- `tools/build-zip.sh` builds `dist/webhook-craft-<version>.zip` from `HEAD` in a temporary copy (ADR-0006, D70). It checks:
  - the versions agree;
  - only release files are left;
  - every class-map entry has its file;
  - the phone library loads only under its prefix.
- CI `Release zip on WP …`:
  - installs the zip on a clean WordPress 6.6 and the latest, with and without WooCommerce, from the zip alone (no Node or Composer);
  - runs the smoke test in `tests/Release`: one post-published delivery through the plugin's worker and WordPress transport, with fixed DNS and a short-circuited HTTP layer;
  - runs the WP-CLI commands under real WP-CLI;
  - runs Plugin Check 2.2.0 on the latest, failing on errors.
- Plugin Check: no errors, after D76 (a `phpcs:ignore` at each of the 38 exception throw sites that `phpcs.xml.dist` already exempts). Warnings with reasons are in `docs/PLUGIN_CHECK.md`.
- `LICENSE` (the GPL-2.0 text) and `readme.txt`, marked pre-release and not for submission.
- Docs: `docs/OPERATIONS.md` (install, master key, sending, cron, monitoring, pause and resume, site moves, retention, uninstall) and `docs/COMPATIBILITY.md`.

## Phase 5, checkpoint 5C: what exists

- `wp webhook-craft` (D69): `health` (the health facts as JSON), `reconcile --limit=<1–500>` (one watchdog pass: stuck sends become unknown, due deliveries are scheduled only while sending is allowed; a failed step prints the counts so far and fails the command with its code), `prune [--dry-run] [--yes]` (one retention pass, or its counts), `pause`, and `resume --confirm [--waiting=send|cancel] [--record-origin]` with the settings screen's checks. No command prints a secret, URL or payload, or sends a request. The commands are a thin WP-CLI layer over `Cli\Operations`, which the integration tests drive; WP-CLI stubs are a development-only dependency for static analysis (D75).
- `GET /diagnostics` and "Download diagnostics" on the Status screen: the health facts with the plugin, WordPress, PHP and database versions, as a JSON file, `no-store`. A test checks it, and the CLI health, for URLs, the site address, emails, secrets and bodies.
- Bounded queries with 10,000 finished and 1,000 due deliveries (§17.4): history pages, flow activity, the watchdog and health, by query count and row limit (`docs/PERFORMANCE.md`).
- `docs/PERFORMANCE.md`: the DataViews lazy-loading measurement and recommendation (keep it bundled).
- The WordPress 6.6 `accessibleWhenDisabled` warning is gone: disabled buttons that stay focusable use `aria-disabled` through one component; a browser test watches the console on 6.6 and on the latest WordPress.

## Phase 5, checkpoint 5B: what exists

- Each delivery records whose personal data it holds (ADR-0028, accepted, D74: B): the order's customer or guest billing email, the user, the comment's registered or guest author, or the post's author; none for synthetic samples or records without a person. Only an HMAC under a key derived from the master key (`data_subject_ref`) and a vault-encrypted identity (`data_subject_cipher`, schema version 5) are stored; key rotation re-encrypts and re-hashes it. Replays and real-record test sends carry it too. If it cannot be read, nothing personal is kept or sent: a live event records a non-identifying preparation failure (`webhook_craft_subject_unresolved`, counted in health) and a test send is refused.
- WordPress personal data exporter (time in the site's time zone, event, status, kind) and eraser (cancels waiting sends; clears the request, subject, source and dedupe hash on originals, replays and test sends; keeps non-identifying history). A request by email also finds the registered user with that address. Without a master key both answer with an error.
- An erased request is never replayed (checked under the replay lock), revealed or sent (a send in progress is blocked if retried); a concurrent key rotation cannot restore it. The eraser reports done only when none of the person's deliveries is left, so a replay made while it ran is erased too; a reveal racing an erasure or a purge leaves no audit record.
- `POST /deliveries/{id}/reveal` for view-logs plus view-sensitive users: the full frozen request (never credentials), `no-store`, after an audit row (delivery, user, time; table `webhook_craft_reveals`, purged with the delivery). Delivery screen: "Reveal request…" with a confirmation, and "Hide request".
- Suggested privacy policy text. ADR-0026 amended: the guest comment email identifies the subject only, never a field.

## Phase 5, checkpoint 5A: what exists

- Settings `retention_days` (1–90, default 30) and `delete_data_on_uninstall` (off) in `GET`/`PATCH /settings`, checked before any change of the request is applied (ADR-0027, accepted with corrections, D71: B).
- No waiting delivery older than 7 days is ever sent: the claim cancels it with `webhook_craft_waiting_expired` and no attempt, and so does a retention pass at the end of each watchdog run, whether or not sending is allowed.
- Whole finished replay families past the period are purged with their attempts, never more than 200 deliveries per pass, from a cursor kept between passes, so replay numbering and confirmation never restart (F1). A replay locks the delivery it replays, so replay and purge take turns, and its row is written only on the session holding that lock, so a reconnect writes nothing. Families over 500 members are kept and reported. Counts in `GET /health` and on the Status screen; expired waiting deliveries are counted from the outbox, whichever step cancelled them, within the retention window (a date cut-off in the query).
- Schema version 4: index `parent` on `parent_delivery_id`.
- `uninstall.php`: nothing deleted by default; with the opt-in, only the plugin's tables, options, capabilities (roles and users) and its own Action Scheduler group, per site of a network.
- Status screen "Data" card with help about purged deliveries and duplicate detection.
- Manual purge: lower the retention period, or run `wp webhook-craft prune` (5C).

## Phase 4, checkpoint 4D: what exists

- Triggers `wp.post.updated`, `wp.user.registered` and `wp.comment.approved` (ADR-0026, accepted, D64: A; PR #36, `08e7846`):
  - post updated fires for a real change to an existing post's own fields, once per post in a request, never for revisions, autosaves, attachments, new posts or trash moves; `post_types` and `statuses` options, published posts only by default;
  - user registered fires once per new user;
  - comment approved fires for a comment approved on creation (any creation path, `wp_insert_comment`) or later, once per approval, never for spam or trash; `comment_types` option, comments only by default.
- The user and comment fields of §6.2, plus `comment.type`. No password, session or metadata is read; names, emails, the user ID, comment author and content are personal data.
- Synthetic user and comment samples. Real users and comments are samples only with `edit_user` and `edit_comment` for that record.
- Integration tests: `tests/Integration/WordPressTriggersTest.php`.

## Phase 4, checkpoint 4C: what exists

- Checkout browser tests (D56) on a disposable WooCommerce site that never sends (`.wp-env.e2e-woocommerce.json`; D50). CI job `checkout` runs them on WooCommerce 9.0 (WP 6.6, PHP 8.1) and the latest (latest WP, PHP 8.3), each with HPOS on and off (D55).
  - A guest places a cash-on-delivery order on the classic checkout and on the block checkout. Each order queues exactly one delivery of the pilot flow. Its frozen body equals the §16 A payload, and the delivery stays queued with no attempt, because the send gate holds it.
  - The same checkout request reaching the site twice queues one delivery. An abandoned block checkout queues nothing. On WooCommerce 9.0 it leaves a draft order; later versions create the order only when it is placed.
- A fix the browser tests found: WooCommerce 9.0 fires the block checkout's hook while the order is still a draft, so `wc.order.submitted` missed block orders there. It now fires when such an order leaves the draft status in the same request (integration test of both orders of events).
- Preview fixes the tests found: a warning shows its message next to its code; a sample left out by the trigger options no longer also says it failed the conditions; the payload and body boxes can be scrolled from the keyboard (axe `scrollable-region-focusable`).
- The pilot in the editor (§17.3 item 2): the browser test builds the nested §16 A payload with lists built from each item, a join and a converter chain. The preview equals the fixture and writes no delivery. The status trigger's "From statuses" and "To statuses" selectors are edited, saved and decide whether the sample matches. Each screen passes the axe scan (D49).
- The options form shows a list option's description under its field.
- No provider behaviour is assumed. The open provider-contract questions document written in 4C was removed on 2026-12-21: no live-site pilot is planned (decision D65).

## Phase 4, checkpoint 4B: what exists

- The optional WooCommerce integration (ADR-0025, accepted with corrections, D61). It loads only with WooCommerce 9.0 or later (D55) and declares HPOS and cart-and-checkout-blocks compatibility.
- The order, billing, shipping and line-item fields (39), read through WooCommerce CRUD only.
- Triggers `wc.order.submitted`, `wc.order.paid`, `wc.order.status_changed`, `wc.order.completed` and `wc.order.cancelled`.
- The synthetic §16 A order sample. Real-order samples need permission to edit that order.
- The WooCommerce integration suite on 9.0 and the latest, with HPOS on and off. Capture overhead is in `docs/PERFORMANCE.md`.

## Phase 4, checkpoint 4A: what exists

- The rest of the ARCHITECTURE.md §8 catalog, in the pure core and registered in the catalog (33 transformers in all):
  - text: `text.title`, `text.strip_html`, `text.split`;
  - numbers and money: `number.multiply`, `number.divide`, `number.minor_units`, `number.format`, `currency.format`;
  - dates: `date.format`, `date.timestamp`, `date.add`;
  - phone: `phone.normalize`;
  - lists and text: `collection.sum`, `collection.unique`, `json.stringify`, `url.encode`.
- **Exact decimal arithmetic** in strings (`DecimalMath::add`, `multiply` and `divide`; 60-digit operands).
- **The ISO 4217 minor-unit table:** `CurrencyMinorUnits`, 165 currencies, generated from the list of 2026-09-17.
- **Number formatting** with standard or Indian grouping (`NumberText`).
- **No locale data or `ext-intl`** anywhere.
- **`phone.normalize`** runs on `giggsey/libphonenumber-for-php-lite` 9.0.45, bundled under `WPVibes\WebhookCraft\Vendor\` with Strauss 0.32.0 (D54, ADR-0024). The original package and Strauss's alias file are removed, so no other plugin gets our copy.
- **The pilot fixture** compiles byte for byte on the real phone step. The test-only phone double is gone.
- **Extensions (D57):** `phone.normalize` alone needs `mbstring`, or `iconv` for the polyfill. Without both, it is refused with `webhook_craft_phone_unavailable`, and health and the Status screen report "Phone formatting" unavailable; CI checks both cases under `php -n`.
- **Packaging (D58):** the activation jobs check the shipped files for the prefixed library, its licence and no build tools. The release zip and Plugin Check run in Phase 5 (ADR-0006).

## Phase 3, checkpoint 3D2: what exists

- Playwright browser tests (`tests/E2E/`, ADR-0023): 9 tests in Chromium on WordPress 6.6/PHP 8.1 and latest/PHP 8.3 (CI job `e2e`, D48), each screen, panel and dialog they open scanned with axe for WCAG 2.1 A and AA (D49).
- A disposable site (`.wp-env.e2e.json`) that never sends: not a production site, outbound HTTP blocked, deliveries seeded by a script that refuses any other site (D50, D51). A master key is made for each CI run.
- Found by the scan and fixed: the credential table's "Replace secret" button name did not contain its visible text (WCAG 2.5.3).
- Open: on WordPress 6.6, `@wordpress/components` does not know the Button prop `accessibleWhenDisabled` (a React warning in the browser console); disabled buttons there are fully disabled rather than focusable. Nothing breaks; follow-up to decide whether to keep the prop.

## Phase 3, checkpoint 3D1: what exists

- Sections by capability: Flows, Deliveries, Credentials and Status. The screen now also opens for users who can view delivery logs or manage credentials; each route still checks its own capability.
- Deliveries: DataViews history (plain-table fallback) filtered by state, flow and live or test, newest first; a detail with the masked request (method, masked address, header names, body size; never a body, header value or key) and the attempt timeline. Cancel (waiting only) and replay (duplicate-risk acknowledgement, idempotency key choice, the replay count seen, D41) after confirmation.
- Test sends from the preview: the published revision with the chosen sample after a confirmation naming the destination host (now also in the flow detail) and the sample, with a warning for a real record (D37).
- Credentials: list by status with the enabled flows using each; add and replace the secret through write-only password fields; revoke after a confirmation, with the count of waiting deliveries blocked.
- Status: sending state, pause, resume, the resume acknowledgement and recording the site address, each release asking to send or cancel waiting deliveries (D36); live health.
- Preview steps: the panel lists the evaluation steps; builder rows show their last preview result (types and the short previews the server allows, ADR-0014 D8) and the step that failed.
- Not in 3D1: browser tests and real-browser checks (3D2); a time filter on the history (the API has none); reveal of delivery content (Phase 5, D38).

## Phase 3, checkpoint 3C2: what exists

- The Conditions and Payload tabs open in visual builders (`admin/src/editor/builders.tsx`), with the exact JSON text one switch away. Switching is refused while the side being left holds text that is not accepted.
- Conditions: none (every event sends) or nested ALL/ANY groups. A rule compares a field, fixed value or text, with only the comparisons whose left types fit (`admin/src/editor/scope.ts`). Comparisons without a right side drop it.
- Payload: fixed values (text, whole number, true/false, null, JSON), fields, text with fields, objects, lists, per-item maps and filtered lists. Each node has a transformer chain (only transformers that accept the current type, options from their schema, the type each step turns into) and a missing-value policy.
- The field picker is grouped by provider and searchable by label or field ID. It shows type, nullability and sensitivity, and inside maps and filters it adds `item`, `item.<field>` and `index`.
- Rows move with buttons; drafts move or go with their rows. A part the builder does not understand stays as JSON text, exactly as written.
- The preview's step display on the builder rows, open at 3C2, is part of 3D1 (D46).

## Phase 3, checkpoint 3C1: what exists

- The admin screen is a small React application: Flows and Status, with URLs per screen (`view`, `flow`). It loads only on the plugin's screen; the boot data holds the REST root, a REST nonce and the user's plugin capabilities.
- The flows list uses DataViews (`@wordpress/dataviews/wp` 22.3.1, ADR-0022) with server paging, search, filters and order, and falls back to a plain table if DataViews fails.
- The editor reads and saves definitions exactly (`admin/src/json/strict.ts`), edits the trigger, destination and delivery with forms and conditions and payload as checked JSON text, and saves, publishes, enables and disables with the lock version read. The preview panel runs the server preview and never sends.

## Phase 3, checkpoint 3B2: what exists

- `/deliveries` (paged history), `/deliveries/{id}` (attempts and masked request), `/deliveries/{id}/cancel`, `/deliveries/{id}/replay` and `/test-deliveries` (ADR-0021).
- Replays are linked rows with the frozen request and a preserve/new key. A replay names the replay count the administrator saw, so a double click or two administrators on one view write one replay (D41).
- A written replay or test send answers from the row written, never from a read that could fail afterwards.
- Test sends (D37) queue the published revision as one-attempt `is_test` rows, which the worker sends while the flow is disabled.
- The flow list adds the destination host and recent live delivery counts, read for the page's flows only.

## Phase 3, checkpoint 3B1: what exists

- `/credentials` (list with enabled-flow reference counts, create, rotate, revoke), `/settings` (pause, resume acknowledgement, origin re-record) and `/health` (ADR-0020).
- `GlobalPause` adds the first send-gate reason, `webhook_craft_paused` (D36). `SendControl` releases held work only with a send-or-cancel choice while deliveries wait; it replaces the D27 option-deletion procedure.
- Revoking a credential blocks its waiting deliveries (`DeliveryQueue::close_all_waiting`).

## Phase 3, checkpoint 3A: what exists

- `Rest\Routes` registers `webhook-craft/v1`: catalog, flows (list, create, detail, draft save and rename, publish, enable, disable, delete), revisions, samples and preview. Every route needs `webhook_craft_manage_flows`; routes answer 503 until the schema is current (ADR-0019).
- Definitions and preview payloads cross the API as exact JSON text.
- `Application\Preview\PreviewFlow` validates, builds the sample, compiles with a trace and plans the request, without sending or storing. Synthetic samples (`Integrations\WordPress\Samples\PostSamples`) come from a `FixtureProvider`; real posts need `read_post`, and personal values need reveal and `webhook_craft_view_sensitive`.
- `FlowRepository` gained a filtered page query, rename and paged revisions; draft saves can rename in the same guarded update. Writes return records built from the written values, after checking the caller's lock version.

## Phase 2, checkpoint 2D: what exists

| Area | Delivered |
|---|---|
| Transport | `Infrastructure\Http\WordPressTransport` over `wp_safe_remote_request` (no redirects, TLS verified, 64 KiB response limit, options re-applied last for the request), `ResolverInterface` and `SystemResolver` (A and AAAA, every address public), cURL pinned to a checked address (D26), conservative failure classification, a `blocked` transport result. Ports 443 and 8080 only (D28). |
| Send gate | `Infrastructure\System\SiteSendGate` (production, `WEBHOOK_CRAFT_OUTBOUND_ENABLED`, origin, resume acknowledgement, cURL, no proxy in WordPress or cURL's environment) and `SiteOrigin`; activation records the origin and requires an acknowledgement when deliveries were waiting (D27). The health screen shows outbound delivery On or Held with the reason. |
| Wiring | The delivery hook, the recurring watchdog and first-attempt scheduling run in production behind the gate; the watchdog schedules nothing while held but still expires leases. |
| Tests | Unit tests for the gate, pinning entries, the port rule and the blocked classification. Integration tests for the transport with fake DNS and `pre_http_request` (safe options, no relaxing by other plugins, non-public answers, DNS failure, IP literals, policy re-check, cURL error classification, malformed responses), the origin and the gate on the test site, the held watchdog and the resume acknowledgement. |

## Phase 2, checkpoint 2C: what exists

| Area | Delivered |
|---|---|
| Queue | Action Scheduler 3.9.3 bundled through Composer and loaded from the plugin file (D12, D24). `Application\Execution\SchedulerInterface` and `Infrastructure\Queue\ActionSchedulerQueue` (stable `as_*` API only, after `action_scheduler_init`, group `webhook_craft`, delivery ID as the only argument). `Lifecycle::deactivate()` cancels the plugin's own actions. |
| Claims and attempts | Schema version 3 adds `webhook_craft_attempts`. `Infrastructure\Persistence\DeliveryQueue`: session-guarded claim with a random lease token and an attempt row; fenced finish; close-without-attempt for cancelled and blocked; lease expiry to `unknown`; due query. |
| Worker | `Application\Execution\DeliveryWorker` against `TransportInterface` (fake only until 2D) and `SendGateInterface` (D23): checks, claim, strict `FrozenRequest::decode` (request policy checked again; malformed requests blocked), credential bound to the encrypted request, recheck of flow, endpoint policy and credential, delivery and event ID headers, idempotency key when asserted, send-time authentication (`AuthenticationHeader`). `ResponseClassifier` applies ADR-0017 §5 with backoff, jitter and bounded `Retry-After`. |
| Watchdog and history | `Watchdog` expires leases and reschedules due deliveries in batches. `Infrastructure\Persistence\DeliveryHistory` lists deliveries and attempts with safe columns only. |
| Rotation | `Application\Maintenance\VaultResealJob` reseals in background batches while a previous key is ready, wired in production on admin and cron requests; a completed key pair stays stopped; failed records and scheduling failures are recorded in health. |
| Tests | Unit tests for the classifier, `Retry-After`, authentication headers and request decoding. Integration tests for the worker end to end with a fake transport (delivered, failed, unknown, retried with identical bytes, attempt limit, idempotency key, current secret, revoked, cancelled, gate closed, unreadable), concurrent claims, lease expiry and stale writers, injected failures and session replacement in every claim and final-write step, post-claim disable and revoke, credential tampering, malformed frozen requests, the watchdog, history redaction, Action Scheduler, deactivation scope and the rotation job (failures, completion), and the version 2 to 3 upgrade. Any WordPress HTTP request fails them. |

The delivery and watchdog hooks and first-attempt scheduling were wired in production in 2D, behind the send gate.

## Phase 2, checkpoint 2B: what exists

| Area | Delivered |
|---|---|
| Trigger and providers | `Integrations\WordPress\Triggers\PostPublished` (`wp.post.published` on `transition_post_status`: non-publish to publish only, revisions, autosaves and attachments excluded, `post_types` option defaulting to `post`, D19) and the `event`, `site` and `post` providers, reading raw stored fields. `Bootstrap\BuiltinCatalog` holds the shipped catalog. |
| Dispatch | `Application\Execution\EventDispatcher`: every enabled flow for the trigger, in bounded pages (`FlowRepository::active_for_trigger`), per-flow filter, compile, credential check, plan and outbox write, each flow isolated; no HTTP. `DispatchHealth` records failures with a stable code. `Bootstrap\DeferredSink` builds it on first use, only when the schema is current. |
| Request planning | `Engine\Request`: `UrlPolicy` (static endpoint rules), `HeaderPolicy` (names, values, reserved headers), `BodySerializer` (JSON, form, text bytes, each at most 512 KiB encoded) and `RequestPlanner`; compiled query values. The same policy runs at publish (`FlowLifecycle`). `Application\Execution\FrozenRequest` encodes the frozen request without secrets. |
| Outbox | Schema version 2 adds `webhook_craft_deliveries` (ARCHITECTURE.md §11). `DeliveryRepository` writes one row per flow and event identity (`INSERT … ON DUPLICATE KEY UPDATE`, first write wins), encrypts the request bound to its delivery, and records terminal `preparation_failed` rows. Key rotation reseals delivery requests. |
| Tests | Unit tests for the URL, header, body and planner rules. Integration tests for the trigger semantics, the providers, the outbox (dedupe, a concurrent writer, failures, encryption), end-to-end dispatch with HTTP refused, and the version 1 to 2 upgrade. |

## Phase 2, checkpoint 2A: what exists

| Area | Delivered |
|---|---|
| Schema and migrations | `Infrastructure\Persistence\Schema` (flows, flow revisions, credentials; InnoDB, unique UUID and revision-number indexes, binary cipher columns) and `Migrator`: a database session lock whose ownership is checked before each step and guards every schema change (prepared on the owning session, then executed) and the version write, ordered steps, the full schema verified (engine, column types and attributes, full-column indexes) before `webhook_craft_db_version` is raised and read back, a newer or unreadable version left alone. Activation and boot apply pending migrations; the health screen shows the schema status. |
| Vault (ADR-0015) | `Infrastructure\Security\Vault` and `MasterKeyring`: XChaCha20-Poly1305 with derived keys, key IDs and per-record context binding; `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS` decrypts during rotation (D13); stable failure codes. `VaultRotation` reseals in bounded, cursor-paged, fenced batches (run in the background from 2C); a failed count is an error, never zero. `MasterKeyReadiness::wipe()` no longer calls sodium_compat's throwing `sodium_memzero` (Phase 0 bug). |
| Flows | `FlowRepository`: optimistic locking, encrypted drafts, checked transactional publishing of insert-only, checksummed revisions, every write guarded on the transaction's database session (a failed or replayed commit is reported as uncertain), revision ownership, soft delete. `Persistence\Database` turns every failed query into `webhook_craft_database_error`. `Application\Flow\FlowLifecycle`: publish validates with the authoritative validator and checks the credential; enabling needs a ready key and a still-valid revision. |
| Credentials | `Domain\Credential\CredentialRules` and `CredentialRepository`: bearer, basic and API-key-header types; encrypted, write-only secrets; header-safe values and no reserved header names; rotation and permanent, idempotent revocation. |
| Tests and CI | Unit tests for the vault and credential rules. A WordPress integration suite (migrations, repositories, rotation, lifecycle, injected failures, two-connection contention) on its own disposable wp-env site, and the `Integration on WP …` CI jobs (D14, D17), which also prove the suite refuses the development site. Integration test configuration excluded from the release zip (D16, D18). `WordPress.DB.DirectDatabaseQuery` excluded only for the persistence layer and integration tests (D15). |

## Phase 1, checkpoint 1C: what exists

| Area | Delivered |
|---|---|
| Flow compiler | `Engine\Payload\FlowCompiler`: validates the definition first (`webhook_craft_definition_invalid`), checks the event trigger (`webhook_craft_trigger_mismatch`), evaluates conditions before the payload (unmatched flows resolve no payload fields), shares one per-event resolver memo across flows, and returns `CompilationResult` (matched, typed payload, highest sensitivity). Preview and delivery use the same compiler. |
| Node compiler | `Engine\Payload\NodeCompiler`: `literal`, `field`, `template`, `object`, `array`, `map` and `filter`; then `transforms`; then the missing-value policy (`error` → `webhook_craft_value_missing`, `null`, `omit` for object entries only, `default`). Array items never shift. Map and filter use scoped `item` and `index`, keep source order, check the 500-element limit and share the 5,000-operation budget; a filter and an empty transform chain keep the source's element schema, while fallbacks carry none. Created text (templates and string-backed transform results, decimals included) is charged to a shared 4 MiB budget before it is kept (`webhook_craft_data_budget_exceeded`). A map or filter is as sensitive as its source and, for a filter, its condition operands. |
| Condition operands (D7) | A missing operand reaches the operator, so the rule is false; the flow-wide policy covers payload nodes only. The validator infers operand types the same way (`FlowValidationRun`), which changes the PR #14 operand inference; operands may still set `on_missing`. |
| Redacted trace (D8) | `Engine\Evaluation\TraceValue` describes final node values by type and sensitivity; standard scalars get a 64-code-point preview, personal values are `redacted`, containers report their size. Transform steps record ID, output type and sensitivity only; skipped steps, missing values and omitted entries record their type and sensitivity. Conditions record rule and group outcomes and short-circuited children. |
| Pilot fixture | `order-pilot.v1.json` + `order-1042.synthetic.json` compile to `order-pilot.payload.json` byte for byte, with the expected trace `tests/Fixtures/expected/order-pilot.trace.json`. `phone.normalize` runs on the test-only `Tests\Support\PhoneNormalizeFixtureDouble` (D6); every other step runs on the real core transformers and operators. |
| CI | The latest WordPress/WooCommerce activation job runs WP-CLI with a 512M memory limit, verified before use, and capability queries fail the job when the query itself fails (D10). Versions and assertions are unchanged. |
| Decisions | ADR-0014 (accepted with corrections, D9): compilation semantics, D7 and D8. |

## Phase 1, checkpoint 1B: what exists

| Area | Delivered |
|---|---|
| Exact numbers and dates | `Engine\Number\DecimalMath`: exact, scale-insensitive comparison and rounding (`half_up`, `half_even`, `down`, `up`) on canonical strings, never negative zero, no float, bcmath or gmp. `Engine\Data\ValueComparator`: type-strict equality and ordering; decimals by value, datetimes by instant (nine fractional digits, any offset, years 1–9999). |
| Transform pipeline | `Engine\Transform\TransformPipeline`: options re-validated at execution (schema, then `validate_options`); missing skips steps that do not accept it; runtime input and output type checks; missing output only with `returns_missing`; `Domain\Transform\TransformException` codes at `<node>/transforms/<i>`; other messages kept only when they are `webhook_craft_*` codes; one budget operation per step. |
| Core transformers | `Engine\Transform\CoreTransformers`: `text.trim`, `text.upper`, `text.lower`, `text.replace`, `text.truncate`, `text.default`, `value.map`, `type.string`, `type.integer`, `type.decimal`, `type.boolean`, `number.round`, `number.to_json_number`, `collection.join`, `collection.count`, `collection.first`, `collection.last`. Case mapping uses the generated `Unicode\CaseMap` (`tools/generate-case-map.mjs`, Unicode 17.0), not mbstring. Text results are bounded by the 512 KiB body limit. `phone.normalize` is deferred to Phase 4 (no runtime dependency in 1B). |
| `json_number` (ADR-0010) | Output-only `ValueType::JSON_NUMBER`, `DataValue::json_number()`, written as exact digits by the payload serializer only; rejected in field, transformer-input and operator definitions and, by the validator, in condition operands and query values. |
| Templates | `Engine\Payload\TemplateInterpolator`: scalars only (decimals exact, booleans `true`/`false`, datetimes as RFC3339), null and containers are errors, a missing reference makes the template missing, values never re-parsed, bounded output. |
| Conditions | `Engine\Condition\ConditionEvaluator` and `CoreOperators` (the 16 §9 operators): short-circuit groups, missing makes every rule false (right operand skipped), runtime operand checks with stable codes, no coercion, shared budget. Operand nodes are evaluated by a caller-supplied closure; the node compiler supplies it in 1C. |
| Decisions | ADR-0013 (accepted, D4): runtime semantics that ARCHITECTURE.md leaves open. `docs/PHASE_1_PLAN.md`: `phone.normalize` deferred to Phase 4, runtime dependency policy, and how the 1C pilot fixture is tested without weakening it. |

### Checkpoint 1B round-2 review corrections (Codex review of `1bec7a1`)

- F9: `TransformPipeline` checks the byte length of a present string input against the 512 KiB body limit before any transformer callback runs (`webhook_craft_value_too_large` at the step), whatever type the transformer returns. Output checks are unchanged.
- F10: the validator rejects a template token whose type can only be null, an object or a list (`webhook_craft_template_reference_not_scalar` at the template path). A nullable scalar is still valid at publish time; null fails at runtime with `webhook_craft_template_reference_null`.

### Checkpoint 1B round-1 review corrections (Codex review of `7e96f22`)

Product-owner decisions on PR #16: D4 (A) accepted ADR-0013; D5 (C) evaluation errors are built only by a code-validating factory, with PHPCS rules unchanged; D6 (A) recorded the `phone.normalize` deferral and the runtime dependency rule.

- F1: renamed a test helper that clashed with PHPUnit's final `TestCase::run()`. The suite now also runs locally with the locked PHPUnit 10.5.67.
- F2: every exception a transformer throws is rebuilt at its step and keeps only a stable code.
- F3: `text.trim` is linear on long internal whitespace runs.
- F4: the validator tracks `json_number` through maps, lists and objects, and rejects it in templates, transform steps, conditions and query values.
- F5: template literal text and values are measured before they are appended.
- F6: text inputs are bounded before work starts; every string output is checked for size and UTF-8.
- F7: every core transformer has a tested synthetic example.
- F8: lint now passes because of D5.

Not in 1B, deliberately: node compilation, missing-value policy execution, map/filter iteration, traces and the end-to-end fixture (1C); `phone.normalize` (Phase 4); registering the core transformers and operators with WordPress (later phase). The validator tests still use the stub catalog; the real transformers and operators are tested directly.

## Phase 1, checkpoint 1A: what exists

| Area | Delivered |
|---|---|
| Data resolution | `Domain\Contracts\DataProviderInterface` (`definition`, `supports`, `resolve`); `Domain\Data\ResolutionContext` (the event only; the memo is private to the resolver); `Engine\Data\FieldReference` (root, bare `item`, `item.<field>`, `index`; nothing else); `Scope` (root or innermost element); `FieldResolver`: registry lookup, trigger provider scoping, contextual availability (`supports`), declared type and nullability checks, missing preserved, per-event memoization, one budget operation per resolution, sensitivity propagation, value-free trace entries; any provider `Throwable` becomes `webhook_craft_provider_failed`, with the provider exception discarded (no chain). |
| Catalog | `Engine\Catalog\EngineCatalog` over four frozen registries (checked kind) and `FieldCatalog` (unique field IDs; provider IDs `item`/`index` reserved). |
| Strict JSON decoding | `Engine\Json\StrictJsonDecoder` (ADR-0011): own bounded parser; duplicate keys rejected at any depth; numeric-string keys kept; `{}`/`[]` distinct; invalid UTF-8, BOM, lone surrogates and control characters rejected; integers only (no fraction, exponent, `-0` or out-of-range); byte, depth and value-count limits; stable codes with byte offsets. |
| Typed serialization | `Engine\Json\JsonSerializer` (ADR-0008): writes from ordered entries without `json_encode`; empty containers, key order and numeric keys kept; exact integers; decimals and datetimes as strings; RFC 8259 escaping plus U+2028/2029; rejects missing, invalid UTF-8, excess depth and bytes (512 KiB payload, 256 KiB configuration). |
| Validation | `Engine\Validation\FlowValidator` (ADR-0012): every v1 schema rule plus semantic rules (registered trigger, transformer and operator IDs; option schemas and `validate_options`; static type compatibility for transforms and operands; duplicate and reserved keys at any depth; reference validity and scope; template grammar; node, depth, transform, entry, condition and size limits; numeric contract; missing-value policy constraints). Ordered, path-addressed, value-free errors, capped at 50. |
| Option schemas | `Domain\Registry\OptionSchema`: closed JSON Schema subset, enforced when trigger and transformer definitions are created. |
| Templates | `Engine\Payload\TemplateParser`: grammar only (`{{ref}}`, `\{{` escape, unclosed tokens rejected). Interpolation is 1B. |
| Evaluation context | `Engine\Evaluation\EvaluationContext` (clock read once and frozen, validated locale, timezone, highest sensitivity seen), `EvaluationBudget` (5,000 operations, depth 32, 500 elements per collection), `EvaluationException` (code and JSON Pointer), bounded value-free `EvaluationTrace`. |
| Plan and ADRs | `docs/PHASE_1_PLAN.md` (checkpoints, acceptance criteria, transformer matrix); ADR-0010 (decimals as JSON numbers, proposed design, no AST change), ADR-0011 (strict decoding), ADR-0012 (validation architecture). Accepted by decision D1 (2026-12-17); ADR-0010 as the 1B direction. |

Not in 1A, deliberately: transformer implementations, template interpolation, condition evaluation (1B); payload compilation, map/filter iteration, missing-value policy execution, redacted traces, the end-to-end fixture (1C); real WordPress/WooCommerce providers and triggers, REST, UI, persistence, queue, transport and AI (later phases). In tests, transformers and operators are stubs that carry definitions only.

### Checkpoint 1A review corrections

| # | Finding | Change | Evidence |
|---|---|---|---|
| 1 | Condition operands | `OperatorDefinition` declares left types, right types and an `OperandRelation` (`none`, `same_type`, `element_of`, `independent`). `OperandCompatibility` classifies each side and the relation as always, runtime or never; only never is an error (`operand_type_mismatch`, `operands_incompatible`). Element types come from typed list fields, literal lists and map outputs. | `OperandCompatibilityTest`; validator cases for `in`/`not_in`, same-type mismatch, right-type mismatch, ordered comparisons, nullable runtime checks; definition contract tests |
| 2 | Scalar collection references | Bare `item` (`FieldReference::ELEMENT`); optional `item_type` on list fields (object implied by an item schema); `Scope` carries element type, schema and source sensitivity; the resolver and validator check element types and never coerce; templates accept a scalar `item`. | Resolver and validator tests for typed, untyped and object elements, out of scope, nested scopes, template use |
| 3 | Consistent resource limits | Shared depth semantics (scalars count at their level) in decoder, serializer and `JsonLimits`; identical value, depth, number and type rules for JSON text and `DataValue` input with the same codes; 256 KiB on the canonical serialization for both, behind a 1 MiB raw-input guard; serializer checks size before escaping; URL and header values limited in bytes. | Boundary tests through both entry points (depth 64/65, 20,000/20,001 values, 262,144/262,145 canonical bytes, safe-integer bounds); serializer allocation tests; URL/header byte cases |
| 4 | Provider boundary and sensitivity | `Throwable` boundary around `supports()` and `resolve()`; the provider exception is discarded, never chained; memo private to the resolver (WeakMap per event) and re-checked on every read; failures not memoized; elements inherit source sensitivity. | Failing providers (exception with chained cause, `TypeError`, `Error` in `supports()`), leak assertions on the whole exception string, memo isolation, sensitivity tests |
| 5 | Option schema declarations | `assert_supported()` rejects null and mistyped keyword values, negative or contradictory bounds, malformed `required`, duplicate or contradictory enums, invalid nested schemas and defaults that fail their own node; differences from JSON Schema documented. | 29 malformed-declaration cases and a valid declaration with defaults and enums |
| 6 | Strict parser assurance | Differential tests against ext/json: 300 generated documents (five flag sets), 1,800 mutations, hand-picked Unicode, surrogate, UTF-8, number, trailing and duplicate-spelling cases, pathological bounded inputs, decoder reuse. | `StrictJsonDecoderDifferentialTest` |
| 7 | Architecture decisions | Review recommendations recorded in ADR-0010 (1B scheduling, outbound vs configuration JSON), ADR-0011 (assurance tests, input guard) and ADR-0012 (amendments A–E); plan and matrix updated. Accepted later by decision D1. | `docs/adr/`, `docs/PHASE_1_PLAN.md` |

### Checkpoint 1A round-1 review corrections (Codex review of `b8f3d78`)

| ID | Finding | Change | Evidence |
|---|---|---|---|
| F2 | Invalid options reached callbacks after error overflow | Validity uses a count of every reported error, not the stored list; non-`Exception` throwables from `validate_options()` map to `webhook_craft_invalid_transform_options` | Callback count with and without 51 prior errors; `TypeError` callback |
| F3 | Whole objects lost personal sensitivity | `FieldDefinition::contained_sensitivity()` (nested schemas included) for whole roots, bare `item` and `item.<field>` | Whole list, bare item, nested list and field reads; evaluation maximum |
| F4 | Rejected provider values were cached | Full check before memoizing; shallow re-check on hits | Wrong type and forbidden null, then a successful retry in the same context |
| F5 | Typed lists skipped element checks | Element type and non-null checks; present declared members checked recursively; bounded walk | Mixed lists, null elements, mistyped members, absent and undeclared members, 20,000/20,001 bound |
| F6 | Disallowed types satisfied a relation | Relation uses only accepted types per side; disjoint `same_type` contracts rejected | Nullable date `gte` decimal rejected; nullable date `gte` date accepted; contract case |
| F7 | List defaults kept wrong element types | `StaticType::union()` merges elements; schema kept only when guaranteed | `in` with `[1]`, `["x"]`, `[]`; map with `[]`, object and mixed defaults |
| F8 | URL whitespace diverged from the schema | ECMAScript `\s` set in the PHP pattern | Shared fixture run by PHPUnit and Ajv |
| F9 | Scoped references exceeded 100 characters | Whole-reference limit; item field IDs over 95 bytes rejected | 100/101-character references; registration case |
| F10 | Malformed keys broke error encoding | Parent pointer for malformed keys in `JsonLimits` and the serializer; string values checked | Errors encode with `JSON_THROW_ON_ERROR`, including limit failures below a malformed key |
| F11 | Option errors accumulated before the cap | `OptionSchema::validate()` limit; remaining budget passed | 100 rows × 2 required fields stop at 51 with stable order |

Decision D3 (B) is applied: the `ExceptionNotEscaped` exclusion lists five Engine files instead of `src/Engine/*`.

### Checkpoint 1A round-2 review corrections (Codex review of `26a552b`)

| ID | Finding | Change | Evidence |
|---|---|---|---|
| F12 | Null alone admitted an incompatible transform | `StaticType::accepted_as_transform_input()`: a shared non-null type is required whenever a non-null input is possible; null-only input needs explicit null support. Operator semantics unchanged. | Nullable date into string-or-null rejected at `/payload/transforms/0`; nullable strings, null-only inputs with and without null support, mixed and date-or-null outputs |
| F13 | Referenced list slots could change after validation | `DataValue::list_of()` copies elements by value | Reassigned slot (other type and same type): memoized and fresh reads keep the snapshot; provider call count |
| F14 | A referenced schema entry could desynchronize sensitivity | `FieldDefinition` stores a by-value copy of the item schema; empty stays empty, distinct from null | Reassigned top-level and nested entries; schema and contained sensitivity agree |
| F15 | The comparison fixture never shared null | Both operands use `on_missing: null` | Validator test |
| F16 | Status contradicted D1 | This document | — |

### Checkpoint 1A checks (GitHub Actions, PR #11, at `09aa81c`)

Counts below are from the approved and merged head `09aa81c`.

| Check | Result |
|---|---|
| JS lint, typecheck, Jest (71), build | ✅ |
| PHPCS/WPCS and PHPCompatibilityWP | ✅ PHP 8.1 and 8.4 |
| PHPStan level 8 | ✅ (deliberate negative-test arguments are listed in `phpstan.neon.dist`; nothing else is suppressed) |
| PHPUnit | ✅ 483 tests, 10,009 assertions on PHP 8.1 and 8.4 (all Phase 0 and earlier 1A tests preserved) |
| wp-env activation matrix (3 environments, unauthorized-user check) | ✅ |
| Local PHP | ⛔ not available on the development machine; PHP checks run in CI only |

## Phase 0: what exists

| Area | Delivered |
|---|---|
| Plugin entry and lifecycle | `webhook-craft.php` checks PHP 8.1, WordPress 6.6 and the autoloader before loading modern code. Activation is refused, without a fatal error, on unsupported platforms and on multisite network activation. Activation grants the 7 `webhook_craft_*` capabilities to administrators. Deactivation preserves data. No tables, scheduled actions, options or sends. |
| Composition root | `Bootstrap\Plugin` (constructor DI, boots once) wires only the admin health screen. No service locator. |
| Admin | One menu page (`webhook_craft_manage_settings`). The React bundle is enqueued only on that screen, from the generated `index.asset.php`. The read-only System health panel shows versions, whether WooCommerce, the Abilities API and the AI Client are present (detection only), whether sodium is available, and the master key status (never its value). A notice states that flows and delivery are not available. |
| Domain contracts (pure PHP) | `DataValue` / `ValueType` (missing, null, "", false, 0, decimal string, `{}` and `[]` all distinct; objects as string-keyed ordered entries; strict RFC3339; exact integer parsing, ADR-0008/0009), `FieldDefinition`, `Sensitivity`, a generic `Registry` (duplicate, wrong-kind and post-freeze rejection, deterministic catalog), `StableId`, Trigger/Provider/Transformer/Operator definitions, `EventEnvelope` (count and byte-bounded context, ADR-0003) / `EntityReference` / `SampleReference`, `TransformContext`, and the `Clock`, `Trigger`, `EventSink`, `Transformer` and `ConditionOperator` interfaces. `FlowSchema` holds the version and the §7.2 caps. |
| AST v1 schema | `schema/flow-definition.v1.schema.json` (JSON Schema 2020-12) is the shared structural contract for **publishable** definitions: non-empty condition groups, reserved keys rejected at any depth in configuration JSON, and safe-integer-only numbers. `admin/src/types/ast.ts` holds the matching TypeScript types. The structural and semantic split is tabulated in ADR-0007. |
| Synthetic fixtures | The canonical flow (§7.1), a synthetic order 1042 sample keyed by field ID, and the expected §16 A payload. |
| Toolchain | Pinned npm lockfile and `composer.lock` (resolved at the PHP 8.1.0 platform). Composer config for PHPCS/WPCS, PHPCompatibilityWP, PHPStan level 8 and PHPUnit 10. ESLint, strict TypeScript, Jest, `wp-scripts build`, wp-env (WordPress 6.6.2, PHP 8.1). CI: JS job, PHP 8.1/8.4 job, and wp-env activation on 3 environments (with and without WooCommerce), including an unauthorized-user check. |
| ADRs | `docs/adr/0001`–`0009`: compatibility and toolchain, master key, event capture, outbox and retry, AI exposure, packaging, AST interpretations, typed value representation, numeric precision. All **Accepted** on 2026-12-16 as the architectural baseline; provisional floors and deferred items are recorded in each ADR. |

Not implemented, deliberately: data providers and resolver, compiler, conditions, transformers (Phase 1); persistence, vault, queue, transport, triggers (Phase 2); REST and flow UI (Phase 3); WooCommerce adapter (Phase 4). `DataProviderInterface` / `ResolutionContext` move to Phase 1, and `TransportInterface` / `QueueInterface` to Phase 2, so Phase 0 does not ship empty DTO skeletons. The `webhook_craft_register_integrations` action is not fired yet, because there is nothing to register. Uninstall cleanup is deferred: capabilities granted to administrators remain after uninstall until the Phase 5 opt-in cleanup (added in 5A, ADR-0027).

## Checks actually run

Local (Node 22.22.3) and in GitHub Actions on PR #10:

| Check | Result |
|---|---|
| `npm run lint:js` | ✅ pass (0 problems) |
| `npm run typecheck` | ✅ pass |
| `npm run test:js` | ✅ 50/50 tests pass in 3 suites (schema, fixtures, boot data) |
| `npm run build` | ✅ `index.js` about 3 KiB plus `index.asset.php` (deps: react-jsx-runtime, wp-components, wp-element, wp-i18n). No bundled React. |
| `npm audit --omit=dev` | ✅ 0 vulnerabilities (all 16 low/moderate findings are in dev tooling; see ADR-0001) |
| `composer lint:php` (WPCS 3.4.1, PHPCompatibilityWP) | ✅ pass in CI on PHP 8.1 and 8.4 |
| `composer analyse` (PHPStan 2.4.0, level 8) | ✅ pass in CI. Two negative tests that pass deliberately invalid arguments are listed under `ignoreErrors` in `phpstan.neon.dist`; no other errors are suppressed. |
| `composer test:php` (PHPUnit 10.5.67) | ✅ 132 tests (including data-provider cases), 1,864 assertions, in CI on PHP 8.1 and 8.4 |
| wp-env activation | ✅ in CI on WordPress 6.6 / PHP 8.1 without WooCommerce, WordPress 6.6 / PHP 8.1 with WooCommerce 9.0.0, and the latest WordPress / PHP 8.3 with the latest WooCommerce. Each job activates, checks capabilities, deactivates, reactivates, loads the admin screen as an administrator, checks that the bundle stays off the dashboard, and checks `debug.log`. It also checks that **editor and subscriber users get HTTP 403** on the plugin screen with no plugin markup or boot data (all three environments), and that the editor role has no `webhook_craft_*` capability. |
| PHP checks on this machine | ⛔ Not run locally: PHP, Composer and Docker are not installed. |

Fixes found by the first CI runs and applied on the branch: generic `list<…>` and `class-string<T>` parameter types moved to `@phpstan-param` (the WPCS docblock sniff requires the native type), docblock alignment, two PHPStan level 8 findings in `AdminPage` (non-empty script URL and dependencies), and two CI script issues (wp-env swallowed `--version` when pinning WooCommerce 9.0.0, and WooCommerce 9.0 redirects the first admin request to its setup wizard).

## Phase 0 review corrections (findings 1–8)

| # | Finding | Change | Evidence |
|---|---|---|---|
| 1 | Typed object representation | `DataValue` objects are ordered `[string key, value]` entries. `object_from_entries()` (lossless; rejects duplicate and non-string keys) and `object_of()` (PHP integer keys converted back to their exact text). New accessors: `object_entries`, `object_keys`, `object_get`, `list_items`. Readonly properties. Serializer contract documented in ADR-0008. | `DataValueTest`: numeric-string keys `"0"`/`"1042"`/`"1043"`, mixed key types and order, a decoded JSON round trip, nested objects and lists, `{}` vs `[]`, duplicate and malformed entries, immutability |
| 2 | Strict datetime validation | Calendar date, time and offset range checks with leap years; fractions of 1–9 digits and explicit offsets kept as given; unsupported forms documented (ADR-0008). Regex anchors use `\z` everywhere (no trailing newline). | `DataValueTest`: 11 valid and 23 invalid cases, including `2026-02-30T10:00:00Z` and `2026-99-99T25:70:00Z` |
| 3 | AST structural validation | `minItems: 1` on condition groups (top level, nested, filters); recursive `jsonValue`/`jsonKey` for literal values, default values and options; publish-only scope and the structural vs semantic table in ADR-0007. | `schema.test.ts`: 9 new tests fail against the old schema and pass now; `CoreBoundaryTest` checks the schema against `FlowSchema` |
| 4 | Numeric precision | ADR-0009: PHP `int` full range at runtime with `integer_from_string()` overflow rejection; decimals only as strings, rejecting negative zero at any scale; configuration numbers limited to ±(2^53 − 1) integers; large IDs as strings; no floats. | `DataValueTest` boundaries (`PHP_INT_MAX`/`MIN`, overflow, `-0.00`), `schema.test.ts` boundaries (±`MAX_SAFE_INTEGER`, ±1 beyond, fractions at depth) |
| 5 | Bounded event envelope | 256-byte limit per context value and 2,048-byte limit for all context, measured in bytes; stable codes `webhook_craft_context_value_too_large` and `webhook_craft_context_bytes_exceeded` (ADR-0003). | `EventEnvelopeTest`: exact limits accepted, +1 byte rejected, multibyte counted in bytes, decimal values, aggregate limit |
| 6 | Runtime extension compatibility | `mb_strlen()` replaced by PCRE code-point counting, which also rejects invalid UTF-8. Runtime extension review in ADR-0001; `ext-mbstring` stays dev-only (PHPUnit needs it). `composer.json` and `composer.lock` are unchanged. | `DefinitionTest` (191 vs 192 code points, 4-byte characters, invalid UTF-8); `CoreBoundaryTest::test_runtime_code_does_not_require_optional_extensions` |
| 7 | ADR resolution | Review recommendations recorded in ADR-0001 to 0005 and 0007, plus the index. At final acceptance, all nine ADRs were marked **Accepted** and `ARCHITECTURE.md` §10 was changed to `X-Webhook-Craft-Delivery-Id` with product-owner approval. | `docs/adr/README.md` |
| 8 | Final verification | All checks rerun; unauthorized-user admin test added to CI. | Table above |

## Resolved ADRs

ADR-0001 to ADR-0009 were accepted on 2026-12-16 (see `docs/adr/README.md`). Kept as recorded: the PHP 8.1 / WordPress 6.6 floors stay provisional until the release test matrix confirms them; the DataViews evaluation is in Phase 3; key rotation is in Phase 2; the outbox, packaging and AI open questions are in their phases. `ARCHITECTURE.md` §10 now names the delivery header `X-Webhook-Craft-Delivery-Id`.

## Phase 1 considerations (required at Phase 0 acceptance)

1. **Decimal serialization as JSON numbers (ADR-0009):** evaluated in checkpoint 1A. ADR-0010's opt-in `number.to_json_number` output type, written as exact digits, was accepted as the direction for checkpoint 1B (decision D1, 2026-12-17); the default stays strings. The implementation is reviewed in 1B, which needs its own start approval (D2). No AST change has been made in 1A.
2. **Duplicate-key policy for imported JSON (ADR-0008):** implemented in checkpoint 1A. The strict decoder (ADR-0011) rejects repeated keys at any depth with `webhook_craft_json_duplicate_key` and a byte offset. ADR-0011 was accepted by decision D1 (2026-12-17).
3. **PHP semantic validator:** implemented in checkpoint 1A (ADR-0012, accepted with amendments by decision D1). The serializer that follows ADR-0008 is implemented; payload compilation is 1C.

## Open issues and release blockers

1. Local PHP tooling is optional: contributors without PHP 8.1+, Composer and Docker rely on CI for the PHP and activation checks.
2. The draft (incomplete definition) check is a separate, looser validator in Phase 3. The schema covers publishable definitions only.
3. Carried over from `docs/DECISIONS.md`: slug and trademark clearance; DataViews compatibility on the WordPress 6.6 floor (to verify in Phase 3); hosting checks for the queue and crypto.
4. Before submission to WordPress.org (not authorized): slug and name clearance, the `Contributors` username in `readme.txt`, and whether to ship `composer.json` (a Plugin Check warning, `docs/PLUGIN_CHECK.md`).

## Next phase

Phases 2, 3 and 4 are complete. Phase 3 (React admin) finished on 2026-12-20 with checkpoints 3A (REST core), 3B1 (credentials, settings, health), 3B2 (deliveries, replay, test sends), 3C1 (editor frame), 3C2 (visual builders), 3D1 (operations UI) and 3D2 (browser tests). Phase 4 (WooCommerce pilot, `docs/PHASE_4_PLAN.md`) finished on 2026-12-21 with checkpoints 4A (converter catalog), 4B (WooCommerce adapter), 4C (checkout browser tests and pilot payload) and 4D (WordPress triggers). Phase 5 (hardening, `docs/PHASE_5_PLAN.md`) finished on 2026-12-22 with checkpoints 5A (retention, uninstall and settings), 5B (privacy and reveal), 5C (operations and scale) and 5D (release readiness). Phase 6 (agent-ready core beta, `docs/PHASE_6_PLAN.md`) is in progress: checkpoint 6A (Abilities adapter and discovery tools) is complete, and 6B (read, draft and log tools) is in review; see `docs/ROADMAP.md`. Before any live traffic, a controlled, authorized test must confirm cURL address pinning against a real endpoint (ADR-0018).
