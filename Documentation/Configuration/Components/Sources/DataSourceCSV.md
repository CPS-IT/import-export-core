# DataSourceCSV

`CPSIT\ImportExportCore\File\DataSourceCSV`

Role: data source (key `source` in the task)

Reads records from a CSV file, one record per row. Each record is an array
of field name => value. Values are strings; an empty value is `''`.

The file is read row by row, so large files are not held in memory. Details:

* A UTF-8 byte order mark at the start of the file is removed.
* Empty rows are skipped.
* A value with line breaks, inside the enclosure, is part of one row.
* Values are converted from `encoding` to UTF-8.
* A row with more or fewer values than fields is skipped and reported as
  error 1795200501, with its row number. With `strict`, it ends the task
  with a `ParseException` instead. Row numbers count the rows of the file,
  including the header and empty rows.
* If the header row has duplicate column names, only the last column of
  each name is used; the values of the other columns are not in the
  record. This is reported once per read as warning 1795200504, with the
  names. To read all columns, name them with `fields` and `header: true`.

The source is resumable: the cursor holds the number and the byte position
of the last record read. If a task is interrupted, the next run continues
after the last record of the last completed batch. Checkpoints are only
saved if the target is batch aware and the processor has a checkpoint
store.

## When to use

* Importing data that another system exports as CSV, e.g. from a
  spreadsheet application.
* Large files: the file is not held in memory, and an interrupted task can
  continue.

## Requirements

* The default resource loader (`FileResourceLoader`) reads files relative to
  the working directory. Absolute paths, `..` and paths outside of the
  working directory are not allowed. For `url`, the application has to pass
  a loader that supports URLs, e.g. `HttpResourceLoader`, as constructor
  argument.
* Allowed file types of `file`: by default `csv`, `tsv` and `txt`. The
  application can pass other types as constructor argument. Executable files
  are never allowed.
* For an `encoding` other than `UTF-8` and `ASCII`: the PHP extension
  mbstring.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `file` | string | | yes, unless `url` | Location of the file, passed to the resource loader. With the default loader a path relative to the working directory. Must not be empty. |
| `url` | string | | yes, unless `file` | URL of the file. Needs a resource loader that supports URLs. Must not be empty. |
| `fields` | list of strings or comma-separated string | | no | Field names, in the order of the columns. Names must not be empty and must be unique. Without `fields`, the first row holds the field names. |
| `header` | bool | `true` without `fields`, `false` with `fields` | no | Whether the first row holds field names. With `fields` and `header: true`, `fields` name the columns and the first row is skipped. Without `fields` and with `header: false`, the fields are the column numbers, starting at 0. |
| `delimiter` | string | `,` | no | Exactly one character (byte). |
| `enclosure` | string | `"` | no | Exactly one character (byte). |
| `escape` | string | `\` | no | One character (byte), or `''` for none. |
| `encoding` | string | `UTF-8` | no | Encoding of the file, not case-sensitive. One of `UTF-8`, `ASCII`, `ISO-8859-1` to `ISO-8859-10`, `ISO-8859-13` to `ISO-8859-16`, `Windows-1251`, `Windows-1252`, `Windows-1254`, `CP850`. |
| `strict` | bool | `false` | no | A row with a wrong number of values ends the task with a `ParseException` instead of being skipped. |
| `recordNumberField` | string | | no | Adds the number of the record (1 for the first row after the header) as this field, e.g. as source ID for the ID map. Must not be empty. |

Exactly one of `file` and `url` must be given. An invalid configuration
throws an `InvalidConfigurationException` (code 1451659793) when the task is
created. This includes an encoding that needs mbstring if the extension is
missing.

## Messages and errors

| Code | Type | When |
|---|---|---|
| 1795200501 | error message | A row has a wrong number of values. The row is skipped. |
| 1795200501 | `ParseException` | The same, with `strict: true`. The task ends. |
| 1795200504 | warning message | The header row has duplicate column names. Only the last column of each name is used. |
| 1795200801 | `InvalidConfigurationException` | `file` has a type that is not allowed. Thrown when the records are read. |
| 1795200201 | `MissingResourceException` | The file does not exist or cannot be read, or the default loader got a `url`. Thrown when the records are read. |
| 1795200101 | `MissingResourceException` | The path is not allowed, e.g. absolute or outside of the working directory (default loader). |
| 1795200502 | `UnexpectedValueException` | The stored cursor is not valid or the file cannot be read from its position. |

## Simple example

Reads a file with field names in the first row:

```yaml
source:
  class: CPSIT\ImportExportCore\File\DataSourceCSV
  config:
    file: var/import/products.csv
```

## Complex example

Reads a semicolon-separated file in Windows-1252 from a spreadsheet
application. The first row holds column titles that are not used as field
names; `fields` names the columns instead. Rows with a wrong number of values
end the task. `sku` is the source ID for the ID map. The record number is
added as field `line`, e.g. to find the row in the file later:

```yaml
import:
  tasks:
    products:
      label: Products from the ERP export
      idMap:
        namespace: products
        sourceIdField: sku
      source:
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/products.csv
          fields: sku, title, price, available_from
          header: true
          delimiter: ';'
          enclosure: '"'
          escape: ''
          encoding: Windows-1252
          strict: true
          recordNumberField: line
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\StringToTimePreProcessor
          config:
            fields: available_from
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: products
          key: [sku]
```

The record number depends on the position of the row in the file. Use it as
source ID only if rows are not inserted or removed between runs. Skipped
rows with a wrong number of values are counted as well.

See the options in the generated
[reference](../../Components.md#datasourcecsv).
