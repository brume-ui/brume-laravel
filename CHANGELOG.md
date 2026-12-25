# Changelog

## 0.1.0-alpha.24 (2026-12-25)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- The bundled frontend uses the published UI alpha.55 packages. A button that opens another page shows a spinner until that page has loaded, and ignores further presses meanwhile. A button that only changes the current page's query keeps the scroll position. No PHP API or schema changes.

## 0.1.0-alpha.23 (2026-12-25)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- `brume:install --frontend` now notices `@brume-ui/*` packages left on an earlier UI release.
  It used to treat any `0.1.x` version as compatible, so an upgraded project kept the old UI
  until its `package.json` was edited by hand. The older versions are now listed as conflicts,
  and `--upgrade-deps` raises them to the release's UI version.

## 0.1.0-alpha.22 (2026-12-24)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- Excel export works with OpenSpout 4 and 5 (`^4 || ^5.16.1`). A reader advisory ([GHSA-84qc-g7hh-cwgg](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg)) makes Composer block every 4.x release; on PHP 8.4 and later Composer now installs the patched 5.x. Brume only writes XLSX files and never reads them, so it is not exposed on either version. The patched releases need PHP 8.4: on PHP 8.3 `composer update` stops until you add `PKSA-fzw3-cjhk-3239` to `config.policy.advisories.ignore-id` in your application's `composer.json`, or move to PHP 8.4.
- The bundled frontend uses the published UI alpha.54 packages. An empty list shows its message on a card under the column headers, with an icon: an inbox when the list has no rows, a search mark when a search or filters hide every row. No PHP API or schema changes.

## 0.1.0-alpha.21 (2026-12-22)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- Removing a soft-deleted relation row no longer writes a `deleted_at` the column cannot hold. On a MySQL `TIMESTAMP` (what `softDeletes()` creates) a removal batch pushed past 2038-01-19 03:14:07 UTC failed with a query error, or stored a zero date under a lenient `sql_mode`. The save is now refused and rolled back, as it already was past the year 9999.
- `ProfileWorker` failures include the child's exit code and the end of its stderr, and a timeout no longer exposes the command line. Under the CLI the worker defaults to the running PHP binary instead of `php` from `PATH`.
- The bundled frontend uses the published UI alpha.53 packages. The header has a search button that opens the command menu. A remote tree field sends its requests like the other remote fields (CSRF and credentials), and a read-only form reads the tree endpoint page by page to show the labels of the selected nodes.
- The profiles document marks `ProfileWorker` as experimental and lists its limits. It adds an nginx and PHP-FPM example for serving several admin applications from one deployment.

## 0.1.0-alpha.20 (2026-12-21)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- Breaking change. Brume now requires Laravel 13.x. Upgrade Laravel 12 applications before updating Brume. The development suite uses Orchestra Testbench 11.
- Failed batch action notifications count validated, distinct IDs even when record lookup or visibility checks fail. Notifications keep those IDs private.
- `brume:make --make-model` checks that the table has a single auto-incrementing integer primary key named `id` before writing files. Supply an existing model with `--model` for other key layouts.
- The bundled frontend uses the published UI alpha.52 packages, which include the remote dual listbox; no local patches remain.
- The detail-page row button label is translated.

## 0.1.0-alpha.19 (2026-12-21)

Local release candidate. See [installation instructions](README.md#1-install-the-package).

- Nested forms check uniqueness against stored and submitted values, validate owner keys, and distinguish independently deleted descendants during restoration. Relation transactions respect model vetoes.
- PostgreSQL support includes stricter grid key handling, menu fallback and portable workbench migrations.
- Application profiles isolate file caches, sessions and renderer preferences. Admin role lookups distinguish guards. Hosts can opt in to preserving a separate login.
- Operation logs track transaction outcomes and deduplicate trusted retries. Shared private uploads support validation and authorized downloads across nodes.
- Remote dual listboxes support search, pagination and ordered selection. The bundled frontend includes local patches to the pinned UI packages.
- Extension menus synchronize with the registry. Uninstall runs transactionally.
- Resource scaffolding supports previews, diffs and optional model, detail view, translation, seeder and action generation while preserving handwritten files.
