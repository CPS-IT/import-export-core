# Components

The components of the core, by role, in the order of processing. Each page
explains what the component does and when to use it, lists its options and
gives a simple and a complex example.

The options of each component are described by a JSON schema, see
[JSON schemas of the components](../Schemas.md). The list of options on a
page is generated from that schema by `composer docs:reference`, between
the lines `<!-- generated:options <identifier> -->` and
`<!-- /generated:options -->`; do not edit it there, but change the schema
and run the command again. The rest of the page is written by hand. The same
options are listed in the reference [Components.md](../Components.md),
which is generated from the schemas and the class docblocks.

How tasks, sets and components are configured in general (`class`, `config`,
`identifier`, order of components, `disable`) is described in
[Configuration of tasks and sets](../README.md).

## Common rules

* `component` is the identifier of the component, e.g.
  `processor.set-values@1` (each page names it under "Identifier"), a short
  name that the application registered for the role, or the fully qualified
  class name, e.g. `CPSIT\ImportExportCore\Processor\SetValuesPreProcessor`.
  `class` is a synonym of `component`; only one of them may be set. The
  identifiers of the core work if the application builds its registry with
  a container (`ContainerFactory`, or `ComponentPass` in its own container),
  see [Writing components](../../Developer/Components.md#registering-with-an-attribute).
* `config` holds the options. An invalid configuration throws an
  `InvalidConfigurationException` (code 1451659793) when the task is
  created, not while records are processed.
* Initializers, filters, pre-processors, converters, post-processors and
  finishers accept the option `disable`. Data sources are never disabled;
  data targets only if their class implements `DisableableInterface`, which
  then decides itself. Of the data targets of the core, only
  `DataTargetDBAL` implements it, to skip records in mode `update-only`; it
  does not read `disable`. See
  [Disabling components](../README.md#disabling-components).
* Some components need services in their constructor, e.g. a database
  connection provider or the ID map. The default instantiator cannot create
  them; the application has to use a `ContainerInstantiator`, as the
  container of `ContainerFactory` does. The pages name these services under
  "Requirements".

## Data sources

Key in the task: `source`. Exactly one per task.

| Component | Purpose |
|---|---|
| [DataSourceDBAL](Sources/DataSourceDBAL.md) | reads records from a database table (Doctrine DBAL) |
| [DataSourceCSV](Sources/DataSourceCSV.md) | reads records from a CSV file |
| [DataSourceXML](Sources/DataSourceXML.md) | reads records from an XML file |
| [DataSourceQueue](Sources/DataSourceQueue.md) | reads and claims records from a queue |
| [NullDataSource](Sources/NullDataSource.md) | returns no records |

## Initializers

Key in the task: `initializers`. Run once before the records are read.

The core has no initializers. The TYPO3 extension t3import_export provides
some, e.g. to truncate tables.

## Filters

Key in the task: `filters`. Decide whether a record is processed.

| Component | Purpose |
|---|---|
| [NotEmptyFilter](Filters/NotEmptyFilter.md) | skips records in which one of the given fields is empty after the pre-processors |
| [UnchangedRecordFilter](Filters/UnchangedRecordFilter.md) | skips records that did not change since the last run (incremental mode) |

## Pre-processors

Key in the task: `preProcessors`. Change the record array.

| Component | Purpose |
|---|---|
| [AddArraysPreProcessor](PreProcessors/AddArraysPreProcessor.md) | appends the values of array fields to a field |
| [CleanPreProcessor](PreProcessors/CleanPreProcessor.md) | cleans string fields with PHP string functions |
| [EvaluateExpressionsPreProcessor](PreProcessors/EvaluateExpressionsPreProcessor.md) | sets fields from expressions |
| [ImplodeArrayPreProcessor](PreProcessors/ImplodeArrayPreProcessor.md) | joins the values of an array field to a string |
| [SetValuesPreProcessor](PreProcessors/SetValuesPreProcessor.md) | sets fields to constant values |
| [StringToTimePreProcessor](PreProcessors/StringToTimePreProcessor.md) | converts date strings to Unix timestamps |
| [UnsetEmptyFieldsPreProcessor](PreProcessors/UnsetEmptyFieldsPreProcessor.md) | removes fields with empty values |
| [ValueRulesPreProcessor](PreProcessors/ValueRulesPreProcessor.md) | applies declarative rules (fallback, default, copy, map, ...) |
| [ValidateXMLPreProcessor](PreProcessors/ValidateXMLPreProcessor.md) | checks that fields hold well-formed or valid XML |
| [XMLMapperPreProcessor](PreProcessors/XMLMapperPreProcessor.md) | marks fields for writing as XML |
| [LookupPreProcessor](PreProcessors/LookupPreProcessor.md) | copies columns of a row of another table into the record |
| [RelationListPreProcessor](PreProcessors/RelationListPreProcessor.md) | reads related IDs from a relation table |
| [ResolveReferencePreProcessor](PreProcessors/ResolveReferencePreProcessor.md) | replaces source IDs with target IDs from the ID map |
| [TargetIdPreProcessor](PreProcessors/TargetIdPreProcessor.md) | sets the target ID of a record written before (upsert) |

## Converters

Key in the task: `converters`. Convert the record, e.g. into an object.

The core has no converters. The TYPO3 extension t3import_export provides
some, e.g. to create domain objects.

## Post-processors

Key in the task: `postProcessors`. Change the converted record.

The core has no post-processors. The TYPO3 extension t3import_export
provides some.

## Data targets

Key in the task: `target`. Exactly one per task.

| Component | Purpose |
|---|---|
| [DataTargetDBAL](Targets/DataTargetDBAL.md) | writes records into a database table (Doctrine DBAL) |
| [DataTargetCSV](Targets/DataTargetCSV.md) | writes records into a CSV file |
| [DataTargetQueue](Targets/DataTargetQueue.md) | writes records into a queue |
| [NullDataTarget](Targets/NullDataTarget.md) | writes nothing |

## Finishers

Key in the task: `finishers`. Run once after all records were written.

| Component | Purpose |
|---|---|
| [ValidateXMLFinisher](Finishers/ValidateXMLFinisher.md) | checks that an XML file is well-formed or valid against a schema |
