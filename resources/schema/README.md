# Vendored schema provenance

This release uses
`@brume-ui/brume-schema@0.1.0-alpha.55`, path `schema/v0.json`, installed using the
frozen `frontend/pnpm-lock.yaml`. Its registry tarball is
`https://registry.npmjs.org/@brume-ui/brume-schema/-/brume-schema-0.1.0-alpha.55.tgz`.
Registry integrity:
`sha512-HonhMnpalweNuGsI+yf8aaOq0esYE3+MXNVHibylfdyj2chaDYyuGZUpfIWhSJ4qMLYA1Wp4aqbj80zV25CZdQ==`.
Schema SHA-256: `8b2449568744cbb86f822170f74a45883f7f4f2e0baa043efd1f9b609a085452`.

The base uses schema `0.4.0` (`BrumeManager::SCHEMA_VERSION`), published from UI commit
`8ee53225d71215314265575440f80923077b2415` by the `v0.1.0-alpha.55` release (the same
commit `.ci/ui-integration.json` pins). Since alpha.14 it has gained, among others, the
`richText` form field (`height`, `contentCss`, `images { accept, maxSize }`; value
`string | null`), which is not a plain field: it is rejected in Action forms, quick-create
forms and upload `extra` fields. Alpha.26 adds the plain `color` and `tel` form fields and the
static `html` block (no value, not a field). Alpha.27 adds the plain `ip`, `rate`, `slider` and `icon`
and `time` form fields, the two-column `range` and `timeRange` fields, and the `button` node.
Alpha.29 adds the `keyValue`, `list`, `tree` and `autocomplete` fields, the `listbox` appearance of
`multipleSelect`, the `table` layout of `repeater`, and the `fieldset` and `group` nodes; `keyValue`,
`list`, `tree` and the listbox are not plain fields. Alpha.31 adds the `markdown` and `map`
fields, neither plain. Alpha.33 adds the `page` page type (rows, columns and the widget nodes,
including the display nodes `alert`, `callout`, `markdown`, `code` and `table` inside forms). Alpha.34 adds the optional `followAfter` flag to the embedded form page node. Alpha.35 adds the optional `fixed` column key and `columnGroups` on the `list` schema (fixed columns and compound headers), plus the list tools keys (`toolbar`, `rowTools`, `rowOrder`). Alpha.39 adds the `metric` page node (statistic cards: `kind`, `key`, optional `ranges` / `range` / `defaultRange`, and `props` or `error`) and the `MetricResponse` definition. Alpha.41 adds the `permissions` form field (permission matrix; props `catalog`, optional `locked`; not a plain field). Alpha.45 adds the optional `app.logo` and the login page `loginField`. Alpha.46 makes the form page `submit` optional: a page without it renders read-only. Alpha.47 changes no schema bytes (the file is identical to alpha.46); it is UI behaviour only: the action dialog starts from its fields' defaults, and a row action's confirm texts fill `{label}` and `{row.<key>}`. Alpha.52 adds the remote variant of the `multipleSelect` listbox (`remote` in place of `options`, with optional `max`); the schema version stays `0.4.0`. Alpha.53 changes no schema bytes (the file is identical to alpha.52); it is UI behaviour only: the header search button, the remote tree loading through the adapter and catalog strings for the calendar, command menu and tree dialog.

`tests/fixtures/conditions/evaluation.json` is the shared UI fixture (59 cases),
byte-identical to `packages/schema/fixtures/conditions/evaluation.json` at that commit.
SHA-256: `991196a640ce258fce11a2ac78d71213570fe4deee0888c38a96eb2d36784775`.

After a frozen frontend install, `composer sync-schema` copies this published schema.
Verify its byte equality and provenance whenever updating the UI package version.
