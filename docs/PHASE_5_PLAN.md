# Phase 5 plan: operational hardening and release readiness

Issue: #6. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). Phase 4 was completed on 2026-12-21 (PR #36). This plan splits Phase 5 into four reviewed checkpoints. Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources:
- ARCHITECTURE.md:
  - §11.2 step 7 (retention);
  - §12 (security, privacy and operational safety);
  - §14.3 and §14.4 (history, settings and health);
  - §15 (lifecycle, uninstall and operational commands);
  - §17.2 and §17.4 (integration, performance and release gates);
  - §18 (the Phase 5 gate).
- `docs/ROADMAP.md`: Phase 5 gate and launch decision.
- Earlier work handed to Phase 5:
  - ADR-0006: release zip, `LICENSE` and `readme.txt`;
  - ADR-0016: `data_subject_ref` and `expires_at`;
  - ADR-0020 and ADR-0021: retention and the remaining §14.4 settings;
  - D38: delivery reveal with an audit record;
  - D58: release zip and Plugin Check;
  - ADR-0022: DataViews lazy loading, to be revisited.

The same rules apply as in earlier phases:
- No real endpoint, store, customer data or production send.
- Nothing is sent from a source hook, a preview, a save, an export or a privacy request.

## What already exists

These parts of the Phase 5 scope were built earlier and are not rebuilt here. Phase 5 adds only the tests or documentation they still lack.
- **Environment and clone safeguards:** the send gate in ADR-0018 refuses to send on a non-production site or when the site's origin changed. Sending resumes only after an administrator acknowledges it.
- **Global pause:** D36.
- **Health:** ADR-0020.
- **Migrations:** lock-guarded and versioned. A failed migration fails closed.
- **The scheduler:** Action Scheduler, with the watchdog.
- **Multisite:** network activation is refused.
- **Capture overhead:** measured in 4B (`docs/PERFORMANCE.md`).

## What Phase 5 does not do

- **The live-traffic gate:** live traffic stays disabled until the product owner separately authorizes it. The controlled address-pinning test against a real endpoint (ADR-0018) waits for that authorization.
- **Issue #6 items dropped by D65:** validating a sanitized pilot contract and measuring a pilot baseline. There is no live-site pilot.
- **WordPress.org submission, slug and trademark clearance:** these need separate authorization. Phase 5 prepares the files only.

## Product-owner decisions for Phase 5

| ID | Decision | Proposed choice |
|---|---|---|
| D66 | Checkpoints | The four checkpoints 5A–5D below |
| D67 | Retention | History and frozen requests kept 30 days by default, configurable 1–90 days (§11.2 step 7). Queued or retrying work older than 7 days is cancelled without a send, with the reason `webhook_craft_waiting_expired` (no new status; §11.1). Purging runs in batches of 200 terminal rows; a delivery with replays is kept until its replays are purged. Response excerpts stay off and are not stored (no setting in Phase 5) |
| D68 | Privacy subject mapping and erasure | A delivery records a keyed hash of its data subject: the registered user ID, or the normalized billing email for a guest order. The key is derived from the master key, so the hash is useless without it. The subject's identity is also kept encrypted with the vault, so a key rotation can re-hash it. The WordPress exporter lists the subject's deliveries (time, trigger, status; the frozen body only with the site owner's export). The eraser deletes their frozen requests, cancels their waiting sends, and clears the subject hash; counts without personal data are kept. Already-sent requests cannot be recalled, and the privacy guide says so |
| D69 | WP-CLI | `wp webhook-craft health`, `reconcile --limit=`, `prune --dry-run`, `pause` and `resume --confirm` (§15). No command prints a secret, URL or payload, or sends without the same confirmation as the admin |
| D70 | Release files | Add the GPL-2.0-or-later `LICENSE` and a `readme.txt` now, marked not for submission until the slug is cleared. A script builds the zip from a clean checkout. CI installs that zip on a clean WordPress (6.6 and latest) without Node or Composer and runs WordPress Plugin Check, failing on errors and listing warnings |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **5A** Retention, uninstall and settings | **Retention (D67):** the retention setting; a batched purge job; the 7-day cap on waiting work; dedupe loss after a purge disclosed in the settings help. **Uninstall:** a deletion opt-in setting, off by default; with it, uninstall removes only the plugin's own tables, options, capabilities and scheduled actions, and never other plugins' scheduler records (§15). **Docs:** how to purge manually when uninstall keeps data. **Settings UI:** the new settings | Response excerpts and skip logs (not stored) |
| **5B** Privacy and reveal | **Privacy (D68):** subject mapping at capture for order, user and comment events; the WordPress personal-data exporter and eraser; an erased request can never be replayed (§17.2). **Reveal (D38):** of a delivery's frozen request for `webhook_craft_view_sensitive`, with an audit record (who and when, never the content). The auth header stays hidden. **Privacy guide text:** for the site's privacy policy | Response bodies (never stored) |
| **5C** Operations and scale | **WP-CLI (D69).** **Safe diagnostic export:** health as a JSON download, without URLs, personal data or secrets (§14.4). **Bounded queries (§17.4):** 10,000 historical and 1,000 due rows; history pages never load request bodies; the purge stays in batches. **Recorded in `docs/PERFORMANCE.md`:** the 10-flow and 100-item profile, and a DataViews lazy-loading measurement with a recommendation. **The WordPress 6.6 `accessibleWhenDisabled` warning:** resolved | Live monitoring or telemetry |
| **5D** Release readiness | **Release (D70):** `LICENSE`, `readme.txt`, the zip build script, and the CI install-from-zip and Plugin Check job. **Compatibility matrix:** PHP, WordPress, WooCommerce and Action Scheduler versions, from the lockfiles and the CI matrix. **Operational docs:** install, master-key setup and backup, real cron, queue monitoring, pause and resume, recovery after a site move, uninstall | Submitting the plugin; clearance of the slug, trademark or domain |

## 5A acceptance criteria

1. **The retention setting:** it accepts 1–90 days (default 30) and is refused outside that range with a stable code. Saving it sends nothing.
2. **The purge:** it deletes only terminal deliveries older than the retention period, with their attempts, in batches of 200. It never touches queued, retrying or sending rows, or a parent whose replays still exist. A test with 10,000 rows stays bounded.
3. **The 7-day cap:** waiting work older than 7 days is cancelled with `webhook_craft_waiting_expired` and no attempt, and is reported in health.
4. **Uninstall without the opt-in:** it keeps all data.
5. **Uninstall with the opt-in:**
   - It removes exactly the plugin's tables, options, capabilities and scheduled actions.
   - Other Action Scheduler records survive, as a test shows.
6. **The settings UI:** it shows retention and the uninstall opt-in, with help text about dedupe loss and data kept. The axe scan passes.
7. All CI jobs are green on the final head.

## 5B acceptance criteria

1. **Subject mapping:**
   - Order, user and comment deliveries record the keyed subject hash: user ID, or normalized billing email for guests.
   - Neither the email nor the ID is stored in clear.
2. **The exporter:** it returns the subject's deliveries through WordPress's export, for registered and guest subjects.
3. **The eraser:**
   - It deletes the frozen requests and cancels waiting sends for the subject.
   - After erasure, replay is refused with a stable code.
   - The rows keep no subject hash.
4. **Reveal:**
   - Only `webhook_craft_view_sensitive` can reveal a delivery's frozen request.
   - Each reveal writes an audit record with no content.
   - The auth header is never shown, and responses carry no-store headers.
5. **Privacy policy text:** suggested text is registered with WordPress's privacy policy guide.
6. **Tests:** integration tests for all of the above, including capability combinations. All CI jobs are green on the final head.

## 5C acceptance criteria

1. **The WP-CLI commands:**
   - They behave as their admin equivalents, respect the global pause and the resume acknowledgement, and never print secrets, URLs or payloads.
   - `prune --dry-run` changes nothing.
2. **The diagnostic export:**
   - It contains only health facts.
   - A test checks it for URLs, emails, secrets and bodies.
3. **The §17.4 bounded-query tests:**
   - They pass with 10,000 historical and 1,000 due rows.
   - Query counts and row limits are asserted, not timings.
4. **`docs/PERFORMANCE.md`:**
   - It records the 10-flow, 100-item profile and the DataViews measurement, with the environment.
   - Any change to DataViews loading follows ADR-0022.
5. **Browser tests:** they show no `accessibleWhenDisabled` warning on WordPress 6.6.
6. All CI jobs are green on the final head.

## 5D acceptance criteria

1. **The zip:**
   - It is built by one documented command from a clean checkout.
   - Its contents match ADR-0006 and `.distignore`: production autoloader, prefixed library, built assets, schema, `LICENSE` and `readme.txt`; no development files.
2. **The CI install-from-zip job:**
   - It runs on WordPress 6.6 and latest without Node or Composer.
   - It installs and activates the zip, with and without WooCommerce, and runs a smoke flow to the fake transport.
3. **Plugin Check:**
   - It reports no errors.
   - Its warnings are listed in `docs/` with a reason for each.
4. **`readme.txt`:**
   - It passes the WordPress readme validator rules that Plugin Check applies.
   - It says plainly what is and is not done: no live delivery without configuration, and no AI features yet.
5. **Operational docs and the compatibility matrix:** they are in `docs/`.
6. All CI jobs are green on the final head.

## Proposed technical choices (decided in the checkpoint ADRs)

- **Subject hash:** HMAC-SHA-256 with a key derived from the master key for this purpose, stored in `data_subject_ref`.
  - A keyed hash cannot be recomputed from itself, so the subject identity is also stored encrypted by the vault. The existing reseal job decrypts it and re-hashes it when the master key rotates.
  - During a rotation, the exporter and eraser look up both the current and the previous key's hash.
- **Purge:** runs from the watchdog's schedule, in short transactions. It keeps the newest replay chain intact (ADR-0021).
- **Reveal:** a separate REST route that decrypts on request. Nothing is cached, and the audit record goes in the plugin's own table.
- **Plugin Check:** run from CI against the built zip, never against the development tree.
