# ADR-0024: The converter catalog and the phone library (checkpoint 4A)

- Status: **Accepted with corrections** (D57: B1, 2026-12-20, PR #33). It records decisions D54, D57 and D58, made by the product owner. The corrections are the round-0 review findings: `script` and `style` are recognised only as complete tag names (F1), and the library's extension requirement is stated, detected and tested (F2, D57).
- Date: 2026-12-20
- Relates to:
  - ARCHITECTURE.md §8 (transformers) and §17.1 (unit tests); ADR-0001 (no optional PHP extensions in the core); ADR-0006 (release packaging); ADR-0013 (transformer semantics); ADR-0014 (pilot fixture).
  - Decisions D6 (`phone.normalize` deferred to Phase 4, runtime dependency approval rule) and D54.
  - `docs/PHASE_4_PLAN.md`, checkpoint 4A.

## Context

Phase 1 shipped 17 of the §8 transformers. `phone.normalize` was deferred (D6) because correct phone validation needs per-country numbering rules, and the runtime dependency policy requires the product owner's approval for a library. The pilot fixture (§16 A) ran its phone step on a test-only double.

Checkpoint 4A completes §8: 16 transformers, the phone library, and exact arithmetic, all in the pure core.

## Decision 1: the phone library (D54)

### What is added

| Package | Version | Licence | Size | Role |
|---|---|---|---|---|
| `giggsey/libphonenumber-for-php-lite` | 9.0.45 (2026-12-04), pinned exactly | Apache-2.0 | 547 KB zipped; 2.8 MB and 527 PHP files after prefixing, almost all of it per-country metadata | Parsing, validation and E.164 formatting |
| `symfony/polyfill-mbstring` | 1.44.1, required by the library | MIT | 172 KB | `mb_*` functions on hosts without `mbstring` |

- **Licences:** Apache-2.0 and MIT are compatible with the plugin's GPL-2.0-or-later. The combined work is distributable under GPLv3, the terms WordPress.org accepts for Apache-2.0 code.
- **Scope:** the library's own `LICENSE.txt` ships with it.
- **Maintenance:** the library ports Google's libphonenumber and releases new metadata about monthly. It needs PHP 8.1, the plugin's floor.
- **PHP extensions (D57):** the library calls `mb_strlen`, `mb_substr` and `mb_strtoupper`. Without `mbstring`, the polyfill provides them, and the polyfill needs `iconv` (`ext-iconv` in its Composer requirements). So `phone.normalize` needs `mbstring` or `iconv`; nearly every PHP build has both. Only this transformer depends on them:
  - **On a host with neither,** the plugin still activates and every other feature works. `phone.normalize` is refused at publish and at runtime with `webhook_craft_phone_unavailable`, never with a fatal error, and the health report (`converters.phone`, shown on the Status screen as "Phone formatting") says so.
  - **Detection:** `PhoneNormalize::host_supports()` (`extension_loaded`); the transformer takes the answer in its constructor, so tests can set it.
  - **Tests:** a unit test checks both refusals and compares the polyfill's three functions with the extension on phone input. CI runs `tests/Smoke/phone-without-mbstring.php` under `php -n`, once with `iconv` only (numbers normalize as with `mbstring`) and once with neither (both refusals).
  - Composer's runtime platform check covers the PHP version only, so it does not block a host without `iconv`.
  - The plugin's own code still uses no optional extension (`CoreBoundaryTest`).
- **The lite package** leaves out geocoding, carrier and timezone data, which `phone.normalize` does not use. The full package adds `giggsey/locale` and several megabytes for the same validation.

### Bundled under the plugin's prefix

Another plugin may load its own, possibly older, copy of libphonenumber first. With a shared class name, our phone results would then follow its rules. So the library is copied under `WPVibes\WebhookCraft\Vendor\libphonenumber` by Strauss, a development-only build tool:

- **Build step:** `composer install` and `composer update` run `tools/prefix-dependencies.php` (Composer scripts `post-install-cmd` and `post-update-cmd`).
- **Pinned Strauss:** the script downloads Strauss 0.32.0 (MIT) once into the git-ignored `tools/bin/`. It refuses the file unless its SHA-256 is `9315eda6…1a93`, the digest GitHub publishes for that release. Then it runs it.
- **Configuration:** `extra.strauss` in `composer.json`.
  - **Target:** `vendor-prefixed/`, with its own autoloader.
  - **Original removed:** the original package is deleted from `vendor/` (`delete_vendor_packages`), so its unprefixed classes cannot be loaded from our copy.
  - **Autoloader left alone:** `optimize_autoloader` is false, so Strauss leaves the project's Composer autoloader as configured.
  - **Polyfill not copied:** the polyfill stays in `vendor/`. It only defines global `mb_*` functions that are missing; prefixing it would break the library's calls to them.
- **Alias file removed:** Strauss also writes `vendor/composer/autoload_aliases.php`, which maps the original class names to the prefixed copy for development. The script deletes it, so the plugin never hands its copy to another plugin asking for `libphonenumber\…`. A unit test checks that the original class name is undefined.
- **Loading:** `webhook-craft.php` and `tests/bootstrap.php` require `vendor-prefixed/autoload.php` explicitly. The plugin refuses to start, with its "Composer packages are missing" notice, when that autoloader is absent. PHPStan loads it as a bootstrap file.
- **Release zip:** `vendor-prefixed/` is git-ignored like `vendor/`, built by `composer install`, and included in the release zip. `.distignore` now excludes `/tools`.

### Alternatives considered

- **Writing our own validation:** refused. Numbering plans change every month, and the dependency policy rejects reinventing validation to avoid a dependency.
- **An external validation API:** refused. Capture must not make network calls, and it would send customer data out.
- **No phone transformer:** the pilot payload could not be produced in the plugin; Pabbly would have to fix the number.
- **Unprefixed library:** smaller setup, but results could silently differ from the tests on a site with another copy.
- **PHP-Scoper instead of Strauss:** needs PHP 8.2 to run, above our floor, and more configuration.

### Updates

Phone metadata ages. A new library version is a dependency update in its own pull request, re-run through the tests, like any pinned package.

## Decision 2: semantics of the 4A transformers

The ADR-0013 rules hold throughout:
- options are literal, never field references (§8 "MAY" not taken);
- results are deterministic, with no I/O;
- failures carry stable codes and never values.

| Transformer | Semantics |
|---|---|
| `text.title` | First code point of each word upper-cased and the rest lower-cased, with the Unicode 17.0 case maps of `text.upper` and `text.lower`. A word is a run of letters, marks, digits and apostrophes. Title-case forms and locale rules are not applied. |
| `text.strip_html` | Removes comments, `script` and `style` elements with their content, and tags. Only those exact tag names, followed by whitespace, `/` or `>`, start such an element: a custom element such as `<script-widget>` is an ordinary tag and keeps its text, and the element ends only at its own end tag. A tag is `<` followed by a letter, `/`, `!` or `?`, up to the next `>` outside quoted attributes, so "a < b" stays as text. Then decodes character references once (`decode_entities`, default true). Plain text for a payload, not a sanitizer. |
| `text.split` | Literal, non-empty delimiter; optional `trim` (the `text.trim` whitespace) and `remove_empty`. More than 500 parts is `webhook_craft_list_too_large`, never a shortened list. |
| `number.multiply`, `number.divide` | Exact decimal arithmetic in strings (`DecimalMath`), no floating point, then rounding to an explicit `scale` with `mode`. Factor and divisor are canonical decimal text; a zero divisor is refused at publish. Operands are limited to 60 digits (`webhook_craft_number_overflow`). |
| `number.minor_units` | Exactly one of `currency` (ISO 4217) or `scale`. Exact or refused (`webhook_craft_inexact_amount`); never rounded. A result outside the integer range is an overflow. |
| `number.format`, `currency.format` | Exact rounding, then explicit decimal and thousands separators with `standard` (1,234,567) or `indian` (12,34,567) grouping. `currency.format` takes the decimals from ISO 4217, and the symbol, its position and an optional space as options. No locale data and no `ext-intl`, so results are the same on every server. No currency conversion. |
| `date.format` | A PHP date format in an IANA timezone (the site timezone by default). Offsets and abbreviations are refused (`webhook_craft_invalid_timezone`). Names are English. |
| `date.timestamp` | Unix seconds, rounded toward the earlier second. |
| `date.add` | Seconds, minutes and hours are elapsed time. Days and weeks keep the wall-clock time in the timezone across daylight saving; a time in a gap moves forward by the gap. Months and years keep the day, or the month's last day. The input's fraction of a second (up to nine digits) is kept. Years outside 0001–9999 are refused. |
| `phone.normalize` | E.164 (default) or digits only. A national number needs `region`; nothing is prefixed blindly. Invalid numbers, unsupported regions and inputs over 64 bytes are refused (`webhook_craft_invalid_phone`, `webhook_craft_invalid_region`). Extensions are dropped. Without `mbstring` and `iconv`, refused with `webhook_craft_phone_unavailable` (D57). |
| `collection.sum` | Exact sum of integers and decimals at the largest scale; an empty list is `"0"`; other elements are `webhook_craft_collection_item_not_number`. |
| `collection.unique` | Typed equality on exact values (`1` ≠ `"1"`, `"1.0"` ≠ `"1.00"`), first occurrence kept in place, linear time. |
| `json.stringify` | The payload serializer's exact JSON text. |
| `url.encode` | RFC 3986 percent-encoding of valid UTF-8. |

**Currency table:** the ISO 4217 minor units come from `src/Engine/Number/CurrencyMinorUnits.php`. It is generated by `tools/generate-currency-table.mjs` from ISO 4217 List One as published by SIX: 165 currencies, list of 2026-09-17. Currencies without minor units, such as gold, are not listed. ISO is used rather than CLDR display digits (IQD is 3, not 0).

## Consequences

- **The pilot fixture:** it now compiles byte for byte on the real `phone.normalize`, and `PhoneNormalizeFixtureDouble` is removed (ADR-0014).
- **Development needs network access:** `composer install` downloads Strauss once per checkout and runs it. Building from a checkout without network access needs the phar placed in `tools/bin/` by hand.
- **Packaging (D58):** the release zip and Plugin Check come in Phase 5 (ADR-0006). Until then, each activation job installs with `--no-dev`, copies the tree minus `.distignore`, and checks the copy:
  - it holds the prefixed library, its `LICENSE.txt` and the polyfill;
  - it holds no `tools/`, no original `vendor/giggsey` and no alias file;
  - it normalizes a number from its own autoloaders.
