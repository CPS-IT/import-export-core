# NullDataSource

`CPSIT\ImportExportCore\Persistence\NullDataSource`

Identifier: `source.null@1`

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

<!-- generated:options source.null@1 -->

None.

<!-- /generated:options -->

The source does not read `config`; options given there are ignored.

## Simple example

```yaml
source:
  component: source.null@1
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
        component: source.null@1
      target:
        component: target.null@1
      finishers:
        10:
          component: finisher.validate-xml@1
          config:
            file: var/import/catalog.xml
            schema:
              file: config/schema/catalog.xsd
    importCatalog:
      label: Import catalog
      source:
        component: source.xml@1
        config:
          file: var/import/catalog.xml
          element: product
      target:
        component: target.database@1
        config:
          table: products
          key: [sku]
  sets:
    catalog:
      tasks: validateCatalog, importCatalog
```

See also the generated [reference](../../Components.md#nulldatasource).
