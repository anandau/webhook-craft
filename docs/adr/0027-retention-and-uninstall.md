# ADR-0027: Retention, uninstall and their settings (checkpoint 5A)

- Status: **Accepted with corrections (D71: B, 2026-12-21, PR #39)**. It applies D67 (with the F1 correction from the PR #38 review). The corrections, from the round-0 review of PR #39: no waiting delivery older than 7 days is ever sent; replay and purge are serialized; a pass never deletes more than its batch; oversized families are reported; the purge keeps a cursor between passes.
- Date: 2026-12-21
- Relates to:
  - ARCHITECTURE.md §11.1 (delivery states), §11.2 step 7 (the watchdog), §12 (dedupe), §15 (privacy and uninstall).
  - ADR-0020 (sending controls and settings), ADR-0021 (replay numbering and confirmation).
  - `docs/PHASE_5_PLAN.md`, checkpoint 5A.

## Context

Before 5A the outbox grew without a limit, uninstalling left every table, option and capability behind, and work that waited for weeks (a site paused or held after a reactivation) would still be sent when sending resumed.

D67 sets the rules: finished deliveries are kept 30 days by default (1 to 90 allowed), waiting work older than 7 days is cancelled, purges run in batches of 200, and nothing is deleted on uninstall unless an administrator opted in. The F1 finding of the plan review added one more rule: replay numbers are found by looking for each number in turn (ADR-0021), so deleting one replay of a family would let its number be used again, and a confirmation made against the old count could be accepted twice.

## Decision

### Settings

- `webhook_craft_retention_days`: whole days from 1 to 90, default 30. A stored value that is not such a number reads as 30.
- `webhook_craft_delete_data_on_uninstall`: off unless set; per site.
- Both are fields of `PATCH /settings` (`retention_days`, `delete_data_on_uninstall`) under the `webhook_craft_manage_settings` capability. The route's schema refuses a value out of range or of another type (`rest_invalid_param`), and the controller checks the retention again before any change of the request is applied: an invalid retention changes nothing, a pause in the same request included. A write that does not stick is `webhook_craft_setting_not_saved`. `GET /settings` and every `PATCH` answer return both.
- Saving changes options only and never sends a request.

### The retention pass

It runs at the end of each watchdog run (every 5 minutes, on Action Scheduler), on a current schema only. It runs whether or not sending is allowed, because it only ends or removes local work. A failure is recorded in the dispatch health with its code (`webhook_craft_retention_failed` when there is none) and does not stop the watchdog.

1. **Waiting work that expired:** a delivery queued or waiting for a retry and created more than 7 days ago is never sent. The claim that starts an attempt cancels it instead, in the same transaction, with `last_error_code = webhook_craft_waiting_expired`, `terminal_at` now and no attempt, so it holds whatever ran first (a worker after cron downtime, or right after sending resumes) and however large the backlog. The retention pass also cancels such deliveries, at most 200 per pass, so they do not wait for a worker. There is no new state: it is an ordinary cancellation (§11.1). A delivery being sent is never touched; the watchdog's lease expiry handles it.
2. **Purge:** whole replay families past the retention period. A pass never deletes more than 200 deliveries: a family that does not fit in what is left waits for the next pass, which starts with it. A family larger than 200 (and at most 500) is purged alone, in a pass that starts with it.
   - A family is an original delivery with every replay made from it or from its replays (`parent_delivery_id`, indexed from schema version 4). Test sends are their own one-member families.
   - A family is purged only when every member is in a terminal state with `terminal_at` before the cut-off. One member still waiting, being sent, or finished recently keeps the whole family. A family is never partly deleted, so replay numbering and the replay confirmation never restart (F1).
   - **Replay and purge take turns (F2 of the PR #39 review).** The purge reads the family again with locking reads in the transaction that deletes it, every member included. A replay locks the delivery it replays, then counts its replays and writes the next one in the same transaction. So a replay that waited for a purge finds its delivery gone and is refused (`webhook_craft_delivery_not_found`, nothing written), and a purge that waited for a replay finds the new replay and keeps the family. A confirmation that saw an older count is refused as before. The replay row is written with an insert that only succeeds on the database session holding the lock (`INSERT … SELECT … WHERE CONNECTION_ID() = …`): if wpdb reconnects and repeats the statement on a new session, which no longer holds the lock, nothing is written and the replay fails (F4 of the round-1 review; ADR-0015). The delete is conditional on the same rules and must remove exactly the members read, or the transaction is rolled back. A replay whose original is gone some other way is the root of its own family.
   - Attempts are deleted with their deliveries, in the same transaction. No response excerpt is stored (D67), so none is left behind.
   - **Bounds:** at most 1,000 families are looked at per pass, oldest first, continuing from where the last pass stopped (`webhook_craft_retention_cursor`); at the end of the roots the cursor starts again from the beginning. Families kept because of a recent replay are therefore looked at once per cycle and do not hold back later ones. No read returns more than one family's limit: each level of a family is read with a limit of the members it may still have, plus one. A family of more than 500 members is kept (it would take more than 500 replays) and counted; the WP-CLI `prune` command of 5C can remove such families on request.
3. **Health:** the pass records its time, the deliveries it purged and the families too large to purge automatically found in the last whole cycle (`webhook_craft_retention_health`, counts only, no IDs or content). Expired waiting deliveries are counted from the outbox itself, whichever step cancelled them (the claim or a pass), with the time of the last one: each is counted once. The count and the last time cover cancellations in the retention period only (`terminal_at` at or after now minus the retention days, the purge's own cut-off), applied in the query itself: purging alone does not give that window, since a family kept by a recent replay, or not purged yet, keeps older cancellations (D72, D73). The Status screen says "in the last 30 days". `GET /health` returns all of them with the retention period.

**Duplicate detection after a purge (§12):** the dedupe hash lives on the delivery row. Once a delivery is purged, the same event happening again (for example, an order status set back and forth months later) is no longer recognised as a duplicate. The setting's help text says so.

### Uninstall

`uninstall.php` stays parseable by old PHP versions, like the main plugin file, and does nothing unless PHP 8.1 and the Composer autoloader are present. Then, for the site, or for each site of a network:

- **Without the opt-in:** nothing is deleted. A reinstall continues where it stopped.
- **With the opt-in**, only the plugin's own data on that site:
  - its own scheduled actions, through Action Scheduler's API (`as_unschedule_all_actions` for the `webhook_craft` group) when it is loaded; never with SQL on Action Scheduler's tables, and never another group;
  - its five tables (`DROP TABLE IF EXISTS`);
  - its seven capabilities, from every role and from users given one directly;
  - every option it writes, the retention cursor included (`Uninstaller::OPTIONS`; a test checks the list against every option constant in `src/`).
- The master key is configuration outside the database and is not touched. Deactivating never deletes data.

### Manual purge

There is no "delete now" button in 5A. An administrator who needs space sooner lowers the retention period; each watchdog run then removes up to 200 more deliveries. The WP-CLI `prune --dry-run` command follows in 5C (D69).

## Consequences

- The outbox stays bounded by traffic × retention period, and a held site does not send work older than a week when sending resumes.
- A family with one recent replay keeps its old members past the period; the cost is a few rows.
- A purged delivery cannot be viewed or replayed, and its event is no longer deduplicated.
- Schema version 4 adds one index (`parent` on `parent_delivery_id`); the migration keeps every row.

## Not in this decision

- The privacy exporter and eraser, subject mapping and reveal (5B, D68).
- WP-CLI commands (5C, D69).
- Archiving or exporting deliveries before purging them.
