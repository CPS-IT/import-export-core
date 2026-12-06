# Architecture

This document describes the purpose of the library, its current state and the
planned direction. It replaces the earlier planning documents
(`ImplementationPlan.md`, `ProposedInterfaceDesign.md`, `ComponentAnalysis.md`,
`Feature/YamlConfigurationLoader.md`); they remain available in the git history.

## Goal

`cpsit/import-export-core` provides the import and export functionality
independent of TYPO3. The TYPO3 extension
[Import & Export](https://github.com/dwenzel/t3import_export) (`t3import_export`)
consumes it and contains only CMS-specific classes: backend module, commands,
TYPO3 database connections, FAL access, Extbase property mapping.

Rules:

* The core does not depend on TYPO3 packages, and it does not encode TYPO3
  structures (TypoScript paths, TCA conventions, Extbase or FAL types), not
  even in docblocks.
* Dependencies point from the extension to the core, never back.
* Extension points are interfaces in the core. TYPO3-specific behaviour is
  added by implementing them in the extension (adapters).

## Processing model

An import or export is described by a *task*. Tasks can be grouped into *sets*.
A task is processed in this order:

1. The **data source** returns the records (`DataSourceInterface::getRecords()`).
2. **Initializers** run once before the records are processed.
3. For each record:
   1. **Pre-processors** modify the record array.
   2. **Converters** turn the record into the target representation.
   3. **Post-processors** modify the converted record.
   4. The **data target** persists it (`DataTargetInterface::persist()`).
4. The data target finishes (`persistAll()`).
5. **Finishers** run once after all records.

Components report messages (`MessageContainer`) and contribute to a result
(`ResultInterface`, implemented by `TaskResult`).

The orchestration is `Service\DataTransferProcessor`
(`TransferProcessorInterface`). It processes one task; `Service\DemandProcessor`
processes all tasks of a demand with a shared result. Records are read lazily
and processed in batches; batch aware targets are flushed after each batch,
and PSR-14 events (`TaskStarted`, `BatchProcessed`, `TaskFinished`,
`TaskFailed`) allow progress reports, throttling and reacting to failed
tasks. The result keeps counters
(`TransferStatistics`); collecting the converted records can be switched off.
Staged transfers use a queue (`Queue\`): `DataTargetQueue` writes records
into a `QueueRepositoryInterface`, `DataSourceQueue` reads and claims them and
marks them finished after the task. The core contains an in-memory and a DBAL
repository; the extension uses the DBAL repository on its own table. Data
streams hold a PSR-7 stream (`Stream\`)
([#40](https://github.com/CPS-IT/import-export-core/issues/40)). The task and
set models (`TransferTask`, `TransferSet`) are part of the core.

`Dbal\DataSourceDBAL` and `Dbal\DataTargetDBAL` read from and write to
database tables via Doctrine DBAL, without TYPO3. They get their connections
by name from a `Dbal\ConnectionProviderInterface`, so a task can read from
one database and write to another. Conditions are configured as field/value
pairs and passed as parameters; there is no SQL in the configuration. The
source supports resuming with a cursor field; the target commits each batch
in one transaction and reports target IDs for the ID map. `doctrine/dbal` is
an optional dependency ([#42](https://github.com/CPS-IT/import-export-core/issues/42)).

The ID map, the checkpoint store and the queue repository also have DBAL
implementations (`Dbal\State\DbalIdMap`, `Dbal\State\DbalCheckpointStore`,
`Dbal\Queue\DbalQueueRepository`), e.g. with SQLite for a standalone runner.
They describe their tables via `Dbal\Schema\TableProviderInterface`;
`Dbal\Schema\SchemaInstaller` creates missing tables and columns in an
explicit setup step, and other schema tools can use the same definitions.

For an upsert by ID map, `State\Component\TargetIdPreProcessor` sets the
target ID of a record written in an earlier run, and removes the ID field of
new records; `DataTargetDBAL` with that field as `key` then updates or
inserts. The target table needs no columns for the source ID
([#56](https://github.com/CPS-IT/import-export-core/issues/56)).

Generic pre-processors without TYPO3 are in `Processor\`
(`SetValuesPreProcessor`, `ValueRulesPreProcessor`); `Dbal\RelationListPreProcessor` reads related IDs
from a relation table ([#58](https://github.com/CPS-IT/import-export-core/issues/58)),
`Dbal\LookupPreProcessor` copies columns of one or more rows of another table
into the record ([#139](https://github.com/CPS-IT/import-export-core/issues/139)).
The generic pre-processors of the extension (`AddArrays`, `Clean`,
`ImplodeArray`, `StringToTime`, `UnsetEmptyFields`) moved there with their
test cases ([#68](https://github.com/CPS-IT/import-export-core/issues/68));
`XMLMapperPreProcessor` and `ValidateXMLPreProcessor` followed with the XML
components, together with `File\ValidateXMLFinisher`
([#25](https://github.com/CPS-IT/import-export-core/issues/25)).
`EvaluateExpressionsPreProcessor` sets fields from expressions
(`Expression\ExpressionEvaluator`, Symfony ExpressionLanguage).

The option `disable` in the configuration of a component is evaluated by the
processor with a `Condition\ConditionEvaluatorInterface`: `true`/`1`,
`if.result.hasMessage` or an `expression` with the variables `record` and
`result`. Components implementing `DisableableInterface`, e.g. the adapters
of deprecated components, decide themselves
([#24](https://github.com/CPS-IT/import-export-core/issues/24)).

`Factory\TransferSetFactory` and `Factory\TransferTaskFactory` build sets and
tasks from configuration. Components are built by one
`Factory\ComponentFactory` for all roles. It resolves the class with a
`ComponentRegistry` (component identifier such as `processor.acme.prefix@1`,
short name or fully qualified class name, optional default class per role)
and creates the object with an `InstantiatorInterface`: `Instantiator` uses
`new`, `ContainerInstantiator` gets a clone from a PSR-11 container.
Components declare their identifiers with `Attribute\AsComponent`; in a
Symfony container, `DependencyInjection\ComponentPass` registers them in the
registry and fails on duplicate identifiers while the container is built
([#133](https://github.com/CPS-IT/import-export-core/issues/133)).
`DependencyInjection\CoreServices` defines the services of the core, and
`DependencyInjection\ContainerFactory` builds a container for applications
without an own one. The extension registers its components and defaults in
the registry ([#23](https://github.com/CPS-IT/import-export-core/issues/23)).

Components implement the pipeline contracts in `Pipeline\`: they return
values and receive their configuration once, when they are created.
Components implementing the deprecated interfaces in `Component\` are
wrapped in adapters (`Pipeline\Legacy\`) by the component factory and by
`TransferTask`, so the processor only works with the pipeline contracts
([#26](https://github.com/CPS-IT/import-export-core/issues/26)). Typed task
and component definitions are planned as a follow-up
([#47](https://github.com/CPS-IT/import-export-core/issues/47)).

## Current state

The state of `main`; the latest release is 0.8.0. Changes on `main` that are
not released yet are listed in the `Unreleased` section of
[UPGRADE.md](https://github.com/CPS-IT/import-export-core/blob/main/UPGRADE.md),
if there is one.

| Namespace (`CPSIT\ImportExportCore\`) | Content |
|---------------------------------------|---------|
| (root)                 | `ConfigurableInterface`, `IdentifiableInterface`, `LoggingInterface` and traits |
| `Attribute\`           | `AsComponent`: identifiers of a component class |
| `Component\`           | `ComponentInterface`, `DisableableInterface`; deprecated component interfaces (see [Legacy](Developer/Legacy.md)) |
| `Condition\`           | `ConditionEvaluator` for the option `disable` |
| `Configuration\`       | `ConfigurationHandler`, `YamlConfigurationLoader`, `YamlConfigurationProvider` |
| `Dbal\`                | `DataSourceDBAL`, `DataTargetDBAL`, `RelationListPreProcessor`, `LookupPreProcessor`, connections, structured query filters; DBAL implementations of the queue and state stores, schema installer |
| `DependencyInjection\` | `ComponentPass`, `CoreServices`, `ContainerFactory` |
| `Domain\Model\`        | `TransferTask`, `TransferSet`, `TaskResult`, `TransferStatistics`, `DataStream`; `Dto\TaskDemand`, the input of `DemandProcessor` |
| `Event\`               | `TaskStarted`, `BatchProcessed`, `TaskFinished`, `TaskFailed` |
| `Exception\`           | `ImportExportExceptionInterface` and exceptions |
| `Expression\`          | `ExpressionEvaluator` (Symfony ExpressionLanguage) |
| `Factory\`             | `ComponentFactory`, `ComponentRegistry`, `ComponentIdentifier`, `ComponentRole`, instantiators, task and set factories |
| `File\`                | `DataSourceCSV`, `DataSourceXML`, `DataTargetCSV`, `ValidateXMLFinisher` |
| `Messaging\`           | `Message`, `MessageContainer` and interfaces |
| `Persistence\`         | `DataSourceInterface`, `DataTargetInterface` and their optional interfaces; `DataSourceQueue`, `DataTargetQueue`, `NullDataSource`, `NullDataTarget` |
| `Pipeline\`            | the pipeline contracts and `TaskContext`; adapters for deprecated components (`Legacy\`) |
| `Processor\`           | generic pre-processors; `NotEmptyFilter` |
| `Queue\`               | `QueueRepositoryInterface`, `ClaimAwareQueueRepositoryInterface`, `ClaimReleasingQueueRepositoryInterface`, `QueueItem`, `InMemoryQueueRepository` |
| `Resource\`            | resource loaders and path resolution |
| `Schema\`              | `ComponentSchemaRegistry` and `JsonSchemaConfigurationValidator`: validation of component configurations against the JSON schemas (opt-in) |
| `Service\`             | `TransferProcessorInterface`, `DataTransferProcessor`, `DemandProcessor`, `YamlConfigurationParser` |
| `State\`               | ID map and checkpoint store; state components (`TargetIdPreProcessor`, `ResolveReferencePreProcessor`, `UnchangedRecordFilter`) |
| `Stream\`              | PSR-7 streams |

The components and their options are described in
[Configuration](Configuration/README.md); the JSON schemas in
`Resources/Schema/` describe the options of each component. The changes of
each version are listed in
[CHANGELOG.md](https://github.com/CPS-IT/import-export-core/blob/main/CHANGELOG.md),
breaking changes with migration notes in
[UPGRADE.md](https://github.com/CPS-IT/import-export-core/blob/main/UPGRADE.md).

While the version is `0.x`, a new minor version may change the interfaces.

## Direction

The planned work is listed in the
[roadmap](https://github.com/CPS-IT/import-export-core/blob/main/ROADMAP.md):

* 0.8.0 (released): components are referenced by a short, versioned
  identifier such as `processor.set-values@1`, in addition to the class name;
  JSON schemas describe the configuration of each component, can validate it
  at runtime, and are the source of the documentation of the options.
* 0.13.0: components of the extension that need no TYPO3 move into the core:
  the `ArrayToXMLStream` converter and the file and XML stream targets, DBAL
  initializers, a structured lookup and a file storage interface. The
  extension keeps deprecated adapters and adds the TYPO3 parts by
  implementing core interfaces.
* Before 1.0.0: typed task and component definitions
  ([#47](https://github.com/CPS-IT/import-export-core/issues/47)), immutable
  task and set definitions
  ([#28](https://github.com/CPS-IT/import-export-core/issues/28)), and
  injected collaborators instead of the message traits
  ([#27](https://github.com/CPS-IT/import-export-core/issues/27)).

Classes that stay in the extension: backend module and commands, the TYPO3
database connections, `EXT:` path resolution, Extbase repositories and
property mapping, the FAL implementation of the file storage, slug and
translation post-processors, upgrade wizards and cache clearing, and the
deprecated adapters of the moved components until the extension's 5.0.
