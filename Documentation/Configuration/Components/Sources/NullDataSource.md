# NullDataSource

`CPSIT\ImportExportCore\Persistence\NullDataSource`

Role: data source (key `source` in the task)

A data source without records. Every task needs a source; this one lets a
task run only its initializers and finishers.

Without records, no filter, processor or converter runs, and `persistAll()`
of the target is not called. A target implementing
`EmptyRunAwareInterface`, e.g. `DataTargetCSV`, gets `persistEmptyRun()`
instead, unless the run resumed from a checkpoint.

## When to use

* A task that only runs initializers, e.g. to prepare tables, or only
  finishers, e.g. to validate a file.
* Trying a configuration without reading data.

## Requirements

None.

## Options

None. The source does not read `config`; options given there are ignored.

## Simple example

```yaml
source:
  class: CPSIT\ImportExportCore\Persistence\NullDataSource
```

## Complex example

A set first checks a delivered XML file and then imports it. The first task
has no records; it only runs the finisher. Its target writes nothing either:

```yaml
import:
  tasks:
    validateCatalog:
      label: Validate catalog
      source:
        class: CPSIT\ImportExportCore\Persistence\NullDataSource
      target:
        class: CPSIT\ImportExportCore\Persistence\NullDataTarget
      finishers:
        10:
          class: CPSIT\ImportExportCore\File\ValidateXMLFinisher
          config:
            file: var/import/catalog.xml
            schema:
              file: config/schema/catalog.xsd
    importCatalog:
      label: Import catalog
      source:
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/catalog.xml
          element: product
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: products
          key: [sku]
  sets:
    catalog:
      tasks: validateCatalog, importCatalog
```

See the generated [reference](../../Components.md#nulldatasource).
