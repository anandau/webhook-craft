# Compatibility matrix

What each release is tested on. The source is the lockfiles and the CI matrix in `.github/workflows/ci.yml`. The latest versions below are those resolved by CI run 50847762590 (checkpoint 5C, 21 December 2026); CI tests whatever is latest on each run.

## Declared requirements

| Component | Requirement | Where it is declared |
|---|---|---|
| PHP | 8.1 or later | Plugin header `Requires PHP`, `readme.txt`, `composer.json` (`config.platform.php` 8.1.0) |
| WordPress | 6.6 or later | Plugin header `Requires at least`, `readme.txt` |
| WooCommerce | Optional; 9.0 or later when present | Plugin header `WC requires at least` |
| Action Scheduler | 3.9.3, bundled | `composer.lock` |
| Database | MySQL or MariaDB, as WordPress supports | CI runs MariaDB 12.3 |
| PHP extensions | `json`; `sodium` or WordPress's bundled sodium_compat for encryption; `mbstring` or `iconv` for phone-number formatting (D57) | Without `mbstring` and `iconv`, `phone.normalize` is refused with `webhook_craft_phone_unavailable`; nothing else is affected |
| HTTP | cURL, without an HTTP proxy, for sending | Otherwise sending is held, with the reason on the Status screen |

## Tested combinations

| WordPress | PHP | WooCommerce | Order storage | CI jobs |
|---|---|---|---|---|
| 6.6.2 | 8.1 | none | — | Activation, integration (agent tools absent), integration with the MCP Adapter installed (WordPress refuses to activate it), browser tests, release zip |
| 6.9 | 8.1 | none | — | Integration, with the agent tools; MCP Adapter 0.7.4 suite |
| 6.6.2 | 8.1 | 9.0.0 | HPOS and posts | Activation, WooCommerce suite, checkout browser tests, release zip |
| latest (7.2) | 8.3 | none | — | Integration with the agent tools, MCP Adapter 0.7.4 suite, browser tests, release zip with Plugin Check |
| latest (7.2) | 8.3 | latest (11.4.1) | HPOS and posts | Activation, WooCommerce suite, checkout browser tests, release zip |
| — | 8.1 and 8.4 | — | — | Lint, static analysis and unit tests (no WordPress) |

- **Checkout:** both the classic and the block checkout are tested with WooCommerce 9.0 and the latest WooCommerce.
- **HPOS:** compatibility with WooCommerce's order tables and the cart and checkout blocks is declared, and covered by the WooCommerce suite in each storage mode.
- **Agent tools:** they need the WordPress Abilities API, so WordPress 6.9 or later (ADR-0029). On earlier versions none is registered, the Agent access card says so, and everything else works as usual.
- **AI assistant:** needs the WordPress AI Client, so WordPress 7.0 or later, and an AI provider set up in **Settings › Connectors** (ADR-0032). On earlier versions, or without a provider, the assistant is unavailable, the AI assistant card says why, and everything else works as usual. See `docs/AI_ASSISTANT.md`.
- **MCP Adapter:** optional, never shipped or required. Tested with 0.7.4 on WordPress 6.9 and latest (ADR-0031). Without it, or on WordPress before 6.9, where it cannot run, the plugin works unchanged and the MCP switch offers nothing. See `docs/AGENT_ACCESS.md`.
- **Action Scheduler:** the bundled copy (3.9.3) uses Action Scheduler's version negotiation. When WooCommerce or another plugin bundles a newer copy, the newest one loads. The WooCommerce jobs run with WooCommerce's copy.

## Runtime libraries in the zip

| Library | Version | License | How it ships |
|---|---|---|---|
| `woocommerce/action-scheduler` | 3.9.3 | GPL-3.0-or-later | `vendor/`, loaded by the plugin file |
| `giggsey/libphonenumber-for-php-lite` | 9.0.45 | Apache-2.0 | `vendor-prefixed/`, under `WPVibes\WebhookCraft\Vendor\` (D54) |
| `symfony/polyfill-mbstring` | 1.44.1 | MIT | `vendor/`, used only where `mbstring` is missing |

The admin bundle (`assets/build/`) uses WordPress's own React and packages, plus the bundled `@wordpress/dataviews` (ADR-0022) and `@wordpress/icons` (bundled by the build; only the icons used are included). Nothing else is loaded from a CDN.

## Not supported or not tested

- PHP 8.0 and earlier, and WordPress 6.5 and earlier: the plugin refuses to boot, with an admin notice.
- WooCommerce earlier than 9.0: the order triggers stay unavailable, with the reason on the Status screen.
- **Not tested in CI:** multisite networks (the plugin is per site and refuses network activation, and uninstall loops over the sites, but no CI job runs a network), object caches, and other plugins that change order hooks.
