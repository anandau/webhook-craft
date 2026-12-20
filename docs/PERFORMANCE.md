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
