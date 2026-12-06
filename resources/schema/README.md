# Vendored schema provenance

The committed `v0.json` is copied byte-for-byte from the actual npm package
`@brume-ui/brume-schema@0.1.0-alpha.39`, path `schema/v0.json`, installed using the
frozen `frontend/pnpm-lock.yaml`. Its registry tarball is
`https://registry.npmjs.org/@brume-ui/brume-schema/-/brume-schema-0.1.0-alpha.39.tgz`.
Registry integrity:
`sha512-sbXrWKyuO2uuBd82UNDpF4B7M2gEBL0NH93+yrvHLwbeJcFkZRR5zpzd7wdGcVacmOOoz+ZDw9uIaiLjNi38NA==`.
Schema SHA-256: `87d6244f56d4f1bbe8b251c99f124af8fffec7a32df5755eff56f3b73b030432`.

This is schema `0.4.0` (`BrumeManager::SCHEMA_VERSION`), published from UI commit
`f29d80635fd4e779579490b52c06701abe588e07` by the `v0.1.0-alpha.39` release (the same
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
including the display nodes `alert`, `callout`, `markdown`, `code` and `table` inside forms). Alpha.34 adds the optional `followAfter` flag to the embedded form page node. Alpha.35 adds the optional `fixed` column key and `columnGroups` on the `list` schema (fixed columns and compound headers), plus the list tools keys (`toolbar`, `rowTools`, `rowOrder`). Alpha.39 adds the `metric` page node (statistic cards: `kind`, `key`, optional `ranges` / `range` / `defaultRange`, and `props` or `error`) and the `MetricResponse` definition.

`tests/fixtures/conditions/evaluation.json` is the shared UI fixture (59 cases),
byte-identical to `packages/schema/fixtures/conditions/evaluation.json` at that commit.
SHA-256: `991196a640ce258fce11a2ac78d71213570fe4deee0888c38a96eb2d36784775`.

After a frozen frontend install, `composer sync-schema` copies this published schema.
Verify its byte equality and provenance whenever updating the UI package version.
