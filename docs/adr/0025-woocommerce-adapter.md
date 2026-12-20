# ADR-0025: The WooCommerce adapter (checkpoint 4B)

- Status: **Accepted with corrections (D61: A)**. It applies decisions D55 and D56. The correction is F1 of the round-0 review: real-order samples check the permission to edit that order. D59 (development tooling), D60 (A: test memory) and D62 (A: release packaging) were also decided on PR #34.
- Date: 2026-12-20
- Relates to:
  - ARCHITECTURE.md §6.1 (triggers), §6.2 (fields), §11 (outbox), §17.2 and §17.4.
  - ADR-0003 (event capture), ADR-0016 (capture), ADR-0019 (preview and samples), ADR-0024 (converters).
  - `docs/PHASE_4_PLAN.md`, checkpoint 4B.

## Context

WooCommerce is the first business integration, never a dependency of the core. Checkpoint 4B adds:
- the order triggers and order fields;
- synthetic and real-order samples;
- the WooCommerce compatibility declarations;
- the first capture-overhead measurement.

The WordPress-only plugin must keep working unchanged.

## Decision

### Loading (D55)

- **Detection:** `WooCommerceSupport` loads the integration only when WooCommerce 9.0 or later is active, checked after all plugins load. Otherwise:
  - the five order triggers are listed as unavailable with a reason: `webhook_craft_woocommerce_missing` or `webhook_craft_woocommerce_unsupported`;
  - the order provider is not registered;
  - the plugin activates and the WordPress triggers work.
- **Where the reason shows:** `GET /catalog` returns `unavailable_triggers`, health returns `integrations.woocommerce` with the version and reason, and the Status screen shows a "WooCommerce" row.
- **Publishing:** a flow on an unavailable trigger is refused with `webhook_craft_trigger_unavailable` at `/trigger/id`, not `webhook_craft_unknown_trigger`.
- **Translations after `init`:** triggers subscribe at load without reading their translated definitions; the set is built on the first event or request that needs it, so WordPress 6.7 and later report no early translation loading.
- **One set for the whole request:** `TriggerSet` holds the triggers, providers and samples. The dispatcher, the REST catalog, previews and test sends all use it.
- **Compatibility:** `custom_order_tables` (HPOS) and `cart_checkout_blocks` are declared on `before_woocommerce_init`, backed by the suite below in both storage modes. The main file says `WC requires at least: 9.0`.

### Triggers (§6.1)

Every event names the order and carries old and new statuses from the hook, never from a later lookup.

- **No work in the hook:**
  - Nothing is sent and no order data is read in the hook.
  - The event goes to the existing dispatcher, which writes a frozen delivery per matching flow.
  - A failure while building an event is contained, and the dispatcher's own failures are already recorded as safe codes (`DeferredSink`), so capture never breaks an order.
- **Drafts:** a block-checkout draft (`checkout-draft`) never fires.

| Trigger | Hook | Semantics |
|---|---|---|
| `wc.order.submitted` | `woocommerce_checkout_order_processed` (classic) and `woocommerce_store_api_checkout_order_processed` (block) | Checkout submission, not payment. Dedupe key `order:<id>`, so one delivery per order and flow across both hooks, double submits and later requests. An instance also emits at most once per order in a request. Admin, imported and REST-created orders do not pass these hooks; use the status triggers. |
| `wc.order.status_changed` | `woocommerce_order_status_changed` | Every real transition, also repeated, with no permanent order-and-status dedupe. Optional `from` and `to` lists select transitions; a `wc-` prefix is accepted. A change into `checkout-draft`, or to the same status, does not fire. |
| `wc.order.paid` | `woocommerce_payment_complete` | Payment completion only. A manual move to processing, or cash on delivery, is not a payment. Gateways that set the status without completing the payment do not fire. Per event: WooCommerce itself completes a payment once per payable status. |
| `wc.order.completed`, `wc.order.cancelled` | The status adapter, fixed new status | Each transition into that status. Completed is the store's status, not necessarily shipment. |

Flows of different triggers matching the same change are independent: each has its own delivery.

### Fields (§6.2)

`OrderProvider` reads through WooCommerce's CRUD objects only, never tables or post meta, so values are the same with HPOS on and off.

- **Read once per event:** the order is loaded once and reused for every field and flow of that event.
- **Money:** decimal text at the store's price decimals, rounded half up from the stored text with `DecimalMath`, never through a float. `order.subtotal` is the exact sum of the line subtotals: WooCommerce's own getter sums floats.
- **Identity:** `order.number` is text. `order.customer_id` is 0 for a guest and is personal data. Dates are UTC RFC 3339. `order.paid_at` is null until paid.
- **Addresses:** billing and shipping fields are personal data.
  - **Billing:** first and last name, full name, company, phone, email, address lines, city, state, postcode and country. An empty part is empty text.
  - **Shipping:** the same without email. Every shipping field is null when the order has no shipping address.
  - **Full name:** the first and last names joined by a space.
- **Line items:** the stored name, quantity, subtotal, total and tax, which are the facts of the transaction.
  - The SKU is read from the product at capture time and is null when the product is deleted or has none.
  - The product and variation IDs are as WooCommerce stores them: 0 when there is none, and WooCommerce sets the product ID to 0 when the product is deleted.
- **Coupons:** the coupon codes, as a list of strings.
- **Never exposed:** metadata, `_`-prefixed keys, payment credentials, session data and options. Later metadata support needs an explicit allow list (§6.2).

### Samples (ADR-0019)

- **Synthetic sample:** `synthetic.order.pilot_1042` equals the pilot fixture `order-1042.synthetic.json`, which a unit test checks. So a preview with it gives the §16 A payload.
- **Real orders:**
  - **Permission:** a real order may be a sample only for a user with WooCommerce's order-editing capabilities, `edit_shop_orders` and `edit_others_shop_orders`, and with permission to edit that order. That is the order type's `edit_post` capability for the order's ID, the check WooCommerce's order editor makes in both storage modes. A store that denies one order to a user, through `map_meta_cap` or `user_has_cap`, denies it here too: the order is left out of the samples list, and previews and test sends with it are refused (`webhook_craft_sample_not_authorized`).
  - **Drafts:** they are never samples.
  - **The list:** it shows the most recent orders by number and status only, never names.
  - **Personal values:** they stay withheld unless revealed with `webhook_craft_view_sensitive`, as for posts.

### Tests (D55, D56)

- **The suite:** `tests/Integration/WooCommerce` runs with `composer test:woocommerce` (`phpunit.woocommerce.xml.dist`) on a disposable site of its own, `.wp-env.woocommerce.json`.
  - **What it covers:** fields, the trigger semantics and dedupe, selectors, payment, independence of flows, a failing capture, the §16 A payload from a real order and from the synthetic sample, sample permissions and redaction, the compatibility declarations, and health.
- **Refusals:** the bootstrap refuses to run without WooCommerce 9.0 or later, or when the order storage differs from `WEBHOOK_CRAFT_EXPECT_HPOS`. A run can therefore never pass for the wrong mode.
- **CI job `woocommerce`:** four cells:
  - WooCommerce 9.0 on WordPress 6.6 and PHP 8.1, with HPOS on and off;
  - the latest WooCommerce on the latest WordPress and PHP 8.3, with HPOS on and off.
- **Without WooCommerce:** the general integration suite, whose site has no WooCommerce, covers criterion 1.
- **Memory (D60: A):** the WooCommerce job runs WP-CLI and PHPUnit with 512 MB in all four cells.
- **Packaging (D62: A):** `.wp-env.woocommerce.json` and `phpunit.woocommerce.xml.dist` are left out of release packages.
- **Development tooling (D59):** these are development-only and are not shipped.
  - PHPStan reads WooCommerce's API from `php-stubs/woocommerce-stubs` (MIT, from the same project as the WordPress stubs it already uses).
  - PHPCS knows WooCommerce's two order capabilities.
  - The WooCommerce tests may fire WooCommerce's own checkout hooks.

### Capture overhead (ADR-0003, §17.4)

- **What is timed:** `CaptureOverheadTest` times the dispatcher's synchronous `emit` for a status change of a synthetic order. That covers provider reads, compilation and outbox writes, with HTTP refused.
- **Profiles:** one flow with a 10-line order (60 runs), and ten flows with a 100-line order (20 runs), after warm-up.
- **Results:** every CI cell writes the results with the PHP, WordPress, WooCommerce, database and storage versions, prints them with the runner's CPU and memory, and keeps them as an artifact. `docs/PERFORMANCE.md` records them.
- **The target:** the 100 ms p95 for one flow and 10 lines is an engineering target, not a guarantee.

## Consequences

- **Not yet tested:** real browser checkouts and the editor's status selectors come in 4C (D56).
- **Out of scope:** a channel-independent "order created" trigger, order metadata and refunds are not part of the MVP.
- **Gateways:** a gateway that bypasses `payment_complete` cannot fire `wc.order.paid`; the status triggers cover it.
