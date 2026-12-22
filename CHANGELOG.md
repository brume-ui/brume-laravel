# Changelog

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
