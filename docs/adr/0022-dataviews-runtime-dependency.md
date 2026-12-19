# ADR-0022: DataViews as a bundled runtime dependency (checkpoint 3C)

- Status: **Accepted** (D42: A, 2026-12-19, PR #27). The product owner decided to bundle DataViews in 3C (D33) after a full evaluation of its size, licence and transitive dependencies, and approved this evaluation as proposed.
- Date: 2026-12-19
- Relates to: ARCHITECTURE.md §5 (admin build) and §14.1; `docs/UI_UX.md` (flows list, delivery history); ADR-0001 (toolchain; DataViews evaluation deferred to Phase 3); decisions D33 (bundle DataViews) and D34 (WordPress floor stays 6.6); `docs/PHASE_3_PLAN.md` checkpoint 3C.

## Context

The flows list (3C) and the delivery history (3D) are server-paged tables with search, filters and sorting. WordPress builds its own screens of this kind (Pages, Templates) with `@wordpress/dataviews`. WordPress does not register DataViews as a public script, on 6.6 or on 7.0, so a plugin that uses it must bundle it (D33).

The question is whether the current package works on the 6.6 floor without breaking the rules in `AGENTS.md`. Those rules forbid a second React runtime and private or unstable APIs, and require a safe fallback. They also ask how large the package is, what it pulls in, under which licences, and how well it is maintained.

## Evaluation

All figures are for `@wordpress/dataviews` **22.3.1**, the latest release, published 2026-12-16. It was installed and built in a scratch copy of the repository, never in the working tree.

### Package and maintenance

- Published by the WordPress project (the Gutenberg repository), with the same maintainers as the other `@wordpress/*` packages. Licence: GPL-2.0-or-later.
- Releases come about every two weeks. Major versions change often: 20.0.0 (2026-10-07), 21.0.0 (2026-10-20) and 22.0.0 (2026-11-04). The version must be pinned exactly and upgraded deliberately.
- Peer dependencies: React and React DOM `^18 || ^19`. WordPress 6.6 ships React 18.3.

### The `@wordpress/dataviews/wp` entry

The package documents `@wordpress/dataviews/wp` as the entry for plugins built with `@wordpress/scripts`.

- `@wordpress/dependency-extraction-webpack-plugin` 8.0.0, which our `@wordpress/scripts` 38 uses, lists both `@wordpress/dataviews` and `@wordpress/dataviews/wp` as **bundled** packages. They are never mapped to a `wp-*` handle.
- The `/wp` build carries its own copies of the interface packages it needs: `@wordpress/components`, `compose`, `icons`, `ui` and others. It does **not** use the `wp-components` of the installed WordPress, so it cannot break on an older core version of those components.
- Only stable shared packages stay external. The built test entry's asset file lists exactly `react`, `react-dom`, `react-jsx-runtime`, `wp-data`, `wp-date`, `wp-element`, `wp-hooks` and `wp-i18n`. WordPress 6.6 registers all of them (`react-jsx-runtime` since 6.6).
- **No second React runtime:** React and React DOM come from WordPress.
- **No private APIs:** the package imports nothing from `@wordpress/private-apis`.

### Size

| Build | Minified | gzip -9 |
|---|---|---|
| Current admin bundle (`assets/build/index.js`) | 5,101 B | 1,660 B |
| Minimal entry rendering one `DataViews` table | 1,087,367 B | 305,413 B |
| DataViews stylesheet (`build-style/style.css`; RTL variant the same size) | 108,590 B | 11,694 B |

- The script loads only on the plugin's own admin screens (ARCHITECTURE.md §5), and the browser caches it per version.
- `@wordpress/scripts` warns about the size; this is a recommendation, not a failure.
- The stylesheet uses design-token variables (`--wpds-*`) that all have fallback values, so it does not need tokens that WordPress 6.6 lacks. Per the package's instructions, it is enqueued with `wp-components` as a dependency.

### Transitive dependencies and licences

- Installing the package added 18 packages to the tree.
- It raised 22 already-installed packages by a patch or minor version to meet its ranges. For example, `@wordpress/components` 45.2.0 → 45.2.1 and `@wordpress/data` 11.4.0 → 11.4.1.
- The dependency tree under the package has 120 packages. Some belong to externalized WordPress packages (for example, `moment` under `@wordpress/date`) and are not bundled.
- Licences in that tree:
  - 77 MIT;
  - 40 GPL-2.0-or-later;
  - 1 0BSD (`tslib`);
  - 1 Apache-2.0 WITH LLVM-exception (`mousetrap`, which WordPress core itself ships, and which is absent from the built test entry);
  - 1 MIT under a custom URL (`gradient-parser`).
- All are compatible with the plugin's GPL-2.0-or-later licence and with the WordPress.org plugin directory rules.
- The main third-party libraries bundled are:
  - `@base-ui/react` and `@ariakit/react` (accessible primitives);
  - `@floating-ui/react-dom`;
  - `framer-motion`;
  - `date-fns` and `@date-fns/tz`;
  - `react-day-picker`;
  - `colord`, `colorjs.io` and `react-colorful`;
  - `clsx`, `deepmerge`, `fast-deep-equal`, `memize` and `remove-accents`.

### Compatibility check

- A Jest test rendered a `DataViews` table with two rows under React 18.3.1 and jsdom, through `@wordpress/dataviews/wp`, without errors.
- Two test-only adjustments were needed:
  - Jest must transform the package's ES-module dependencies (`transformIgnorePatterns`);
  - jsdom needs a `ResizeObserver` stub.
- A browser check on a real WordPress 6.6 and on the latest WordPress is part of the 3D Playwright suite (D32).

## Decision

1. Add `@wordpress/dataviews` **22.3.1**, pinned exactly in `package.json` and the lockfile, as a runtime dependency. Import it **only** through `@wordpress/dataviews/wp`.
2. Align the pinned `@wordpress/*` packages with the patch versions it requires (for example, `@wordpress/components` 45.2.1), so the tree has one copy of each.
3. Enqueue its stylesheet, from the built assets, with `wp-components` as a dependency, only on the plugin's screens. Keep custom CSS scoped to the plugin root. The stylesheet is bundled into the plugin's own `style-index.css` with a CSS `@import`. A JavaScript import of the package's CSS file would be mapped to a nonexistent `wp-dataviews/…` script handle, because only the package entry points are listed as bundled.
4. Use it for the flows list (3C) and the delivery history (3D), with server-side paging, filters and sorting.
5. **Fallback:** each DataViews screen sits behind an error boundary. If DataViews fails to render, the screen shows a plain table built from the WordPress-provided `wp-components`, with the same data and paging, and no filters. The fallback is tested.
6. Jest transforms the ES-module packages DataViews needs, and the tests stub `ResizeObserver`. No assertion is weakened.
7. Upgrades are deliberate: a new major version is read against its changelog and re-checked here (size, licences, 6.6 externals) before it is taken.

## Consequences

- The plugin gets the list experience WordPress itself uses, accessible and familiar, without writing its own filter and sort interface.
- The admin script grows by about 1 MB minified, about 300 KB compressed. It loads only on Webhook Craft screens and is cached.
- A security fix in DataViews or in a bundled library reaches sites only through a Webhook Craft release, not through WordPress updates.
- The plugin carries the interface code it bundles and must re-verify it on each upgrade.

## Alternatives considered

- **No DataViews: lists built from `wp-components` alone.** Almost no added size, but the plugin would write and maintain its own search, filters, sorting and column interface. Kept only as the fallback in decision 5.
- **The plain `@wordpress/dataviews` entry.** Rejected: its `@wordpress/components` imports would be mapped to the site's `wp-components`. On WordPress 6.6 that is an older version without the stable `Composite` component and other APIs the package uses.
- **An older DataViews version matched to WordPress 6.6.** Rejected: it would be unmaintained, and it would tie the plugin to the old core interface packages.
- **Raising the floor to WordPress 7.0.** Rejected by D34. It would not help either, because 7.0 registers no public DataViews script.
- **Loading DataViews lazily, as a separate chunk, only on list screens.** Not chosen for 3C: it adds loader and asset-dependency complexity for an admin-only screen. It can be revisited with the Phase 5 performance work.
