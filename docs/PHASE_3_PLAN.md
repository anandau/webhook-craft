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
| D35 | ADR-0019 and the 3A criteria | Accepted with corrections (B): write responses from written values, stored previews bound to their lock version, paged revision history; the exact-JSON-text API and draft issues from the publish validator accepted explicitly |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **3A** REST core | Catalog; flows list, create, detail, draft save and rename, publish, enable, disable, delete; revisions; preview samples; preview (ADR-0019) | Deliveries, credentials, settings, health routes; any UI |
| **3B** REST operations | Credentials (create, rotate, revoke; write-only secrets); delivery list and detail (safe history), cancel and replay; test send through the send gate; settings (global pause, resume acknowledgement, origin re-record); health; destination host and delivery counts in the flow list | UI |
| **3C** Editor UI | Admin shell and routing; flows list (DataViews, D33); five-tab editor (trigger, conditions, payload tree with transform chains, destination, delivery); preview drawer; lossless JSON handling of definitions | Operations screens |
| **3D** Operations UI | Delivery history and detail, replay and cancel; credentials; settings and health with the resume acknowledgement; Playwright end-to-end tests in CI (D32) | Phase 4 WooCommerce work |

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
