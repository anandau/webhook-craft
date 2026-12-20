# Phase 3 plan: WordPress-native admin and REST interface

Issue: #4. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). The phase is split into four reviewed checkpoints by decision D31 (2026-12-18). Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources: ARCHITECTURE.md §5, §9, §13, §14 and §17; `docs/UI_UX.md`; `docs/PRODUCT_SPEC.md`; ADR-0010 (versioned AST), ADR-0014 (compiler and trace), ADR-0015 to ADR-0018 (storage, capture, queue and transport). The server stays authoritative for validation and preview. Preview, save and import never send a request.

## Product-owner decisions for Phase 3

| ID | Decision | Choice |
|---|---|---|
| D31 | Checkpoints | Four: 3A REST core, 3B REST operations, 3C editor UI, 3D operations UI with browser end-to-end tests |
| D32 | Browser tests | `@playwright/test` and `@wordpress/e2e-test-utils-playwright` as development dependencies, run in a wp-env CI job; an ADR records the versions and size |
| D33 | DataViews | Bundle `@wordpress/dataviews` in 3C as a runtime dependency, after a full evaluation (size, licence, transitive dependencies) recorded in an ADR and approved by the product owner before it is added. WordPress 7.0 ships no public DataViews script |
| D34 | WordPress floor | Stays at 6.6 |
| D36 | Global pause | Pausing holds queued and retrying deliveries; nothing is cancelled. Resuming shows how many wait, and the administrator chooses to send or cancel them |
| D37 | Test sends | Test the flow's published revision (enabled or not), synthetic sample by default, one attempt; `is_test` rows the worker sends even if the flow is disabled; held by the same send gate |
| D38 | Delivery reveal | Deferred to Phase 5 with its audit record; 3B delivery detail stays redacted |
| D39 | Split 3B | 3B1: credentials, settings and health. 3B2: deliveries, cancel, replay and test sends |
| D40 | ADR-0020 and the 3B1 criteria | Accepted with corrections (B): every check of a settings change runs before anything is written; a completed change answers with success, with the waiting count best-effort |
| D41 | ADR-0021 and the 3B2 criteria | Accepted with corrections (B, option 1): a committed replay or test send answers with success; a replay names the replay count seen, so one view writes one replay; flow-list counts read only the page's flows |
| D42 | ADR-0022: DataViews 22.3.1 through `@wordpress/dataviews/wp` | Accepted (A): pinned, bundled through `/wp`, styles bundled, error-boundary fallback to a `wp-components` table |
| D43 | Split 3C | 3C1: admin shell, flows list, editor frame with trigger, destination and delivery tabs, preview, exact JSON (payload and conditions as checked JSON text). 3C2: visual builders for conditions and the payload tree with transform chains |
| D46 | Split 3D | 3D1: operations screens (delivery history and detail, cancel and replay, test sends, credentials, sending controls and health) and the preview step display carried over from 3C2. 3D2: Playwright browser tests in CI (D32), with their ADR, development dependencies and CI job, and the real-browser accessibility and layout checks |
| D47 | Dates | Every date and time in the admin is shown in the WordPress site timezone, labelled with the zone, never the browser's |
| D48 | Browser test versions | The browser tests run on WordPress 6.6 (the floor) and the latest version, in parallel |
| D49 | Accessibility scan | `@axe-core/playwright` as a development dependency; every screen and dialog the tests open is scanned (WCAG 2.1 A and AA) |
| D50 | Browser tests never send | The browser test site never sends; a test-only script seeds delivery records, and sending stays covered by the integration suite with its fake transport |
| D51 | Seed script database calls | The browser-test seed script (`tests/E2E/`) is exempt from the direct-database-query sniff, like the integration tests (D15); the prepared-SQL sniffs stay on, and every seed write stops the seed if it fails. Decided by Claude and Codex under the product owner's delegation |
| D52 | ADR-0023 | Accepted with corrections: every dialog and panel the browser tests open is scanned, and every credential answer, the list after each change and the page's fields are checked for the synthetic secrets. Decided by Claude and Codex under the product owner's delegation |
| D35 | ADR-0019 and the 3A criteria | Accepted with corrections (B): write responses from written values, stored previews bound to their lock version, paged revision history; the exact-JSON-text API and draft issues from the publish validator accepted explicitly |
| D44 | CI cost | Approved 2026-12-19: documentation-only changes (`docs/**`, `.ai/**`, Markdown) skip CI; a newer commit cancels the older run on the same branch (already in place); a merge to main whose exact git tree already passed in its pull request run does not run the suite again. What code changes test is unchanged |
| D45 | CI during the GitHub Actions billing outage | Temporary, from 2026-12-19 (outage confirmed: run 50467504776, "recent account payments have failed or your spending limit needs to be increased", no job started). While it lasts, a full local run of the CI matrix on the exact commit, in disposable containers, replaces "CI green" for starting reviews and for merging into main; each report gives the commit, one line per job and matrix cell, and states it is a local run. The full GitHub CI must pass on main before anything is released, packaged, deployed or activated for users. The rule ends automatically when GitHub Actions works again; every other gate is unchanged |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **3A** REST core | Catalog; flows list, create, detail, draft save and rename, publish, enable, disable, delete; revisions; preview samples; preview (ADR-0019) | Deliveries, credentials, settings, health routes; any UI |
| **3B1** REST operations: credentials, settings, health (D39) | Credentials (create, rotate, revoke; write-only secrets; enabled-flow reference counts); settings (global pause, resume acknowledgement, origin re-record, each release a send-or-cancel review, D36); health (ADR-0020) | Deliveries; UI |
| **3B2** REST operations: deliveries (D39) | Delivery list and detail (safe history), cancel and replay; test sends (D37); destination host and delivery counts in the flow list | Reveal (Phase 5, D38); UI |
| **3C1** Editor frame (D43) | Admin shell and routing; flows list (DataViews, D33, D42); editor with save, publish, enable and disable; trigger, destination and delivery tabs; conditions and payload as checked JSON text; preview drawer; lossless JSON handling of definitions | Visual builders; operations screens |
| **3C2** Visual builders (D43) | Conditions builder; payload tree with transform chains | Operations screens |
| **3D1** Operations UI (D46) | Delivery history and detail, replay and cancel; test sends; credentials; settings and health with the resume acknowledgement; preview steps on the builder rows | Browser tests; reveal (Phase 5, D38); Phase 4 WooCommerce work |
| **3D2** Browser tests (D46) | Playwright end-to-end tests in CI (D32) with their ADR; real-browser accessibility and layout checks of every screen | Phase 4 WooCommerce work |

## 3A acceptance criteria

1. Every `webhook-craft/v1` route answers 401 when logged out and 403 without `webhook_craft_manage_flows`; editors and subscribers cannot read or change flows.
2. Routes answer 503 `webhook_craft_schema_not_current` until the schema is current.
3. A draft saved through the API is returned with the same JSON values: integers up to ±(2^53 − 1), decimal strings, `{}` and `[]`, and null are kept; a non-integer number or a duplicate key is rejected as unreadable. It is stored encrypted, and its validation issues are listed with JSON pointers.
4. A stale `lock_version` changes nothing and returns 409. A completed write answers with success even if a later read would fail, and disabling needs no readable definition.
5. Publishing an invalid draft returns 422 with validation errors. Publishing a valid draft creates revision 1 and does not enable the flow. Enabling needs a published revision.
6. The flow list pages, searches, filters and sorts, sends `X-WP-Total` and `X-WP-TotalPages`, and holds no definition or URL. Revision history pages too, so every revision stays reachable.
7. A deleted flow is gone from the API.
8. A stored flow is previewed only at the `lock_version` the caller read (400 without one, 409 when it differs or changes during the read). Preview with a synthetic sample compiles the payload and plans the request with a masked URL and header names only. No HTTP request is made and no flow, delivery or attempt row is written.
9. A real post sample needs `read_post`. Personal values are withheld unless `reveal` is set and the user has `webhook_craft_view_sensitive`. Samples list only posts the user may read.
10. Errors carry stable codes and generic messages, never values, URLs or secrets.
11. Unit suite (PHP 8.1 and 8.4), PHPCS, PHPStan, the JS checks and the integration suite in CI are green on the final head.

## 3B1 acceptance criteria

1. Credentials routes need `webhook_craft_manage_credentials`; settings and health need `webhook_craft_manage_settings`. Logged out is 401; a user with every other plugin capability is 403.
2. A secret is never returned: not on create, rotate, list or error. It is stored encrypted. Members may come in any order; invalid secrets are 400.
3. The list pages and filters by status, and shows how many enabled flows use each credential.
4. Rotating a revoked credential is 409. Revoking blocks only that credential's waiting deliveries.
5. Pausing holds every delivery (`webhook_craft_paused`) and cancels nothing.
6. Lifting the pause, acknowledging the resume hold or recording the origin while deliveries wait needs `waiting: send` or `waiting: cancel`; without it the answer is 409 and nothing changes, not even a pause asked for in the same request. `cancel` cancels the waiting deliveries before the hold is lifted. A completed change answers with success even if the waiting count cannot be read afterwards.
7. Health reports schema, keys, queue, gate and scheduler without URLs or values, and answers while the schema is not current.
8. Unit suite (PHP 8.1 and 8.4), PHPCS, PHPStan, the JS checks and the integration suite in CI are green on the final head.

## 3B2 acceptance criteria

1. Delivery history and detail need `webhook_craft_view_logs`; cancel and replay need `webhook_craft_replay`; test sends need `webhook_craft_send_tests` and `webhook_craft_manage_flows`. Logged out is 401; missing any one of them is 403.
2. History pages newest first and filters by flow, state and live or test. Neither list nor detail returns a body, header value, URL path, idempotency key or secret.
3. Cancel closes only a queued or retrying delivery; one being sent is 409 `webhook_craft_delivery_in_flight`.
4. A confirmed replay queues a linked delivery with the same frozen request and the chosen key mode. Tests, unfinished deliveries, erased requests, disabled flows, revoked credentials and disallowed destinations are refused. A replay names the replay count the administrator saw: a stale or repeated confirmation is 409 `webhook_craft_replay_conflict`, so two requests from one view write one replay however they interleave. A replay or test send that was written answers 202, even if a later read would fail.
5. A confirmed test send queues the published revision once, as an `is_test` delivery with one attempt, for an enabled or disabled flow; an unpublished flow is 409. The worker sends it while the flow is disabled, not once it is deleted.
6. The flow list shows the destination host and the last 7 days of live delivery counts, without test sends, reading only the page's flows.
7. No REST request sends anything. Unit suite (PHP 8.1 and 8.4), PHPCS, PHPStan, the JS checks and the integration suite in CI are green on the final head.

## 3C1 acceptance criteria

1. The Webhook Craft screen opens for users with `webhook_craft_manage_flows` or `webhook_craft_manage_settings`, and only on that screen are its script and styles loaded. The boot data holds the REST root, a REST nonce and the user's plugin capabilities; the status snapshot only for users who manage settings. The client accepts a REST root of the page's own origin only.
2. The flows list uses DataViews with server paging, search, the enabled and trigger filters, and name or updated order; it shows state, trigger, destination host and the last 7 days of live deliveries, and offers edit, enable or disable, and delete with confirmation. An empty site explains what a flow is. If DataViews fails to render, a plain table shows the same flows and paging.
3. Definitions are read and saved exactly: member order (including keys that look like numbers), `{}` versus `[]`, null versus missing, and safe integers are kept; fractions, exponents, `-0`, unsafe integers, duplicate keys and `__proto__`, `constructor` or `prototype` keys are rejected with a code and position. Saving changes only what was edited.
4. The editor saves drafts (with the lock version read), publishes the saved draft only when it has no issues and no unsaved changes, and enables or disables a published flow. Server issues show on their tab; a stale lock version is reported without losing the unsaved changes.
5. The trigger tab edits the trigger and its options from the trigger's options schema; the destination tab edits the address, method, body format, timeout, authentication with a credential chosen by name (or by ID without the credentials capability), headers and query; the delivery tab edits attempts, retry mode, the missing-value policy and the receiver idempotency header. Conditions and payload are JSON text, checked as typed; text that is not accepted blocks saving.
6. Preview runs the saved flow at its lock version, or the unsaved text, against a synthetic or permitted record sample. It shows the masked request, header names and the payload text exactly as the server wrote it (decimals unchanged). It never sends or saves.
7. JS lint, typecheck, unit tests and build; PHP unit suites (8.1 and 8.4), PHPCS, PHPStan and the integration suite in CI are green on the final head.

## 3D1 acceptance criteria

1. The Webhook Craft screen opens for users with any of `webhook_craft_manage_flows`, `webhook_craft_manage_settings`, `webhook_craft_view_logs` or `webhook_craft_manage_credentials`. Its navigation offers only the sections the user's capabilities allow (Flows, Deliveries, Credentials, Status); an address naming another section shows the first allowed one. Every route still checks its own capability.
2. Delivery history uses DataViews (with the plain-table fallback) with server paging, newest first, and the state, flow and live-or-test filters. Rows show the delivery, state in words (never colour alone), flow, kind (live, test or replay of another delivery), attempts, last HTTP status or error code and time. The flow's editor links to its deliveries. An empty history explains how deliveries appear.
3. The delivery detail shows the trigger and safe source ID, revision, state, attempts with their outcomes, HTTP statuses, error codes, times and durations, the next attempt while waiting, and the request as method, masked address, header names, content type and body size. It never shows a body, a header value, a full address or path, an idempotency key or a secret. "Accepted" is explained as the destination's answer, not a receipt.
4. A queued or retrying delivery can be cancelled after a confirmation. A finished live delivery can be replayed after the administrator accepts that the receiver may get the data twice; the idempotency key choice (keep or new) is offered when the request carried one. The replay names the replay count the detail showed (D41), so a replay written meanwhile is reported and the detail read again. When a replay is not possible the reason is shown. Both actions need `webhook_craft_replay`.
5. From the preview, a user with `webhook_craft_send_tests` and `webhook_craft_manage_flows` can queue a test send of the published revision with the chosen sample (D37). A confirmation names the destination host and the sample, warns when the sample is a real record, and states one attempt; unsaved changes and the draft are not sent. The answer says the test is queued, not delivered.
6. Credentials list by status (active, revoked, all) with type, header name, enabled flows using each, and dates. Adding a credential or replacing a secret takes the secret in password fields inside a dialog; the secret is sent once and never shown or returned. Revoking needs a confirmation that names how many enabled flows use it, and reports the waiting deliveries it blocked.
7. The Status screen shows the sending state and offers pause, resume, the resume acknowledgement after a reactivation, and recording the site address. Releasing held work while deliveries wait (or when their number is unknown) requires choosing to send or cancel them (D36); a 409 from deliveries that started waiting meanwhile asks again with the new count. Recording the address warns that a copied site must not. Health shows schema, keys, re-encryption, send gate, queue, scheduler, failed captures and environment in words, with unknown for a part that could not be read.
8. After a preview, each builder row shows what the preview recorded for it: a node's result type with the short preview the server allowed, a transformer's output type (intermediate values by type and sensitivity only, ADR-0014 decision D8), a rule's and group's outcome, and the step where the preview failed. The preview panel lists every step. An edit, a new sample or closing the preview removes the marks.
9. Every screen handles loading, empty and error states; destructive actions are confirmed; controls have labels. JS lint, typecheck, unit tests and build; PHP unit suites (8.1 and 8.4), PHPCS, PHPStan and the integration suite are green on the final head (under D45, the local matrix while GitHub Actions cannot run).

## 3D2 acceptance criteria

1. `@playwright/test` 1.66.0, `@wordpress/e2e-test-utils-playwright` 3.5.0 and `@axe-core/playwright` 4.14.1 are exact development pins (D32, D49), recorded with versions, sizes and licences in ADR-0023. Nothing of them is in the release zip.
2. The tests run on a disposable site of their own (`.wp-env.e2e.json`), which never sends: not a production site, outbound HTTP blocked, deliveries seeded by a script that refuses any other site (D50). Each CI run makes its own master key.
3. CI job `e2e` runs them on WordPress 6.6 / PHP 8.1 and latest / PHP 8.3 (D48), without retries, and the tested-tree record waits for it.
4. Covered: creating a flow from the list; publishing refused while incomplete, then publish and enable; preview that writes no delivery; delivery history and a masked detail in the site timezone (D47); cancel and replay behind their confirmations; adding, replacing and revoking a credential without its secret ever appearing on the page or in a REST response; pausing and resuming with the waiting-deliveries choice; a log reader sees the delivery screens only, without actions.
5. Every screen, panel and dialog the tests open passes an axe scan (WCAG 2.1 A and AA) of the plugin's container (D49).
6. All CI jobs are green on the final head.
