# Vendored schema provenance

The committed `v0.json` is copied byte-for-byte from the actual npm package
`@brume-ui/brume-schema@0.1.0-alpha.34`, path `schema/v0.json`, installed using the
frozen `frontend/pnpm-lock.yaml`. Its registry tarball is
`https://registry.npmjs.org/@brume-ui/brume-schema/-/brume-schema-0.1.0-alpha.34.tgz`.
Registry integrity:
`sha512-CbVejeAsnaJsoSFClqtTMqff2y0sr1yprZ66x/ShT5cj3KMChuFfDLicm3Gqb/o6LsM1AFE/VREHPoeCPnOwjg==`.
Schema SHA-256: `bdf15a1c346dc9badf9e890db61812111bc89489eb9bb1b3d99d7405c1040910`.

This is schema `0.4.0` (`BrumeManager::SCHEMA_VERSION`), published from UI commit
`1eaf37350274cf086186f89ce49a0762e02a839e` by the `v0.1.0-alpha.34` release (the same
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
including the display nodes `alert`, `callout`, `markdown`, `code` and `table` inside forms). Alpha.34 adds the optional `followAfter` flag to the embedded form page node.

`tests/fixtures/conditions/evaluation.json` is the shared UI fixture (59 cases),
byte-identical to `packages/schema/fixtures/conditions/evaluation.json` at that commit.
SHA-256: `991196a640ce258fce11a2ac78d71213570fe4deee0888c38a96eb2d36784775`.

After a frozen frontend install, `composer sync-schema` copies this published schema.
Verify its byte equality and provenance whenever updating the UI package version.
