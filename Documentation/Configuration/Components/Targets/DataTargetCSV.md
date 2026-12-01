# DataTargetCSV

`CPSIT\ImportExportCore\File\DataTargetCSV`

Role: data target (key `target` in the task)

Writes records into a CSV file, one row per record. Rows end with a line
feed (`\n`).

The file is created, or replaced, when the first record is written, and
closed at the end of the task (`persistAll()`). If no record was written,
because the source returned none or all records were filtered, the file is
replaced with an empty one: only the header row if `fields` is given,
otherwise without content (only the byte order mark with `bom`). So an
export never keeps the rows of an earlier run.

Records must be arrays. The columns are `fields`, or the fields of the first
record. Fields missing in a record are written as empty values; fields of a
record that are not columns are not written. Values are written as follows:

| Value | Written as |
|---|---|
| `null` | empty value |
| `true`, `false` | `1`, `0` |
| other scalar values | the value as string |
| `Stringable` object | the string of the object |
| other values, e.g. arrays | JSON |

The target is not batch aware: it writes no checkpoints, and the file is
written from the start in every run.

## When to use

* An export for another system or for people who open the file in a
  spreadsheet application.
* A queue or a database table should be written to a file for checks.

## Requirements

* The default path resolver (`PathResolver`) resolves `file` relative to the
  working directory. Absolute paths, `..` and stream wrappers are not
  allowed. The application can pass another `PathResolverInterface` as
  constructor argument, e.g. with another base directory.
* The allowed file types are passed as constructor argument. Default: `csv`,
  `tsv`, `txt`. Executable files are never allowed.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `file` | string | | yes | Path of the file, resolved by the path resolver. Missing directories are created. Must not be empty. |
| `fields` | list of strings or comma-separated string | fields of the first record | no | Fields to write, in this order. Must not be empty, contain empty names or contain a name twice. |
| `header` | bool | `true` | no | Writes the field names in the first row. |
| `delimiter` | string | `,` | no | One character. |
| `enclosure` | string | `"` | no | One character. |
| `escape` | string | `\` | no | One character, or `''` for none. |
| `bom` | bool | `false` | no | Starts the file with a UTF-8 byte order mark, e.g. for spreadsheet applications. |

`header` and `bom` must be booleans; `1` or `'true'` are not accepted. An
invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

Errors while records are written:

| Exception | Code | When |
|---|---|---|
| `InvalidConfigurationException` | 1795200801 | `file` has a type that is not allowed. |
| `PersistenceException` | 1795200702 | The path is not allowed by the path resolver, or the directory or the file cannot be created or written. |
| `UnexpectedValueException` | 1795200701 | The record is not an array, e.g. a converter returned an object. |
| `JsonException` | | A value cannot be encoded as JSON, e.g. a string that is not valid UTF-8 inside an array. |

## Simple example

Writes the fields of the records into `var/export/contacts.csv`, with a
header row:

```yaml
target:
  class: CPSIT\ImportExportCore\File\DataTargetCSV
  config:
    file: var/export/contacts.csv
```

## Complex example

Exports news from a database table into a file for a spreadsheet
application: semicolon as delimiter, byte order mark, fixed columns. The
date is formatted with an expression, and `categories` is a list that is
joined to a string first:

```yaml
export:
  tasks:
    newsCsv:
      label: News as CSV
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          table: tx_news
          fields: [uid, title, datetime, hidden]
          where:
            hidden: 0
          orderBy:
            datetime: DESC
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Dbal\RelationListPreProcessor
          config:
            table: tx_news_category_mm
            targetField: categories
        20:
          class: CPSIT\ImportExportCore\Processor\EvaluateExpressionsPreProcessor
          config:
            fields:
              date: "date('Y-m-d', record['datetime'])"
        30:
          class: CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor
          config:
            fields:
              categories:
                wrap: '|'
      target:
        class: CPSIT\ImportExportCore\File\DataTargetCSV
        config:
          file: var/export/news.csv
          fields: [uid, title, date, categories]
          delimiter: ';'
          bom: true
```

See the options in the generated
[reference](../../Components.md#datatargetcsv).
