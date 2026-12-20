# Phase 4 plan: WooCommerce pilot adapter and the MVP converter catalog

Issue: #5. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). Phase 3 was completed on 2026-12-20 (PR #31). This plan splits Phase 4 into four reviewed checkpoints. Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources:
- ARCHITECTURE.md: §1.1 and §1.3 (the pilot), §6 (triggers, fields and references), §7 and §8 (AST and transformers), §16 A–D (expected flows), §17 (tests and performance targets) and §18 (roadmap).
- `docs/ROADMAP.md` (the Phase 4 gate).
- ADR-0003 (event capture, whose envelope limits are revisited after the Phase 4 measurements); ADR-0013 and ADR-0014 (transformer semantics, compilation and trace); ADR-0016 (capture); ADR-0023 (browser tests).

The same rules apply as in Phase 3:
- Nothing is sent from a source hook; checkout never waits for HTTP.
- No real customer data, store or endpoint is used.
- HPOS compatibility is declared only after the tests pass in both storage modes.

## Product-owner decisions for Phase 4

| ID | Decision | Choice |
|---|---|---|
| D53 | Remaining WordPress triggers | `wp.post.updated`, `wp.user.registered` and `wp.comment.approved` (§6.1) are built in Phase 4, as its last checkpoint 4D |
| D54 | Phone normalization dependency | `giggsey/libphonenumber-for-php-lite` 9.0.45 (Apache-2.0; 547 KB zipped, 2.5 MB installed; PHP ^8.1; requires `symfony/polyfill-mbstring`) is approved as a runtime dependency for `phone.normalize`. It is bundled under the plugin's own namespace prefix with Strauss (MIT), a development-only build tool, so another plugin's copy cannot replace it. The ADR in 4A records the full evaluation (size, licence, transitive packages, maintenance, alternatives) |
| D55 | WooCommerce versions | Minimum WooCommerce 9.0. Every WooCommerce test runs on 9.0 and the latest version, each with HPOS on and with HPOS off (posts storage). On an older WooCommerce, or without WooCommerce, the order triggers are unavailable with a stated reason, and the WordPress triggers still work |
| D56 | Checkout tests | Browser tests place real cash-on-delivery orders on both the classic and the block checkout of the disposable test site, which never sends (D50). They check that exactly one delivery is queued with the expected frozen payload, and that an abandoned block-checkout draft queues nothing. PHP integration tests with WooCommerce loaded cover paid, status-change, completed and cancelled events, HPOS on and off, and the other §17.2 cases |
| D57 | Phone library extensions (4A, PR #33) | `phone.normalize` alone needs `mbstring`, or `iconv` for the bundled polyfill. On a host with neither, the plugin activates, `phone.normalize` is refused with `webhook_craft_phone_unavailable`, and health reports it. ADR-0024 accepted with corrections |
| D58 | 4A packaging gate (PR #33) | CI checks the shipped files (tree minus `.distignore`) for the prefixed library, its licence and no build tools; the release zip and Plugin Check run in Phase 5 |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **4A** Converter catalog | The remaining §8 transformers, pure and registered in the catalog: `text.title`, `text.strip_html`, `text.split`, `number.multiply`, `number.divide`, `number.minor_units`, `number.format`, `currency.format`, `date.format`, `date.timestamp`, `date.add`, `phone.normalize` (D54), `collection.sum`, `collection.unique`, `json.stringify`, `url.encode`. A generated ISO 4217 minor-unit table (like the Unicode case map). The pilot fixture passes on the real `phone.normalize`, and the test-only phone double is removed (ADR-0014). The ADR for the dependency and its bundling; the release zip carries the prefixed copy | WooCommerce code; dynamic option references (§8 "MAY"; options stay literal); locale-dependent formatting |
| **4B** WooCommerce adapter | An optional integration that loads only with WooCommerce 9.0 or later (D55). The order, billing, shipping and line-item providers (§6.2), read through WooCommerce CRUD only. Triggers `wc.order.submitted` (classic and block checkout hooks; drafts ignored; one event per order), `wc.order.status_changed` (with optional from and to selectors), `wc.order.paid`, `wc.order.completed` and `wc.order.cancelled`. Synthetic order samples, and real-order preview samples behind order permissions. HPOS and cart-and-checkout-blocks compatibility declarations once the tests pass. The capture-overhead measurement (ADR-0003, §17.4). PHP integration tests with WooCommerce on 9.0 and the latest, HPOS on and off (D55, D56) | Browser checkout tests; Woo-specific admin UI beyond what the catalog drives |
| **4C** Checkout and pilot | Browser tests (D56): classic and block checkout with cash on delivery queue one delivery whose frozen body equals the §16 A payload; an abandoned draft queues nothing; a double submit queues one. §17.3 item 2: build the nested order payload with map, join and a converter chain in the editor, and the preview matches the fixture without sending. Trigger options in the editor for the status selectors. A document of the pilot's open provider-contract questions (§19) | Any real store, account or endpoint |
| **4D** WordPress triggers (D53) | `wp.post.updated`, `wp.user.registered` and `wp.comment.approved` with the user and comment providers and samples (§6.1, §6.2), including the double-fire, autosave and revision cases of §17.2 | New WooCommerce triggers |

## 4A acceptance criteria

1. Every §8 transformer listed for 4A is in the catalog with its label, description, category, accepted and output types, option schema, examples and version. Options are validated at publish and at execution.
2. The §17.1 transformer cases pass:
   - international and national phone numbers, and invalid numbers or regions;
   - exact rounding and arithmetic; division by zero and overflow are refused;
   - JPY (zero decimals) and three-decimal currencies;
   - timezones and DST for `date.add`;
   - empty arrays; stable `collection.unique`; `collection.sum` of decimals and integers without floating point.
3. `phone.normalize` uses the bundled, prefixed library. A region is required for national numbers, and the output is E.164 or digits only. An invalid number is an error, never a guess. Results do not depend on another plugin's copy of the library.
4. The pilot fixture `order-pilot.v1.json` with `order-1042.synthetic.json` compiles byte for byte to `order-pilot.payload.json` with every real transformer. `PhoneNormalizeFixtureDouble` is gone.
5. The shipped files (the tree minus `.distignore`, after `composer install --no-dev`) contain the prefixed library and its licence, and no development tool, and normalize a phone number from their own autoloaders; the activation jobs pass. The release zip itself and Plugin Check run in Phase 5 (D58, amended 2026-12-20).
6. All CI jobs are green on the final head.

## 4B acceptance criteria

1. Without WooCommerce, or with a version below 9.0, the plugin activates and the WordPress triggers work. The order triggers are reported as unavailable with the reason, and publishing a flow that uses one is refused with a stable code.
2. Fields are read through WooCommerce CRUD, in the same way with HPOS on and off. Money values are decimal strings, `order.number` is a string, and `order.customer_id` is 0 for a guest. Line items use the stored name, quantity and totals. A deleted product leaves the item's SKU null. No protected (`_`-prefixed) metadata, credentials or arbitrary options are exposed.
3. `wc.order.submitted` fires once per order from the classic and the block checkout hooks, never for `checkout-draft`, and is not a payment event. `wc.order.status_changed` takes the old and new status from the event, and repeated real transitions each fire. `wc.order.paid` comes from payment completion only. `wc.order.completed` and `wc.order.cancelled` derive from the status adapter.
4. Nothing is sent from a WooCommerce hook. Each matching flow writes its own frozen delivery, and an exception in capture never breaks the order.
5. Real-order preview samples need permission to edit that order. Personal values are withheld unless revealed by a user with `webhook_craft_view_sensitive` (as for posts, 3A criterion 9).
6. HPOS (`custom_order_tables`) and `cart_checkout_blocks` compatibility are declared, and the integration suite passes on WooCommerce 9.0 and the latest with HPOS on and off.
7. Capture overhead is measured with synthetic orders (ADR-0003, ARCHITECTURE.md §17.4). The measured span is the synchronous work done in the checkout request: provider reads, compilation and outbox writes, with no HTTP.
   - **Reported:** the p95 for one flow and a 10-line order, against the initial target of under 100 ms, and a profile of 10 flows and a 100-line order.
   - **Recorded:** the hardware, database, PHP, WordPress and WooCommerce versions, and HPOS on and off.
   - **Where:** the results and any follow-up on the ADR-0003 envelope limits or on performance go in `docs/`.
   - The target stays an engineering target, not a guarantee. A miss is reported with its follow-up, not hidden.
8. All CI jobs are green on the final head.

## 4C acceptance criteria

1. On the disposable test site, a cash-on-delivery order placed in the browser through the classic checkout and through the block checkout each queues exactly one delivery. The frozen body equals the §16 A payload (phone `+919876543210`, total `"849.00"`, the two items and the summary).
2. An abandoned block-checkout draft queues nothing, and submitting the same checkout twice queues one delivery.
3. Checkout completes with sending blocked (outbound HTTP blocked; the site never sends, D50).
4. In the editor, a user builds the nested order payload with map, join and a converter chain. The preview equals the fixture and writes no delivery (§17.3 item 2). The status trigger's from and to selectors are editable.
5. Every screen and dialog the new tests open passes the axe scan (D49).
6. `docs/` records the pilot's open questions: the actual Pabbly field mapping, the event to use, and how Chatflow authenticates. No provider behaviour is assumed.
7. All CI jobs are green on the final head.

## 4D acceptance criteria

1. `wp.post.updated` fires for an update of an existing post of a selected type, never for revisions or autosaves, and only once per update.
2. `wp.user.registered` exposes only the §6.2 user fields that exist at that point; missing first or last names follow the missing-value policy. No password or session data is ever available.
3. `wp.comment.approved` fires for a comment approved on creation or later, never for spam or trash, and never twice for one approval.
4. The user and comment providers and synthetic samples are in the catalog and in the editor. Real-record samples need the matching read or edit permission.
5. The integration suite covers these semantics. All CI jobs are green on the final head.

## Proposed technical choices (decided in the checkpoint ADRs)

- **Currency and number formatting:** options are literal. `currency.format` takes an ISO 4217 code and explicit symbol, position and separators, with the decimals taken from the generated ISO 4217 table. No locale data, `ext-intl` or currency conversion, so results do not vary by server.
- **Dates:** `datetime` values use IANA timezones through PHP's `DateTimeImmutable`. Results are in seconds, not milliseconds.
- **The WooCommerce integration:** registered through the existing registry (`webhook_craft_register_integrations`) and loaded after WooCommerce is detected, so the core never requires it.
