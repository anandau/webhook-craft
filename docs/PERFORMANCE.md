# Performance measurements

Engineering targets, not guarantees (ARCHITECTURE.md §17.4, ADR-0003).

## Capture overhead (checkpoint 4B, ADR-0025)

**What is timed:** the synchronous work an order event adds to the request that changes the order. That is the dispatcher's `emit` for a status change of a synthetic order, and it covers:
- reading the order fields;
- compiling the payload of every matching flow;
- writing one frozen delivery per flow to the outbox.

Nothing is sent: HTTP is refused in the suite.

**How it is measured:** each profile runs after 3 warm-up runs, alternating the order between processing and on hold. Times are wall-clock milliseconds.

**Source:** `tests/Integration/WooCommerce/CaptureOverheadTest.php`, in the CI `woocommerce` job. Every cell prints its results and keeps them as the artifact `capture-overhead-<n>`.

**Reference environment:**
- **Runner:** GitHub Actions `ubuntu-latest`, 4 CPUs, 15 GB memory, x86_64.
- **Database:** MariaDB 12.3.4, in wp-env.
- **Commit:** run 50604900058 on `79cbf9d`, 20 December 2026.

**Target:** p95 under 100 ms for one flow and an order with 10 lines.

| WooCommerce | WordPress | PHP | Order storage | 1 flow, 10 lines (60 runs): median / p95 / max | 10 flows, 100 lines (20 runs): median / p95 / max |
|---|---|---|---|---|---|
| 9.0.0 | 6.6.2 | 8.1.34 | HPOS | 8.25 / 8.94 / 12.12 ms | 98.38 / 101.67 / 101.81 ms |
| 9.0.0 | 6.6.2 | 8.1.34 | Posts | 14.98 / 15.77 / 21.35 ms | 179.60 / 186.15 / 233.91 ms |
| 11.4.1 | 7.2 | 8.3.38 | HPOS | 9.62 / 10.28 / 10.53 ms | 130.01 / 136.34 / 137.01 ms |
| 11.4.1 | 7.2 | 8.3.38 | Posts | 9.78 / 10.58 / 14.65 ms | 128.08 / 136.00 / 170.40 ms |

**Reading the results:**
- **One flow:** the target is met in every cell, with p95 between 9 and 16 ms.
- **Ten flows on a 100-line order:** this profile has no target. Time grows with flows times lines, at about 10 to 19 ms per flow. A store with many flows on very large orders should expect that cost in the request that changes the order.
- **Variance:** these are single CI runs on shared runners, so expect variance between runs. The numbers are a baseline for later checkpoints, not a benchmark of a production host.

## Capture overhead, measured again (checkpoint 5C)

The same test and runner as checkpoint 4B, on run 50847762590 at `e11a02c` (PR #41), 21 December 2026, MariaDB 12.3.4, x86_64.

| WooCommerce | WordPress | PHP | Order storage | 1 flow, 10 lines (60 runs): median / p95 / max | 10 flows, 100 lines (20 runs): median / p95 / max |
|---|---|---|---|---|---|
| 9.0.0 | 6.6.2 | 8.1.34 | HPOS | 9.67 / 10.10 / 10.23 ms | 118.64 / 121.09 / 121.33 ms |
| 9.0.0 | 6.6.2 | 8.1.34 | Posts | 11.40 / 12.63 / 26.47 ms | 144.66 / 159.82 / 159.96 ms |
| 11.4.1 | 7.2 | 8.3.38 | HPOS | 5.43 / 5.83 / 11.19 ms | 72.15 / 86.33 / 87.25 ms |
| 11.4.1 | 7.2 | 8.3.38 | Posts | 6.67 / 7.57 / 9.27 ms | 84.73 / 87.92 / 87.95 ms |

- **One flow:** the target (p95 under 100 ms) is met in every cell, with p95 between 6 and 13 ms.
- **Ten flows on a 100-line order:** between 7 and 16 ms per flow, within the range of the 4B baseline. The 5A and 5B work (retention, the data-subject hash and its encryption) did not add a measurable cost. Single runs on shared runners vary.

## Bounded queries (checkpoint 5C, §17.4)

**What is checked:** that the screens and background jobs read a bounded number of rows, in a bounded number of queries, whatever the size of the outbox. Query counts and row limits are asserted; timings are not.

**Source:** `tests/Integration/BoundedQueriesTest.php` (10,000 finished and 1,000 due deliveries) and `RetentionTest::test_one_call_is_bounded_on_a_large_outbox` (10,000 rows), in the CI integration jobs.

| Reader | Rows read | Queries | Reads a frozen request |
|---|---|---|---|
| Delivery history, any page (offset paging) | 50 per page | 2 (page and total) | Never |
| Flows list activity | grouped counts per flow | 2 | Never |
| Watchdog / `wp webhook-craft reconcile` | 50 per pass (`--limit` 1–500) | 2 | Never |
| Health, diagnostics, `wp webhook-craft health` | aggregates only | 9 (`COUNT`, `MIN`, `MAX`): 2 for the queue, 5 for re-encryption, 1 for retention, 1 for agent calls (6A) | Never |
| Retention pass / `wp webhook-craft prune` | 200 deliveries per pass, families whole | bounded by the batch | Never |

## DataViews loading (checkpoint 5C, ADR-0022)

**Question:** should DataViews, which makes up most of the admin script, load only when a screen with a list needs it?

**Measurement**, 21 December 2026, `@wordpress/scripts` production build, `@wordpress/dataviews` 22.3.1, sizes in bytes (gzip -9):

| Build | Script loaded first | Loaded later |
|---|---|---|
| Today: DataViews bundled in `index.js` | 1,243,295 (343,970) | none |
| Experiment: DataViews as a lazy chunk (`import()` from the flows list and the delivery history) | 158,186 (39,152) | `dataviews.js` 1,084,959 (305,086) |

The experiment was built in a scratch copy and is not part of the plugin.

**Reading the results:**
- Lazy loading would cut the first script by about 88% on screens without a list: the flow editor, a delivery, credentials and status.
- The admin opens on the flows list, which needs DataViews at once. There the same bytes load, in two requests instead of one.
- The script loads only on the plugin's own screens and is cached per version (ADR-0022).

**Recommendation:** keep DataViews bundled for now. Revisit lazy loading if the plugin gains a landing screen without a list, or if the script grows. Changing it would follow ADR-0022: a decision, then the fallback list and the 6.6 checks run again.
