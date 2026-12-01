# Roadmap

Planned work on `cpsit/import-export-core` after 0.7.0 (state 2026-12-01).
Each item is done in its own pull request. Versions and order may change;
while the version is `0.x`, a minor version may contain breaking changes
(see [UPGRADE.md](UPGRADE.md)).

The TYPO3 extension [t3import_export](https://github.com/dwenzel/t3import_export)
has its own
[roadmap](https://github.com/dwenzel/t3import_export/blob/main/ROADMAP.md);
items that need changes in both are linked there.

## 0.7.x: bug fixes

Independent of the identifier work in 0.8.0; released as patch versions when
ready. A fix that changes behaviour (for example an error where a message was
enough) or raises a requirement goes into the next minor version instead.

| Issue | Item |
|-------|------|
| [#142](https://github.com/CPS-IT/import-export-core/issues/142) | `DataSourceQueue`: the next run after a failure skips claimed items and marks them as finished |
| [#143](https://github.com/CPS-IT/import-export-core/issues/143) | An exception in a finisher calls `fail()` on a target and source that already committed (behaviour to decide) |
| [#145](https://github.com/CPS-IT/import-export-core/issues/145) | `CleanPreProcessor`: empty tags with single-quoted attributes are not removed |
| [#146](https://github.com/CPS-IT/import-export-core/issues/146) | `EvaluateExpressionsPreProcessor`: invalid expressions are reported at the first record |
| [#147](https://github.com/CPS-IT/import-export-core/issues/147) | `StringToTimePreProcessor` turns timestamp 0 into null |
| [#148](https://github.com/CPS-IT/import-export-core/issues/148) | `DataSourceCSV`: duplicate column names lose values silently |
| [#149](https://github.com/CPS-IT/import-export-core/issues/149) | `ImplodeArrayPreProcessor`: nested arrays become the text `Array` |
| [#150](https://github.com/CPS-IT/import-export-core/issues/150) | `RelationListPreProcessor`: a `where` condition on `localField` is ignored |

## 0.8.0: component identifiers and schemas

Components can be referenced by a short, versioned identifier, e.g.
`processor.set-values@1`, in addition to the class name. Class names stay
supported, so projects can keep using their own components. The JSON schemas
describe the configuration of each component and are the source of the
documentation.

| Issue | Item | Depends on |
|-------|------|------------|
| [#132](https://github.com/CPS-IT/import-export-core/issues/132) | Roles, identifier format and registry rules; `component` as synonym of `class`; `mode` and `targetIdField` in `DataTargetDBAL` (breaking: `register()` no longer overwrites silently) | |
| [#133](https://github.com/CPS-IT/import-export-core/issues/133) | `#[AsComponent]` attribute and DI compiler pass; requires `symfony/dependency-injection` | #132 |
| [#134](https://github.com/CPS-IT/import-export-core/issues/134) | JSON schemas (base and closed) for all core components | #132 |
| [#135](https://github.com/CPS-IT/import-export-core/issues/135) | Component documentation generated from the schemas | #134 |
| [#136](https://github.com/CPS-IT/import-export-core/issues/136) | Optional: validate the configuration at runtime | #134 |
| [#144](https://github.com/CPS-IT/import-export-core/issues/144) | Count only records that `persist()` wrote; skipped duplicates counted separately | |
| [#153](https://github.com/CPS-IT/import-export-core/issues/153) | Require `symfony/expression-language` 6.2 or newer | |

## 0.9.0: components moved from the extension

Components of t3import_export that need no TYPO3 move into the core. The
extension keeps deprecated adapters and adds the TYPO3-specific parts (FAL,
TYPO3 database connections) by implementing core interfaces.

| Issue | Item |
|-------|------|
| [#137](https://github.com/CPS-IT/import-export-core/issues/137) | `ArrayToXMLStream`, `DataTargetFileStream`, `DataTargetXMLStream` and `FileInfo` |
| [#138](https://github.com/CPS-IT/import-export-core/issues/138) | DBAL initializers (delete, insert, truncate, update) with structured conditions |
| [#139](https://github.com/CPS-IT/import-export-core/issues/139) | Structured lookup pre-processor (replaces `LookUpDB` and `SetL10nParent` of the extension) |
| [#140](https://github.com/CPS-IT/import-export-core/issues/140) | File storage interface; `MoveFile` and `WriteFile` |

New components get identifiers and schemas as described for 0.8.0.

## Later

| Issue | Item |
|-------|------|
| [#110](https://github.com/CPS-IT/import-export-core/issues/110) | Public update helper or update-only mode for `DataTargetDBAL` (check against the option `mode` of #132) |
| [#111](https://github.com/CPS-IT/import-export-core/issues/111) | Hook to prepare a batch in pre-processors |
| [#112](https://github.com/CPS-IT/import-export-core/issues/112) | Let a target report records it did not write when an ID map is used |
| [#113](https://github.com/CPS-IT/import-export-core/issues/113) | Parameter types for `DataTargetDBAL` |
| [#120](https://github.com/CPS-IT/import-export-core/issues/120) | Schema includes of absolute or non-relative locations |
| [#151](https://github.com/CPS-IT/import-export-core/issues/151) | Validation gaps in component configurations (the schemas of #134 may cover some) |
| [#152](https://github.com/CPS-IT/import-export-core/issues/152) | Behaviour that differs from docblocks or is not documented |

## Before 1.0.0

| Issue | Item |
|-------|------|
| [#47](https://github.com/CPS-IT/import-export-core/issues/47) | Typed task and component definitions |
| [#28](https://github.com/CPS-IT/import-export-core/issues/28) | Immutable task and set definitions |
| [#27](https://github.com/CPS-IT/import-export-core/issues/27) | Replace the message traits with injected collaborators |
