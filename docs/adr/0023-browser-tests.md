# ADR-0023: Browser tests with Playwright (checkpoint 3D2)

- Status: **Accepted with corrections** (D52: A, 2026-12-20, PR #31; decided by Claude and Codex under the product owner's delegation). It records decisions D32, D48, D49 and D50, made by the product owner, and D51. The corrections are the round-0 review findings: every dialog and panel the tests open is scanned (F1), and every credential answer the browser receives, the list after each change, and every field on the page are checked for both synthetic secrets (F2).
- Date: 2026-12-20
- Relates to: ARCHITECTURE.md §5 and §17.3 (admin end-to-end tests); `docs/UI_UX.md`; ADR-0001 (toolchain); ADR-0022 (DataViews, whose browser check on WordPress 6.6 this suite provides); decisions D32, D46, D47 to D50; `docs/PHASE_3_PLAN.md` checkpoint 3D2.

## Context

The admin application is tested with Jest in jsdom, which does not lay out pages, run real focus handling, or load the WordPress scripts the plugin declares as externals. ARCHITECTURE.md §5 and §17.3 call for Playwright tests of the admin in a clean WordPress, and D32 chose `@playwright/test` with `@wordpress/e2e-test-utils-playwright` as development dependencies, run in a wp-env CI job, with this ADR recording versions and size.

## Decision

### Packages (development only; never in the release zip)

| Package | Version (exact) | Licence | Unpacked | Notes |
|---|---|---|---|---|
| `@playwright/test` | 1.66.0 (2026-12-10) | Apache-2.0 | 60 KB, plus `playwright-core` 14 MB | Already in the lockfile as a dependency of `@wordpress/scripts` 38, at the same version |
| `@wordpress/e2e-test-utils-playwright` | 3.5.0 (2026-12-16) | GPL-2.0-or-later | 1 MB, plus `lighthouse` 21 MB and small helpers | Already in the lockfile through `@wordpress/scripts`; its peer `@types/node` is installed |
| `@axe-core/playwright` | 4.14.1 | MPL-2.0 | 49 KB, plus `axe-core` 3.4 MB | D49. `axe-core` 4.14.1 is already in the lockfile through the WordPress lint rules |

Listing them directly changed the lockfile by 22 lines: no new package except `@axe-core/playwright`. Each is pinned exactly, as the other development dependencies are, and maintained by Microsoft, the WordPress project and Deque respectively, with releases in the last month. Apache-2.0 and MPL-2.0 are compatible with GPL for development tools; none of this code is shipped (`.distignore` excludes `tests/`, `node_modules/` and `.wp-env.e2e.json`). CI downloads Chromium for each run (`npx playwright install --with-deps chromium`).

### What runs, and where (D48)

- A separate disposable site, `.wp-env.e2e.json` (port 8892), never the development or integration site. It defines `WEBHOOK_CRAFT_E2E_SITE`, and the seed script refuses any site without it.
- CI job `e2e` on WordPress 6.6.2 / PHP 8.1 (the floor) and latest / PHP 8.3, after the JS and PHP jobs, with Chromium only. The browser runs in another timezone than the site, so dates are checked to follow the site (D47).
- No retries: a flaky test is a failure to fix. Traces and screenshots of failed tests are kept for 7 days as a CI artifact; they hold synthetic data only.
- Each run makes its own master key (`openssl rand -base64 32`), masked in the log, written to an ignored override file and removed with the environment.

### Nothing is sent (D50)

The browser site never sends:

1. It is not a production site (`WP_ENVIRONMENT_TYPE` is `local`), so the send gate holds every delivery (ADR-0018).
2. `WP_HTTP_BLOCK_EXTERNAL` makes WordPress refuse outbound HTTP.
3. The plugin has no switch to replace its transport. Deliveries to look at are written by a test-only script (`tests/E2E/seed.php`, loaded through `wp eval`): a published, enabled flow sending to `example.com`, and one delivery each that was accepted, failed with HTTP 500, ended uncertain, and is waiting, with their attempt rows.

The browser tests check how these appear and what the admin lets a person do with them. That sending retries with the same body, and that an uncertain delivery is never sent again in safe-only mode (§17.3 item 4), stays proven by the integration suite with its fake transport (`DeliveryWorkerTest`, `TransportTest`).

### Accessibility (D49)

Every screen, panel and dialog the tests open is scanned with axe against WCAG 2.0 and 2.1, levels A and AA, limited to the plugin's container and its dialogs; WordPress's admin menu and toolbar are not ours to fix. Any violation fails the test. The tests also find every control by its accessible name, which fails for an unlabelled control.

### Coverage (ARCHITECTURE.md §17.3)

| Item | Covered here | Elsewhere |
|---|---|---|
| 1. Standalone install, create a post flow from the empty list | Yes (the plugin is installed without WooCommerce) | Activation job |
| 2. WooCommerce order payload, map, join, converter chain; preview matches the fixture and never sends | Preview of a post flow, checked to write no delivery | The WooCommerce part is Phase 4 |
| 3. Incomplete draft, publish refused with the place of the problem, fix, publish, enable | Yes: a saved incomplete draft shows its problem on the tab, and Publish stays unavailable until it is fixed | — |
| 4. Event, scheduler with a test transport, retry with the same body, uncertain not resent | History and detail of seeded results; cancel and replay confirmations | Sending: integration suite (D50) |
| 5. Credentials, masking, secrets never returned; pause and resume; replay confirmation; accessibility and localisation | Yes: the answers to create, replace and revoke, the list after each, and the page's text and field values never hold either secret; localisation is checked through the site timezone (D47) and translatable labels | — |

A user holding only the capability to read logs is checked to see the delivery screens only, without replay or cancel.

## Consequences

- About 7 more minutes of CI per pull request run, in two parallel jobs; free while the repository is public, about $0.08 per run otherwise.
- The suite adds a browser check of DataViews on WordPress 6.6, which ADR-0022 left open.
- Running locally needs Docker: `npx wp-env --config=.wp-env.e2e.json start`, then `npm run test:e2e`, with a master key in `.wp-env.e2e.override.json`.

## Alternatives considered

- **A test-only transport switch in the plugin** (D50, rejected): it would ship a way to replace the real sender, which a mistaken or malicious constant could turn on.
- **Latest WordPress only** (D48, rejected): a screen that breaks only on the 6.6 floor would go unnoticed.
- **Hand-written accessibility checks only** (D49, rejected): they miss contrast, duplicate IDs and similar rules that a scanner covers.
