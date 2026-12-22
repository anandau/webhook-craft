# Plugin Check results

CI runs WordPress Plugin Check on the installed release zip, on the latest WordPress (job `Release zip on WP latest / PHP 8.3, no WooCommerce, Plugin Check`), and fails on any error (D70). The full report of each run is the CI artifact `plugin-check`. This page lists the warnings and the reason each is kept.

## Errors: none

The first run (CI run 50861928615, WordPress 7.2) reported 38 `WordPress.Security.EscapeOutput.ExceptionNotEscaped` errors. They came from `throw` statements in four files:
- `src/Engine/Json/StrictJsonDecoder.php`
- `src/Engine/Json/JsonSerializer.php`
- `src/Engine/Payload/TemplateParser.php`
- `src/Infrastructure/Security/Vault.php`

These exceptions carry a stable code and a location (a JSON path or byte offset). They are never printed: the REST and admin layers map them to escaped, translated errors.

**D76: A.** Each of those throw lines now has a `phpcs:ignore` for this sniff, with that reason. `phpcs.xml.dist` already exempted the same files for the same reason (ADR-0001, D3). Plugin Check uses its own ruleset, so the line markers were needed. New throws anywhere else are still checked by both tools.

## Warnings

| Warning | Count | Where | Why it stays |
|---|---|---|---|
| `WordPress.DB.DirectDatabaseQuery.DirectQuery` and `.NoCaching` | 212 | `src/Infrastructure/Persistence/*` only | **D15.** The plugin reads and writes its own tables directly. Queue claims, leases and lock versions must read fresh rows, so the object cache cannot be used. Every query goes through `$wpdb->prepare()` with `%i` table placeholders, and our own PHPCS run keeps the prepared-SQL sniffs on everywhere. |
| `WordPress.DB.DirectDatabaseQuery.SchemaChange` | 1 | `src/Infrastructure/Persistence/PluginData.php` | **Uninstall.** It drops the plugin's own tables, and only when the administrator opted in to deleting data (ADR-0027). |
| `missing_composer_json_file` | 1 | the zip | `composer.json` is left out of the zip by ADR-0006 and `.distignore`. The libraries in `vendor/` and `vendor-prefixed/` and their versions are listed in [COMPATIBILITY.md](COMPATIBILITY.md). Shipping it would be a packaging decision before submission. |
| `plugin_header_nonexistent_domain_path` | 1 | `webhook-craft.php` | The `Domain Path: /languages` header points to a folder that does not exist yet, because no translation files have been made. The folder ships once there are translations, as ADR-0006 lists. |
| `PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound` | 1 | `src/Bootstrap/Plugin.php` | Translations hosted on WordPress.org load automatically, but this zip is installed by upload, so it loads its own `languages/` folder. To review once the plugin is hosted on WordPress.org. |

## Plugin Check version

Plugin Check **2.2.0**, pinned in `.github/workflows/ci.yml`. A newer release changes the result only when the pin is bumped on purpose, and this page is updated with it.
