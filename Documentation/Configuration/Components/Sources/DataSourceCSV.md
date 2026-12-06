# DataSourceCSV

`CPSIT\ImportExportCore\File\DataSourceCSV`

Identifier: `source.csv@1`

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
  names. With `strict`, duplicate column names end the task with a
  `ParseException` (1795200505) before the first record is read. To read
  all columns, name them with `fields` and `header: true`; the skipped
  header row is not checked.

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

<!-- generated:options source.csv@1 -->

- `file` (string): Location of the file, passed to the resource loader of the application. With the default loader, a path relative to the working directory. Must not be empty.
- `url` (string): URL of the file. Requires a resource loader that supports URLs, e.g. `HttpResourceLoader`. Must not be empty.
- `fields` (list of strings or string): Field names, in the order of the columns: a list of strings or a comma-separated string. Names must not be empty and must be unique. Without `fields`, the first row holds the field names.
- `header` (boolean): Whether the first row holds field names. Default: `true` without `fields`, `false` with `fields`. With `fields` and `header: true`, `fields` name the columns and the first row is skipped. Without `fields` and with `header: false`, the fields are the column numbers, starting at 0.
- `delimiter` (string, default `','`): Separator of the values: exactly one byte, i.e. one ASCII character.
- `enclosure` (string, default `'"'`): Quote character: exactly one byte, i.e. one ASCII character.
- `escape` (string, default `\`): Escape character: one byte, i.e. one ASCII character, or `''` for none.
- `encoding` (string, default `UTF-8`): Encoding of the file; values are converted to UTF-8. Encodings other than UTF-8 and ASCII require the PHP extension mbstring. The component also accepts these names in other letter case. Values: `UTF-8`, `ASCII`, `ISO-8859-1`, `ISO-8859-2`, `ISO-8859-3`, `ISO-8859-4`, `ISO-8859-5`, `ISO-8859-6`, `ISO-8859-7`, `ISO-8859-8`, `ISO-8859-9`, `ISO-8859-10`, `ISO-8859-13`, `ISO-8859-14`, `ISO-8859-15`, `ISO-8859-16`, `Windows-1251`, `Windows-1252`, `Windows-1254`, `CP850`.
- `strict` (boolean, default `false`): A row with a wrong number of values ends the task with a `ParseException` instead of being skipped, and duplicate column names in the header row end it instead of being reported as warning 1795200504.
- `recordNumberField` (string, not empty): Adds the number of the record (1 for the first row after the header) as this field, e.g. as source ID for the ID map. Empty rows are not counted, but rows skipped for a wrong number of values are, so the numbers can have gaps.

Exactly one of `file` and `url` is required.

<!-- /generated:options -->

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created. This includes an encoding that needs
mbstring if the extension is missing.

## Messages and errors

| Code | Type | When |
|---|---|---|
| 1795200501 | error message | A row has a wrong number of values. The row is skipped. |
| 1795200501 | `ParseException` | The same, with `strict: true`. The task ends. |
| 1795200504 | warning message | The header row has duplicate column names. Only the last column of each name is used. |
| 1795200505 | `ParseException` | The header row has duplicate column names, with `strict: true`. The task ends before the first record. |
| 1795200801 | `InvalidConfigurationException` | `file` has a type that is not allowed. Thrown when the records are read. |
| 1795200201 | `MissingResourceException` | The file does not exist or cannot be read, or the default loader got a `url`. Thrown when the records are read. |
| 1795200101 | `MissingResourceException` | The path is not allowed, e.g. absolute or outside of the working directory (default loader). |
| 1795200502 | `UnexpectedValueException` | The stored cursor is not valid or the file cannot be read from its position. |

## Simple example

Reads a file with field names in the first row:

```yaml
source:
  component: source.csv@1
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
        component: source.csv@1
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
          component: processor.string-to-time@1
          config:
            fields: available_from
      target:
        component: target.database@1
        config:
          table: products
          key: [sku]
```

The record number depends on the position of the row in the file. Use it as
source ID only if rows are not inserted or removed between runs. Empty rows
are not counted. Skipped rows with a wrong number of values are counted, so
the numbers have a gap where a row was skipped.

See also the generated
[reference](../../Components.md#datasourcecsv).
