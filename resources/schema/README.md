# Vendored schema provenance

The committed `v0.json` is copied byte-for-byte from the actual npm package
`@brume-ui/brume-schema@0.1.0-alpha.30`, path `schema/v0.json`, installed using the
frozen `frontend/pnpm-lock.yaml`. Its registry tarball is
`https://registry.npmjs.org/@brume-ui/brume-schema/-/brume-schema-0.1.0-alpha.30.tgz`.
Registry integrity:
`sha512-cjVKzSxR6OEnbJua2A/f/n+YUfCJ6SC1iyWQAiZOAJaL8UdPEcBRmRl9SkbvcX53ly2/4+gk6EN/+uZSIgw79A==`.
Schema SHA-256: `b9d4525b2a9dbe4a0173fcb31ab8bec30c5b97c9678733831d5153115da05e34`.

This is schema `0.4.0` (`BrumeManager::SCHEMA_VERSION`), published from UI commit
`1afbeafda321bd0ce462135f6603f7c02ebd1b91` by the `v0.1.0-alpha.30` release (the same
commit `.ci/ui-integration.json` pins). Since alpha.14 it has gained, among others, the
`richText` form field (`height`, `contentCss`, `images { accept, maxSize }`; value
`string | null`), which is not a plain field: it is rejected in Action forms, quick-create
forms and upload `extra` fields. Alpha.26 adds the plain `color` and `tel` form fields and the
static `html` block (no value, not a field). Alpha.27 adds the plain `ip`, `rate`, `slider` and `icon`
and `time` form fields, the two-column `range` and `timeRange` fields, and the `button` node.
Alpha.29 adds the `keyValue`, `list`, `tree` and `autocomplete` fields, the `listbox` appearance of
`multipleSelect`, the `table` layout of `repeater`, and the `fieldset` and `group` nodes; `keyValue`,
`list`, `tree` and the listbox are not plain fields.

`tests/fixtures/conditions/evaluation.json` is the shared UI fixture (47 cases),
byte-identical to `packages/schema/fixtures/conditions/evaluation.json` at that commit.
SHA-256: `b766bac9453804c3d50c33002006b8ff4f9fe3168c17dec7581709e980f94266`.

After a frozen frontend install, `composer sync-schema` copies this published schema.
Verify its byte equality and provenance whenever updating the UI package version.
