# DataTargetCSV

`CPSIT\ImportExportCore\File\DataTargetCSV`

Identifier: `target.csv@1`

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
record that are not columns are not written. Without `fields`, a field that
only later records have is therefore dropped, without a message. Give
`fields` if the records do not all have the same fields. Values are written
as follows:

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

<!-- generated:options target.csv@1 -->

- `file` (string, required): Path of the file, resolved by the path resolver of the application; by default relative to the working directory. Missing directories are created. Must not be empty.
- `fields` (list of strings or string): Fields to write, in this order: a list of strings or a comma-separated string. Names must not be empty and must be unique. Without `fields`, the fields of the first record.
- `header` (boolean, default `true`): Writes the field names in the first row.
- `delimiter` (string, default `','`): Separator of the values: exactly one byte, i.e. one ASCII character.
- `enclosure` (string, default `'"'`): Quote character: exactly one byte, i.e. one ASCII character.
- `escape` (string, default `\`): Escape character: one byte, i.e. one ASCII character, or `''` for none.
- `bom` (boolean, default `false`): Starts the file with a UTF-8 byte order mark, e.g. for spreadsheet applications.

<!-- /generated:options -->

`header` and `bom` must be booleans; `1` or `'true'` are not accepted. An
invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

Errors while records are written:

| Exception | Code | When |
|---|---|---|
| `InvalidConfigurationException` | 1795200801 | `file` has a type that is not allowed. |
| `PersistenceException` | 1795200702 | The path is not allowed by the path resolver, or the directory or the file cannot be created or written. |
| `UnexpectedValueException` | 1795200701 | The record is not an array, e.g. a converter returned an object. |
| `PersistenceException` | 1795200704 | A value cannot be encoded as JSON, e.g. a string that is not valid UTF-8 inside an array. The `JsonException` is the previous exception. Up to version 0.8.2, the `JsonException` was thrown unwrapped. |

## Simple example

Writes the fields of the records into `var/export/contacts.csv`, with a
header row:

```yaml
target:
  component: target.csv@1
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
        component: source.database@1
        config:
          table: tx_news
          fields: [uid, title, datetime, hidden]
          where:
            hidden: 0
          orderBy:
            datetime: DESC
      preProcessors:
        10:
          component: processor.relation-list@1
          config:
            table: tx_news_category_mm
            targetField: categories
        20:
          component: processor.evaluate-expressions@1
          config:
            fields:
              date: "date('Y-m-d', record['datetime'])"
        30:
          component: processor.implode-array@1
          config:
            fields:
              categories:
                wrap: '|'
      target:
        component: target.csv@1
        config:
          file: var/export/news.csv
          fields: [uid, title, date, categories]
          delimiter: ';'
          bom: true
```

See also the generated
[reference](../../Components.md#datatargetcsv).
