# Changelog

All notable changes to this project are documented in this file. The project
follows [Semantic Versioning](https://semver.org/). While the version is `0.x`,
a new minor version may contain breaking changes.

## 0.12.0 - 2026-12-06

This release contains breaking changes for implementations of
`IdentifyingTargetInterface` and `ReportsRejectedRecordsInterface` and for
subclasses of `DataTransferProcessor`; see [UPGRADE.md](UPGRADE.md#0120).

### Changed

* `Persistence\IdentifyingTargetInterface::getTargetId()` and
  `Persistence\ReportsRejectedRecordsInterface::isRejected()` get a second
  parameter `int $position`: the 0-based index of the `persist()` call that
  received the record, counting calls that returned `false` (for batch aware
  targets within the batch that was just flushed, for others since the start
  of the task). Targets that are not batch aware and are reused across tasks
  reset their count in `persistAll()` and `fail()` ([#232](https://github.com/CPS-IT/import-export-core/issues/232))
* `DataTransferProcessor::recordMapping()` gets the position as new last
  parameter; entries of `countAcceptedRecords()` carry it as fourth element ([#232](https://github.com/CPS-IT/import-export-core/issues/232))

### Fixed

* Equal records of one batch, e.g. new records after `processor.target-id@1`
  removed the ID field, get their own target IDs and rejection state instead
  of those of the first equal record. `DataTargetDBAL` identifies written
  records by position ([#232](https://github.com/CPS-IT/import-export-core/issues/232))

## 0.11.0 - 2026-12-06

This release has no breaking changes.

### Added

* `processor.lookup@1`: `match` entries as map with `prefix`, `op` (`<>`,
  `<`, `<=`, `>`, `>=`, `like`, `notLike`, `in`, `notIn`) and `keepOrder`;
  `filter` with OR groups and dates relative to the current time;
  `timezone`; `columns` items `{column, field}`, also several for one
  column; `multiple` for a list of rows; `onMissing: remove` ([#139](https://github.com/CPS-IT/import-export-core/issues/139))
* `source.database@1`: the operators `like` and `notLike` in `filter` ([#139](https://github.com/CPS-IT/import-export-core/issues/139))

## 0.10.0 - 2026-12-06

Changes that may need action are described in
[UPGRADE.md](UPGRADE.md#0100).

### Added

* `PartialBatchCompletableSourceInterface`: sources get the positions of
  records a target rejected in a batch ([#218](https://github.com/CPS-IT/import-export-core/issues/218))

### Changed

* `DataSourceQueue` marks the items of records that the target rejected after
  `flushBatch()` as failed instead of finished ([#218](https://github.com/CPS-IT/import-export-core/issues/218))

### Fixed

* `processor.lookup@1` and `processor.relation-list@1` pass each condition
  value with the type of its column, read once per table from the database
  schema: integers only for integer columns, strings for string, text, enum,
  binary and blob columns, so `42` no longer matches `'042'` on MySQL and
  MariaDB. If the schema cannot be read, the previous rule applies and a
  notice is reported ([#226](https://github.com/CPS-IT/import-export-core/issues/226))

## 0.9.0 - 2026-12-06

This release has no breaking changes.

### Added

* Filter `filter.not-empty@1` (`Processor\NotEmptyFilter`): runs after the
  pre-processors and skips records in which one of the configured fields is
  missing or `null`, `''`, `0`, `'0'` or `[]`, e.g. relation rows whose
  references `processor.resolve-reference@1` could not resolve ([#217](https://github.com/CPS-IT/import-export-core/issues/217))
* `Dbal\LookupPreProcessor` (`processor.lookup@1`) looks up one row of a
  table for each record and copies selected columns into the record, e.g. the
  metadata of a file. This is a first part of the structured lookup
  pre-processor, with equality conditions combined with AND ([#139](https://github.com/CPS-IT/import-export-core/issues/139))
* Data targets can report records that they accepted in `persist()` but did
  not write with `Persistence\ReportsRejectedRecordsInterface`, e.g. batch
  aware targets that learn it only in `flushBatch()`. Rejected records are
  counted as skipped, are not collected in the result and get no ID mapping
  ([#112](https://github.com/CPS-IT/import-export-core/issues/112))

### Fixed

* `processor.relation-list@1` binds the record ID as integer only if it
  consists of digits without leading zeros and is within the PHP integer
  range; other IDs such as `'007'` are bound as string. On PostgreSQL, an ID
  beyond the integer range compared with an integer column now fails with
  SQLSTATE 22003 instead of matching the row with `PHP_INT_MAX`
  ([#219](https://github.com/CPS-IT/import-export-core/issues/219))

## 0.8.3 - 2026-12-06

Changes that may need action are described in
[UPGRADE.md](UPGRADE.md#083).

### Changed

* Documented behaviour of `DataTargetCSV`, `DataTargetQueue`, `QueueItem`,
  `DataSourceCSV`, `DataSourceXML`, `XMLMapperPreProcessor`,
  `ValidateXMLPreProcessor`, `ValidateXMLFinisher`,
  `ResolveReferencePreProcessor`, `ValueRulesPreProcessor`, `DataSourceDBAL`
  and `UnchangedRecordFilter` that differed from the docblocks or was not
  documented; candidates for changes in 1.0 are collected in
  [#216](https://github.com/CPS-IT/import-export-core/issues/216) ([#152](https://github.com/CPS-IT/import-export-core/issues/152))

### Fixed

* Cursors of the CSV and XML data sources, XML element, prefix and list
  names and filter durations followed by a trailing newline are no longer
  accepted ([#210](https://github.com/CPS-IT/import-export-core/issues/210))
* `DataTargetCSV` throws a `PersistenceException` (1795200704) instead of a
  `JsonException` for values that cannot be encoded ([#152](https://github.com/CPS-IT/import-export-core/issues/152))
* `XMLMapperPreProcessor` applies rule maps to fields with `0` or `'0'`
  ([#152](https://github.com/CPS-IT/import-export-core/issues/152))

## 0.8.2 - 2026-12-05

Changes that may need action are described in
[UPGRADE.md](UPGRADE.md#082).

### Added

* Data sources can opt out of checkpoints with the marker interface
  `Persistence\NonResumableSourceInterface`, e.g. sources that return other
  records in each run; `DataSourceQueue` implements it ([#209](https://github.com/CPS-IT/import-export-core/issues/209))

### Changed

* `DataTargetQueue` is batch aware: in a queue-to-queue task, a failure in a
  later batch keeps the source items of earlier batches finished (not for
  records read in advance with `buildQueue()`) ([#200](https://github.com/CPS-IT/import-export-core/issues/200))
* Tasks writing into a queue save a checkpoint after each batch when a
  checkpoint store is configured ([#200](https://github.com/CPS-IT/import-export-core/issues/200))

### Fixed

* Table and column names followed by a trailing newline are no longer
  accepted as valid identifiers ([#183](https://github.com/CPS-IT/import-export-core/issues/183))
* The options `filter` and `timezone` of the database source and `fields` of
  the CSV source and target accept `null` as "not set", like the other
  optional options ([#182](https://github.com/CPS-IT/import-export-core/issues/182))
* XML schemas: includes and imports of a schema given by an absolute path are
  resolved relative to it, and locations with a prefix (e.g. `EXT:`) are
  passed to the resource loader unchanged. A relative location with a colon
  (e.g. `v1:types.xsd`) has to start with `./` now, and relative includes of
  a schema whose location has backslashes, a prefix without directory or a
  URL without host are rejected ([#120](https://github.com/CPS-IT/import-export-core/issues/120))

## 0.8.1 - 2026-12-04

### Fixed

* The closed schema of `source.database@1` was rejected by Ajv (draft
  2020-12) for valid configurations without `cursorField`: the rule "no
  `orderBy` together with `cursorField`" used `dependentSchemas`, which Ajv
  mishandles together with `unevaluatedProperties`. It is an `if`/`then` item
  in `allOf` now, with the same meaning; the validation of the core
  (opis/json-schema) was not affected
  ([#203](https://github.com/CPS-IT/import-export-core/issues/203))

## 0.8.0 - 2026-12-04

Breaking changes and their migration are described in
[UPGRADE.md](UPGRADE.md#080).

### Added

* Component identifiers such as `processor.set-values@1`, `source.database@1`
  or `target.database@1`, in addition to class names. `ComponentRole`,
  `ComponentIdentifier`, and in `ComponentRegistry` the methods `replace()`,
  `deprecate()`, `identifierOf()` and the option `allowClassNames`
  ([#132](https://github.com/CPS-IT/import-export-core/issues/132))
* `component` is accepted as synonym of `class` in component configurations
  ([#132](https://github.com/CPS-IT/import-export-core/issues/132))
* `DataTargetDBAL`: options `mode` (`upsert`, default, or `update-only`) and
  `targetIdField`. In mode `update-only`, only the existing row with the
  target ID is updated; records without target ID or without a row are
  skipped with a notice or a warning and get no ID mapping ([#132](https://github.com/CPS-IT/import-export-core/issues/132))
* The attribute `#[AsComponent]`, the DI tag `import_export.component` and
  `ComponentPass`, which registers the identifiers when a Symfony container is
  built; duplicate identifiers fail when the container is built.
  `CoreServices` defines the services of the core (components not shared,
  placeholders for the ID map and the queue repository that throw when
  used), `ContainerFactory` builds a container for standalone use ([#133](https://github.com/CPS-IT/import-export-core/issues/133))
* JSON schemas (draft 2020-12) for the options of the core components in
  `Resources/Schema/`: a base and a closed schema per identifier, shared
  definitions in `common.v1.json` ([#134](https://github.com/CPS-IT/import-export-core/issues/134))
* Optional validation of component configurations against the schemas when
  tasks are created (`CoreServices::enableConfigurationValidation()`, requires
  `opis/json-schema`); schemas of other packages can be registered in
  `Schema\ComponentSchemaRegistry` ([#136](https://github.com/CPS-IT/import-export-core/issues/136))
* The event `TaskFailed`, dispatched when an exception ends a task, including
  a failing finisher, before the exception is passed on ([#167](https://github.com/CPS-IT/import-export-core/issues/167))
* `Queue\ClaimReleasingQueueRepositoryInterface` (`releaseClaimed()`) and
  `Persistence\BatchCompletableSourceInterface` (`completeBatch()`),
  implemented by the in-memory and DBAL queue repositories and by
  `DataSourceQueue` ([#172](https://github.com/CPS-IT/import-export-core/issues/172))
* The documentation is published on
  <https://cps-it.github.io/import-export-core/>; the API reference moves to
  `/api/` ([#188](https://github.com/CPS-IT/import-export-core/issues/188))

### Changed

* `ComponentRegistry::register()` throws if a name is already registered for
  another class, instead of overwriting it; use `replace()` ([#132](https://github.com/CPS-IT/import-export-core/issues/132))
* Require `symfony/dependency-injection` `^7.2 || ^8.0` ([#133](https://github.com/CPS-IT/import-export-core/issues/133)) and
  `symfony/expression-language` 6.2 or newer, needed for the operator `??`
  ([#153](https://github.com/CPS-IT/import-export-core/issues/153))
* Only records that the target wrote are counted as persisted:
  `persist()` returning `false` counts the record as skipped, without ID
  mapping and not collected in the result. `DataTargetDBAL::persist()`
  returns `true` for updated rows as well ([#144](https://github.com/CPS-IT/import-export-core/issues/144))
* The options in the configuration reference and on the component pages are
  generated from the JSON schemas; the class docblocks no longer list options
  ([#135](https://github.com/CPS-IT/import-export-core/issues/135))
* `StringToTimePreProcessor`: a date that converts to the timestamp 0 gives
  `0` instead of `null` ([#147](https://github.com/CPS-IT/import-export-core/issues/147))
* `DataTransferProcessor` no longer calls `fail()` on a target after
  `persistAll()` or on a source after `complete()` returned; a failing
  finisher no longer leads to `fail()` calls ([#166](https://github.com/CPS-IT/import-export-core/issues/166))
* A legacy finisher returning `false` fails the task
  (`LegacyFinisherFailedException`, 1794800004); the messages of a failing
  finisher are kept in the result ([#168](https://github.com/CPS-IT/import-export-core/issues/168))
* `DataSourceCSV`: with `strict: true`, duplicate column names in the header
  row end the task with a `ParseException` (1795200505) ([#169](https://github.com/CPS-IT/import-export-core/issues/169))
* `ImplodeArrayPreProcessor` drops nested arrays and joins only the other
  values instead of the text `Array`; warning 1796169600 stays ([#170](https://github.com/CPS-IT/import-export-core/issues/170))
* `RelationListPreProcessor` rejects a `where` condition on `localField` (in
  any letter case) when the task is created; warning 1794700031 is removed
  ([#171](https://github.com/CPS-IT/import-export-core/issues/171))
* `DataSourceQueue`: when a task fails, items claimed but not read are
  released, only the items of the failed batch are marked as failed, and the
  items of batches a batch aware target wrote are finished ([#172](https://github.com/CPS-IT/import-export-core/issues/172))

### Fixed

* The component overview said that no core target implements
  `DisableableInterface`; `DataTargetDBAL` does (mode `update-only`)

## 0.7.2 - 2026-12-03

### Fixed

* `DataTransferProcessor` neither saves nor uses a checkpoint for a task with
  a `DataSourceQueue`. Before, if the target was batch aware and the
  processor had a checkpoint store, the run after a failed run skipped as
  many of its newly claimed items as the failed run had processed, and marked
  them as finished without writing them. A checkpoint left by 0.7.0 or 0.7.1
  for a queue task is ignored and removed after the next successful run
  ([#142](https://github.com/CPS-IT/import-export-core/issues/142))
* `DataTransferProcessor` clears the checkpoint of a task if a finisher
  throws. The next run is a full run, as after a completed run, instead of
  resuming and skipping records already written
  ([#143](https://github.com/CPS-IT/import-export-core/issues/143))
* `CleanPreProcessor`: `strip_emptytags` also removes empty elements with
  single-quoted attributes, no longer empties a field whose start tag has many
  attributes, and keeps the value if the regular expression fails
  ([#145](https://github.com/CPS-IT/import-export-core/issues/145))
* `EvaluateExpressionsPreProcessor` parses its expressions when the task is
  created; syntax errors, unknown variables and unknown functions are reported
  before the first record
  ([#146](https://github.com/CPS-IT/import-export-core/issues/146))
* `DataSourceCSV` reports duplicate column names in the header row as warning
  1795200504 ([#148](https://github.com/CPS-IT/import-export-core/issues/148))
* `ImplodeArrayPreProcessor`: a nested array is still joined as the text
  `Array`, but without a PHP warning; warning 1796169600 is logged instead
  ([#149](https://github.com/CPS-IT/import-export-core/issues/149))
* `RelationListPreProcessor` reports a `where` condition on `localField`,
  which is ignored, as warning 1794700031
  ([#150](https://github.com/CPS-IT/import-export-core/issues/150))

## 0.7.1 - 2026-12-02

### Security

* `HttpResourceLoader` checks the port of the URL and of each redirect target
  against `$allowedHosts`. An entry `host` or `*.domain` allows only the
  default port of the scheme (80 for `http`, 443 for `https`); an entry
  `host:port` or `*.domain:port` allows only that port. Before, only the host
  was checked and any port was allowed. See [UPGRADE.md](UPGRADE.md).

## 0.7.0 - 2026-11-23

### Added

* `Queue\ClaimAwareQueueRepositoryInterface` with `failClaimed()`: marks an
  item as failed only while it is still in processing with the claim token of
  the item. `InMemoryQueueRepository` and `DbalQueueRepository` implement it;
  `QueueItem` has a `claimToken` (default `''`)
  ([#109](https://github.com/CPS-IT/import-export-core/issues/109))
* `ClaimAwareQueueRepositoryInterface::completeClaimed()`: marks an item as
  finished only while it is still in processing with the claim token of the
  item; implemented by `InMemoryQueueRepository` and `DbalQueueRepository`
  ([#115](https://github.com/CPS-IT/import-export-core/issues/115))

### Changed

* `DataTransferProcessor` calls `fail()` (`FailureAwareInterface`) on the
  target of a failed task first, then on the source. Before, the source was
  told first ([#109](https://github.com/CPS-IT/import-export-core/issues/109))

### Fixed

* `Dbal\State\DbalIdMap`: on MySQL and MariaDB, the columns `namespace` and
  `source_id` used the default collation of the database, which is usually
  case-insensitive and ignores trailing spaces. Source IDs such as `ABC` and
  `abc` shared one mapping. The columns now have a binary collation
  (`utf8mb4_0900_bin` on MySQL 8.0.17 or later, `utf8mb4_nopad_bin` on
  MariaDB, `utf8mb4_bin` on MySQL 5.7). `DbalIdMap::all()` returns the
  mappings in byte order of the source IDs there. Existing tables have to be
  changed manually, see [UPGRADE.md](UPGRADE.md)
  ([#116](https://github.com/CPS-IT/import-export-core/issues/116))
* Queue items stayed in processing after a failed task if `DataSourceQueue`
  and `DataTargetDBAL` used the same connection: the source marked the items
  as failed inside the open batch transaction of the target, and the rollback
  of the target undid it. The target now rolls back first
  ([#109](https://github.com/CPS-IT/import-export-core/issues/109))
* `DataSourceQueue::fail()` no longer marks items that were released and
  claimed again by another run, or finished in the meantime, if the
  repository implements `ClaimAwareQueueRepositoryInterface`
  ([#109](https://github.com/CPS-IT/import-export-core/issues/109))
* `DataSourceQueue::complete()` no longer marks items as finished that were
  released and claimed again by another run, or failed in the meantime, if
  the repository implements `ClaimAwareQueueRepositoryInterface`
  ([#115](https://github.com/CPS-IT/import-export-core/issues/115))
* Clones of `ValidateXMLPreProcessor` and `ValidateXMLFinisher` shared the
  loaded schema with the original. With two clones configured with different
  schemas, e.g. created by `ContainerInstantiator`, records could be
  validated against the schema of the other clone. Each clone now copies the
  schema ([#119](https://github.com/CPS-IT/import-export-core/issues/119))

### Security

* `HttpResourceLoader` follows redirects itself and checks the target of each
  redirect like the original URL (`http` or `https`, allowed host). A
  redirect to a host that is not allowed throws `ERROR_HOST_NOT_ALLOWED`;
  redirects to other allowed hosts are followed. A redirect from `https` to
  `http` is not followed. The PSR-18 client must not follow redirects itself
  (Guzzle's `sendRequest()` does not; configure Symfony's `Psr18Client` with
  `max_redirects: 0`)

## 0.6.2 - 2026-11-23

### Security

* `HttpResourceLoader` follows redirects itself and checks the target of each
  redirect like the original URL (`http` or `https`, allowed host). A
  redirect to a host that is not allowed throws `ERROR_HOST_NOT_ALLOWED`;
  redirects to other allowed hosts are followed. A redirect from `https` to
  `http` is not followed. The PSR-18 client must not follow redirects itself
  (Guzzle's `sendRequest()` does not; configure Symfony's `Psr18Client` with
  `max_redirects: 0`)

## 0.6.1 - 2026-11-22

### Fixed

* `Dbal\Queue\DbalQueueRepository`: in a TYPO3 process, claimed items had
  `createdAt` and `updatedAt` set to 1970-01-01, since TYPO3 registers a type
  for `datetime_immutable` that returns a mutable `\DateTime`
  ([#106](https://github.com/CPS-IT/import-export-core/issues/106))

## 0.6.0 - 2026-11-22

### Added

* `Persistence\FailureAwareInterface`: if a task fails, the processor calls
  `fail()` on its source and target before it passes the exception on. An
  exception thrown by `fail()` is added to the result as error message.
  `DataTargetDBAL` rolls back the transaction of the current batch,
  `DataSourceQueue` marks the items claimed in the run as failed
  ([#102](https://github.com/CPS-IT/import-export-core/issues/102))
* `Processor\ValidateXMLPreProcessor`, `Processor\XMLMapperPreProcessor`
  and `File\ValidateXMLFinisher`, moved from `ValidateXML` and `XMLMapper`
  of t3import_export. Schemas are loaded with the resource loader; their
  files must have the type `xsd`
  ([#25](https://github.com/CPS-IT/import-export-core/issues/25)):
  * schemas named in `xs:include`, `xs:import`, `xs:redefine` and
    `xs:override` are loaded with the same resource loader and file types,
    relative to the naming schema. Apart from the file that
    `ValidateXMLFinisher` validates, which it opens with `XMLReader` after
    the resource loader, libxml loads no files or URLs itself, so no
    external entities or DTDs are loaded
  * with the default loader, schemas importing a URL, e.g. the common
    `<xs:import namespace="http://www.w3.org/XML/1998/namespace"
    schemaLocation="http://www.w3.org/2001/xml.xsd"/>`, throw a
    `MissingResourceException` and stop the task. Use a local copy of the
    imported schema next to the schema, or a loader with
    `HttpResourceLoader` that allows the host
  * a schema that is not a valid XML schema throws a `ParseException` once,
    before the first record or file is validated
  * unlike the extension, `ValidateXMLFinisher` reads the whole document
    and does not validate it against a DTD it contains (for safety; the
    extension requested DTD validation, but read only the first node)

### Changed

* Components of a task run in the order of their integer keys (`10`, `15`,
  `20`); string keys follow in the order of the configuration. Before, the
  keys were kept but not sorted. Breaking for configurations whose integer
  keys are not in ascending order
  ([#81](https://github.com/CPS-IT/import-export-core/issues/81))
* The protected methods `quoteColumns()` and `types()` of `DataTargetDBAL`
  are removed. Breaking for subclasses that call or override them
  ([#98](https://github.com/CPS-IT/import-export-core/issues/98))
* If a task fails, `DataTargetDBAL` rolls back its open transaction and
  `DataSourceQueue` marks its claimed items as failed instead of leaving them
  in processing. Breaking for applications that roll back the connection
  themselves or release the items
  ([#102](https://github.com/CPS-IT/import-export-core/issues/102))

### Fixed

* The DBAL components work on Connection subclasses that quote names
  themselves or return their own query builder, such as the connection of
  TYPO3. Queries are built with the query builder of doctrine/dbal, and
  inserts, updates and deletes no longer use `Connection::insert()`,
  `update()` and `delete()`
  ([#98](https://github.com/CPS-IT/import-export-core/issues/98))

### Security

* `PathResolver` rejects dangling symbolic links, as the path itself or as
  one of its parent directories

## 0.5.0 - 2026-11-20

### Added

* `Resource\FileTypePolicy`: `DataSourceCSV`, `DataSourceXML` and
  `DataTargetCSV` accept only their file types in `file` (`csv`, `tsv`, `txt`
  or `xml`); the application can set other types
* `HttpResourceLoader` takes a list of allowed hosts
* `Persistence\EmptyRunAwareInterface`: targets that have to act when a
  task reads no records

### Changed

* `PathResolver` and the file components reject executable file names, e.g.
  `.php`, also as `a.php.csv`

### Fixed

* `DataTargetCSV` kept the file of the previous run if a task read no
  records, so an export that should be empty showed the old rows. It now
  writes an empty file (the header row with `fields`), also if all records
  were filtered
  ([#93](https://github.com/CPS-IT/import-export-core/issues/93))

## 0.4.0 - 2026-11-19

### Fixed

* Incremental mode wrote each record once more in its second run if the
  target ID is in another field than the source ID. `idMap` and
  `UnchangedRecordFilter` take the option `targetIdField`, which is left out
  of the checksum like the source ID field
  ([#85](https://github.com/CPS-IT/import-export-core/issues/85))
* Expressions ([#86](https://github.com/CPS-IT/import-export-core/issues/86)):
  * in conditions, `result` is a read-only `ResultView`, so an expression
    cannot change the result of a task
  * errors during the evaluation raise an `InvalidConfigurationException`
    (`ERROR_EVALUATION_FAILED`) instead of the exception of the
    ExpressionLanguage
  * a missing array key evaluates to null without a PHP warning; `upper`,
    `lower`, `trim` and `strtotime` accept null without a deprecation
  * ranges have at most 10000 elements (`ERROR_RANGE_TOO_LARGE`)

## 0.3.0 - 2026-11-19

### Added

* `ResourceLoaderInterface` with `FileResourceLoader`, `HttpResourceLoader`
  and `DelegatingResourceLoader`, and `PathResolverInterface` with
  `PathResolver`, which does not allow paths outside of its base directory
  ([#25](https://github.com/CPS-IT/import-export-core/issues/25))
* `DataSourceCSV` and `DataSourceXML`: read files row by row or element by
  element and can resume; `DataTargetCSV`. They replace the components of the
  same name in the extension
  ([#25](https://github.com/CPS-IT/import-export-core/issues/25))
* `NullDataSource` and `NullDataTarget`
  ([#25](https://github.com/CPS-IT/import-export-core/issues/25))
* `ResourceStream`: PSR-7 stream around a PHP stream resource;
  `TemporaryStream` extends it
* The processor moves messages of sources and targets into the result, after
  each batch and at the end of a task

## 0.2.0 - 2026-11-18

### Added

* Documentation index and decision record for the documentation; the
  configuration reference of the components is generated from their
  docblocks (`composer docs:reference`) and checked by `composer lint`
  ([#76](https://github.com/CPS-IT/import-export-core/issues/76))
* API reference generated with phpDocumentor and published with GitHub Pages
  ([#76](https://github.com/CPS-IT/import-export-core/issues/76))
* `ResultInterface`, implemented by `TaskResult`
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* `TransferProcessorInterface` and `DataTransferProcessor`: the processor
  moved from the extension into the core and depends on core interfaces only.
  It processes a single task; records can still be read in advance for
  several tasks with `buildQueue()`
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* `DemandProcessor`: processes all tasks of a demand with a shared result
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* `TransferTask`, `TransferSet`, `DataStream`, `DataStreamInterface`,
  `DemandInterface` and `TaskDemand`, moved from the extension
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* `DisableableInterface` for data targets that can be disabled per record
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* Factory and registry layer: `ComponentRegistry` (short names and default
  classes per component role), `ComponentFactory` (one factory for all
  roles), `Instantiator` and `ContainerInstantiator` (PSR-11),
  `TransferTaskFactory` and `TransferSetFactory`. New dependency
  `psr/container`
  ([#23](https://github.com/CPS-IT/import-export-core/issues/23))
* Pipeline contracts in `CPSIT\ImportExportCore\Pipeline\`: components return
  values instead of changing arguments by reference and receive their
  configuration once, when they are created. Components implementing the
  previous interfaces are wrapped in adapters
  ([#26](https://github.com/CPS-IT/import-export-core/issues/26))

* Batch processing: `DataTransferProcessor` reads records lazily and
  processes them in batches (`$batchSize`, default 100). Data targets
  implementing `BatchAwareInterface` are flushed after each batch.
  `persistAll()` is still called once per task
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* `TransferStatistics` (records read, persisted, skipped; batches), available
  through `ResultInterface::getStatistics()`. Collecting the converted records
  in the result can be switched off (`$collectRecords`); the counters are kept
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* PSR-14 events `TaskStarted`, `BatchProcessed` and `TaskFinished`, dispatched
  through an optional event dispatcher, e.g. for progress reports or to pause
  between batches. New dependency `psr/event-dispatcher`
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))

* Queue for staged transfers: `Queue\QueueItem`, `Queue\QueueRepositoryInterface`
  and `Queue\InMemoryQueueRepository`; `Persistence\DataTargetQueue` writes
  records into a queue, `Persistence\DataSourceQueue` reads and claims them.
  Claimed items are marked finished after the task
  (`CompletableSourceInterface`)
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* `DataStreamInterface::getStream()` and `setStream()`: the output of an
  export is held in a PSR-7 stream, so it can be written and read in chunks.
  `Stream\TemporaryStream` (backed by `php://temp`) is the default stream of
  `DataStream`. New dependency `psr/http-message`
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* State store in `CPSIT\ImportExportCore\State\`: `IdMapInterface` maps source
  IDs to target IDs per namespace (`IdMapping`, `NullIdMapping` for a missing
  mapping); `CheckpointStoreInterface` stores the position of a task
  (`Checkpoint`). In-memory and null implementations
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* `Pipeline\TaskContext`, passed to initializers and finishers: task key,
  task, result, ID map, checkpoint store and the checkpoint the run started
  from ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* Resuming interrupted tasks: `DataTransferProcessor` accepts an ID map and a
  checkpoint store. With a batch aware target, it saves a checkpoint after
  each batch and clears it when the task completed. A task with a checkpoint
  continues after it; sources implementing the new
  `Persistence\ResumableSourceInterface` continue from their cursor, other
  sources are read again and the processed records are skipped
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* Filters (`Pipeline\FilterInterface`, task key `filters`): run before the
  pre-processors on the record as read from the source; records they do not
  accept are skipped
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* Recording target IDs: with ID map settings on the task (`idMap: {namespace,
  sourceIdField}`, `State\IdMapSettings`), the processor records source ID,
  target ID and the checksum of the source record (`IdMapping::checksum()`)
  once the records are written: after `flushBatch()` for batch aware targets,
  after `persist()` for others. The target must implement the new
  `Persistence\IdentifyingTargetInterface` (`getTargetId($record)`)
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* `State\Component\ResolveReferencePreProcessor`: replaces source IDs in a
  field with target IDs from the ID map (single IDs, lists, separated
  strings); option `onMissing` (`fail`, `keep`, `empty`)
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* `State\Component\UnchangedRecordFilter`: incremental mode, skips records
  whose checksum matches their mapping
  ([#41](https://github.com/CPS-IT/import-export-core/issues/41))
* Database source and target based on Doctrine DBAL (`Dbal\`), usable
  without TYPO3. `DataSourceDBAL` reads a table with fields, equality
  conditions (`where`), order and limit; with `cursorField` it reads in pages
  (keyset pagination) and resumes after the last processed record.
  `DataTargetDBAL` inserts records or updates the row with the same `key`,
  writes each batch in one transaction and reports target IDs for the ID map.
  Connections come from a `ConnectionProviderInterface` by name
  (`ConnectionRegistry`). `doctrine/dbal` (^4.3) is a suggested dependency
  ([#42](https://github.com/CPS-IT/import-export-core/issues/42))
* DBAL implementations of the state stores and the queue repository:
  `Dbal\State\DbalIdMap`, `Dbal\State\DbalCheckpointStore` and
  `Dbal\Queue\DbalQueueRepository` (table names configurable; concurrent
  runners claim each queue item once). `Dbal\Schema\SchemaInstaller`
  creates their tables and adds missing columns; it never changes or drops
  anything. Table definitions are available via `TableProviderInterface`
  ([#42](https://github.com/CPS-IT/import-export-core/issues/42))
* Upsert by ID map: `State\Component\TargetIdPreProcessor` sets the target
  ID from the ID map, or removes the ID field if the record has no mapping
  yet. `DataTargetDBAL` inserts records that have none of the `key` fields.
  A second run then updates the rows of the first run without extra columns
  such as `import_id` in the target table
  ([#56](https://github.com/CPS-IT/import-export-core/issues/56))
* `Processor\SetValuesPreProcessor` sets fields to constant values, and
  `Dbal\RelationListPreProcessor` sets the IDs related to a record from a
  relation (MM) table, e.g. to map them with `ResolveReferencePreProcessor`
  ([#58](https://github.com/CPS-IT/import-export-core/issues/58))
* `Pipeline\ProcessedRecordFilterInterface`: filters that run after the
  pre-processors and receive the pre-processed and the source record.
  `IdMapping::recordChecksum()`
  ([#62](https://github.com/CPS-IT/import-export-core/issues/62))
* `Processor\ValueRulesPreProcessor` applies declarative rules in order:
  fallback, default, copy, rename, map, remove, trim and join, each with an
  optional condition (`equals`, `in`, `empty`). No expressions are evaluated
  ([#64](https://github.com/CPS-IT/import-export-core/issues/64))
* `DataSourceDBAL` option `filter`: comparisons, NULL checks, `all`/`any`/`not`
  groups, relative dates (`{date: "-P2Y", from: "today"}`) and
  `exists`/`notExists` on a related table, as parameterized SQL
  (`Dbal\Filter`). Option `timezone` for the relative dates (default: PHP's
  default time zone); optional clock as second constructor argument
  ([#66](https://github.com/CPS-IT/import-export-core/issues/66))
* Pre-processors moved from t3import_export, with the same configuration and
  the test cases of the extension: `Processor\AddArraysPreProcessor`,
  `CleanPreProcessor`, `ImplodeArrayPreProcessor`, `StringToTimePreProcessor`
  and `UnsetEmptyFieldsPreProcessor`. Field lists may be a list or a
  comma-separated string. Differences to the extension: unknown options and
  incomplete `str_replace` options of `Clean` are rejected, `false` disables a
  `Clean` option, and a target value of `AddArrays` that is no array becomes the
  first element instead of causing an error
  ([#68](https://github.com/CPS-IT/import-export-core/issues/68))
* `ValueRulesPreProcessor`: rule `wrap` (`prefix`/`suffix` around a non-empty
  value) and paths for `remove` (`address.street`, `children.*.hidden`). They
  replace `ConcatenateFields.wrap`/`noTrimWrap` and `RemoveFields.children` of
  t3import_export. Unlike `ConcatenateFields`, `'0'` is not empty and is
  wrapped
  ([#69](https://github.com/CPS-IT/import-export-core/issues/69))
* Conditions: `Condition\ConditionEvaluator` evaluates the option `disable`
  of components (`true`/`1`, `if.result.hasMessage` with message IDs, or
  `expression`). `DataTransferProcessor` applies it to configurable components
  that do not implement `DisableableInterface`, so the core components can be
  disabled like the components of t3import_export. A custom evaluator can be
  passed to the processor (`$conditionEvaluator`)
  ([#24](https://github.com/CPS-IT/import-export-core/issues/24))
* `Expression\ExpressionEvaluator` (Symfony ExpressionLanguage with the
  functions `upper`, `lower`, `trim`, `date` and `strtotime`) and
  `Processor\EvaluateExpressionsPreProcessor`, moved from t3import_export.
  New dependency `symfony/expression-language`
  ([#24](https://github.com/CPS-IT/import-export-core/issues/24))

### Deprecated

* The component interfaces in `CPSIT\ImportExportCore\Component\`
  (`InitializerInterface`, `PreProcessorInterface`, `ConverterInterface`,
  `PostProcessorInterface`, `FinisherInterface`). Implement the interfaces in
  `CPSIT\ImportExportCore\Pipeline\` instead
  ([#26](https://github.com/CPS-IT/import-export-core/issues/26))
* `DataStreamInterface::setStreamBuffer()` and `getStreamBuffer()`. Use
  `setStream()` and `getStream()` instead
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))

### Changed

Migration of breaking changes is described in [UPGRADE.md](UPGRADE.md).

* Breaking: `isDisabled()` of the component interfaces accepts
  `?ResultInterface` instead of `?TaskResult`. Implementations must change
  the parameter type
  ([#22](https://github.com/CPS-IT/import-export-core/issues/22))
* Compared to the processor in the extension:
  * `process()` takes one task and returns a `ResultInterface` instead of an
    array; use `DemandProcessor` for several tasks
  * a task that is not queued is read from its data source instead of being
    skipped
  * queued records are removed from the queue after the task was processed
  * a task without data source or data target raises an
    `InvalidConfigurationException`
  * records from a generator are accepted
  * a finisher cannot replace the result object
  * the target is checked with `DisableableInterface` instead of the
    extension's `AbstractComponent`
* Compared to the factories in the extension
  ([#23](https://github.com/CPS-IT/import-export-core/issues/23)):
  * configurable components always receive a configuration; without `config`
    it is `[]`. Before, a data source without `config` raised an exception and
    other components were not configured
  * the configuration is set once by the component factory
  * a set that refers to an undefined task raises an
    `InvalidConfigurationException` instead of skipping the task
  * `TransferSetFactory::create()` receives the task definitions instead of
    reading them from the configuration handler
  * there is no fallback to `NullComponent` and no check of `object.class` in
    target settings
* Breaking: the processor works with the pipeline contracts
  ([#26](https://github.com/CPS-IT/import-export-core/issues/26)):
  * initializers do not receive records and cannot add records
  * finishers receive the result only, no records
  * changes of post-processors to the record before conversion are discarded
  * `TransferTask` wraps components implementing the deprecated interfaces in
    adapters; its getters return the pipeline interfaces
  * components are skipped per record only if they implement
    `DisableableInterface`; the adapters do
  * records must be arrays if the task has pre-processors, converters or
    post-processors
* Compared to the queue in the extension
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40)):
  * items are marked processing when read and finished after the task;
    before, their status was never changed and they were read again on every
    run
  * the payload is an array (stored as JSON by repositories), not a string;
    the checksum is computed from queue identifier and JSON
  * `DataSourceQueue` option `batchSize` is called `limit`
  * queue identifiers no longer need to start with `import.` or `export.`
  * `DataTargetQueue` raises an exception for records that are not arrays
    instead of returning `false`
* `buildQueue()` reads records of generators in advance. Before, the
  generator was stored and read only when the task was processed
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* Breaking: `DataStreamInterface` declares `getStream()` and `setStream()`.
  `DataStream` keeps its content in a stream; `getStreamBuffer()` returns
  null for an empty stream, also after `setStreamBuffer('')`
  ([#40](https://github.com/CPS-IT/import-export-core/issues/40))
* Breaking: `UnchangedRecordFilter` runs after the pre-processors, so changes
  in values they add (relation lists, resolved references) are detected. The
  ID map stores the checksum of the pre-processed record without its ID
  field instead of the checksum of the source record; the first run after the
  upgrade writes all records once. `DataTransferProcessor::recordMapping()`
  has a new parameter `$processedRecord`
  ([#62](https://github.com/CPS-IT/import-export-core/issues/62))

### Removed

* `RenderContentInterface`: rendering of TypoScript content objects belongs to
  TYPO3, and the core does not use it
  ([#70](https://github.com/CPS-IT/import-export-core/issues/70))

## 0.1.0 - 2026-11-08

First release. The library contains the parts of the TYPO3 extension
[Import & Export](https://github.com/dwenzel/t3import_export) that do not
depend on TYPO3.

### Added

* component interfaces for initializers, pre-processors, converters,
  post-processors and finishers
* data source and data target interfaces
* messaging (`Message`, `MessageContainer`), `TaskResult`, transfer task and
  set interfaces
* configurable, identifiable and logging interfaces and traits
* YAML configuration: parser, loader, `ConfigurationHandler` and
  `YamlConfigurationProvider` for loading all files of a directory
* exception interface `ImportExportExceptionInterface`; all exceptions extend
  SPL exceptions
* documentation: README, CONTRIBUTING (branching model, release process),
  architecture overview

### Changed (compared to the development state used by the extension)

* configuration uses a neutral schema (`import|export` -> `tasks|sets`)
  instead of `module.tx_t3importexport.settings`
  ([#15](https://github.com/CPS-IT/import-export-core/issues/15))
* later configuration files replace values of earlier ones instead of being
  merged with `array_merge_recursive()`
  ([#16](https://github.com/CPS-IT/import-export-core/issues/16))
* native types on public interfaces; PHPStan level 6
  ([#19](https://github.com/CPS-IT/import-export-core/issues/19))

### Removed

* `MissingDatabaseException`, `InvalidColumnMapException` and the constants
  `ConfigurableInterface::KEY_TABLE`, `KEY_WHERE`, `KEY_SET_FIELDS`,
  `KEY_TYPES` (database-specific, moved to the extension)
  ([#20](https://github.com/CPS-IT/import-export-core/issues/20))
* `Resources/config/services.yaml` and TYPO3 development dependencies
  ([#21](https://github.com/CPS-IT/import-export-core/issues/21))

### Fixed

* `MessageContainerTrait` no longer declares a constructor; `LoggingTrait`
  works without `ERROR_CODES`; `TaskResult` implements `Countable`
  ([#18](https://github.com/CPS-IT/import-export-core/issues/18))
