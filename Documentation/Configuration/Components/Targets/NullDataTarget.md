# NullDataTarget

`CPSIT\ImportExportCore\Persistence\NullDataTarget`

Role: data target (key `target` in the task)

A data target that does not write anything. Records that reach the target
are counted as persisted in the statistics of the result.

The target reports no target IDs, so it cannot be used with the task option
`idMap`.

## When to use

* A task only runs initializers or finishers, e.g. to validate a file with
  `ValidateXMLFinisher`. Combine it with `NullDataSource`.
* A configuration is tried: the source, filters and pre-processors run, and
  the result shows how many records were read, skipped and persisted, but
  nothing is written.

## Requirements

None.

## Options

None. The target ignores `config`.

## Simple example

```yaml
target:
  class: CPSIT\ImportExportCore\Persistence\NullDataTarget
```

## Complex example

A dry run of an import: the records of a CSV file pass the pre-processors,
and `ValidateXMLPreProcessor` checks the XML in the field `content`. The
messages of the pre-processor are in the result; no record is written:

```yaml
import:
  tasks:
    articlesDryRun:
      label: Check articles
      source:
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/articles.csv
          recordNumberField: row
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor
          config:
            fields: content
            identifier: row
      target:
        class: CPSIT\ImportExportCore\Persistence\NullDataTarget
```

See the generated [reference](../../Components.md#nulldatatarget).
