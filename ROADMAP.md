# Roadmap

Planned work on `cpsit/import-export-core` after 0.8.0 (state 2026-12-04).
Each item is done in its own pull request. Versions and order may change;
while the version is `0.x`, a minor version may contain breaking changes
(see [UPGRADE.md](UPGRADE.md)).

The TYPO3 extension [t3import_export](https://github.com/dwenzel/t3import_export)
has its own
[roadmap](https://github.com/dwenzel/t3import_export/blob/main/ROADMAP.md);
items that need changes in both are linked there.

## Released

0.8.0 (2026-12-04) added component identifiers, the `#[AsComponent]`
attribute, JSON schemas with optional validation at runtime, the generated
component documentation and the documentation site, and contains the
behaviour changes deferred from 0.7.x; see [CHANGELOG.md](CHANGELOG.md) and
[UPGRADE.md](UPGRADE.md). Bug fixes for 0.8 are released as patch versions
(0.8.1: [#203](https://github.com/CPS-IT/import-export-core/issues/203);
0.8.2: [#120](https://github.com/CPS-IT/import-export-core/issues/120),
[#182](https://github.com/CPS-IT/import-export-core/issues/182),
[#183](https://github.com/CPS-IT/import-export-core/issues/183),
[#200](https://github.com/CPS-IT/import-export-core/issues/200),
[#209](https://github.com/CPS-IT/import-export-core/issues/209);
0.8.3: [#152](https://github.com/CPS-IT/import-export-core/issues/152),
[#210](https://github.com/CPS-IT/import-export-core/issues/210)).

0.9.0 (2026-12-06) added the filter `filter.not-empty@1`
([#217](https://github.com/CPS-IT/import-export-core/issues/217)), a first part of the structured lookup
pre-processor (`processor.lookup@1`, [#139](https://github.com/CPS-IT/import-export-core/issues/139)) and the
interface for targets that report records they did not write
([#112](https://github.com/CPS-IT/import-export-core/issues/112)), and fixed [#219](https://github.com/CPS-IT/import-export-core/issues/219).

0.10.0 (2026-12-06) added `PartialBatchCompletableSourceInterface`, with
which `DataSourceQueue` marks the items of records rejected by the target as
failed ([#218](https://github.com/CPS-IT/import-export-core/issues/218)), and
fixed [#226](https://github.com/CPS-IT/import-export-core/issues/226): the lookup
pre-processors bind values by column type. See [UPGRADE.md](UPGRADE.md).

0.11.0 (2026-12-06) added the second part of the structured lookup
([#139](https://github.com/CPS-IT/import-export-core/issues/139)): operators, OR groups and relative dates in
`processor.lookup@1`, `in` with `keepOrder`, value prefixes, free target
fields, lists of rows and `onMissing: remove`.

0.12.0 (2026-12-06) identifies the records written by a target by their
position, so equal records of one batch get their own target IDs
([#232](https://github.com/CPS-IT/import-export-core/issues/232)); `getTargetId()` and `isRejected()` get a
position parameter. See [UPGRADE.md](UPGRADE.md).

## 0.13.0: components moved from the extension

Components of t3import_export that need no TYPO3 move into the core. The
extension keeps deprecated adapters and adds the TYPO3-specific parts (FAL,
TYPO3 database connections) by implementing core interfaces.

| Issue | Item |
|-------|------|
| [#137](https://github.com/CPS-IT/import-export-core/issues/137) | `ArrayToXMLStream`, `DataTargetFileStream`, `DataTargetXMLStream` and `FileInfo` |
| [#138](https://github.com/CPS-IT/import-export-core/issues/138) | DBAL initializers (delete, insert, truncate, update) with structured conditions |
| [#139](https://github.com/CPS-IT/import-export-core/issues/139) | Structured lookup pre-processor (replaces `LookUpDB` and `SetL10nParent` of the extension); a first part (`processor.lookup@1`) is in 0.9.0; the second part in 0.11.0 adds operators, OR groups, relative dates, `in` with `keepOrder`, value prefixes, free target fields, `onMissing: remove` and lists of rows |
| [#140](https://github.com/CPS-IT/import-export-core/issues/140) | File storage interface; `MoveFile` and `WriteFile` |

New components get identifiers and schemas as described for 0.8.0.

## Later

| Issue | Item |
|-------|------|
| [#110](https://github.com/CPS-IT/import-export-core/issues/110) | Public update helper or update-only mode for `DataTargetDBAL` (check against the option `mode` of #132) |
| [#111](https://github.com/CPS-IT/import-export-core/issues/111) | Hook to prepare a batch in pre-processors |
| [#112](https://github.com/CPS-IT/import-export-core/issues/112) | Let a target report records it did not write when an ID map is used; the interface `ReportsRejectedRecordsInterface` is in 0.9.0 |
| [#113](https://github.com/CPS-IT/import-export-core/issues/113) | Parameter types for `DataTargetDBAL` |
| [#151](https://github.com/CPS-IT/import-export-core/issues/151) | Validation gaps in component configurations (the schemas of #134 may cover some) |
| [#184](https://github.com/CPS-IT/import-export-core/issues/184) | Bundled JSON schemas for editors |

## Before 1.0.0

| Issue | Item |
|-------|------|
| [#216](https://github.com/CPS-IT/import-export-core/issues/216) | Behaviour documented in 0.8.3 (#152) that may change |
| [#47](https://github.com/CPS-IT/import-export-core/issues/47) | Typed task and component definitions |
| [#28](https://github.com/CPS-IT/import-export-core/issues/28) | Immutable task and set definitions |
| [#27](https://github.com/CPS-IT/import-export-core/issues/27) | Replace the message traits with injected collaborators |
