# LookupPreProcessor

`CPSIT\ImportExportCore\Dbal\LookupPreProcessor`

Identifier: `processor.lookup@1`

Role: pre-processor (key `preProcessors` in the task)

Looks up one row of a table for each record and copies selected columns into
the record, e.g. the metadata of a file.

For each record, the pre-processor runs one query:

```sql
SELECT <columns> FROM <table>
WHERE <column> = <value of the field of the record> [AND ...]   -- match
  [AND <column> = <constant> ...]                               -- values
[ORDER BY <orderBy>]
LIMIT 1
```

Each column of the row is written to the field `prefix` + column name, as
returned by the database driver. Existing values in these fields are
replaced; other fields are not changed. Without `prefix`, a column with the
name of a field of the record replaces its value: for example, the column
`uid` of the looked up row would replace the source ID of the record. Use a
prefix, or leave such columns out of `columns`.

Each value of `match` and `values` is passed with the type of its column.
The pre-processor reads the column types of `table` once from the database
schema (per pre-processor instance):

* Integer column: a string of digits only, without leading zeros and within
  the PHP integer range (e.g. `'42'`) is passed as integer. Other strings
  (e.g. `'007'`, `'-5'`, `' 42'` or `'99999999999999999999'`) are passed as
  string; the database converts them or reports an error.
* String, text, enum, binary or blob column: an integer is passed as
  string. So `42` matches
  `'42'` only, not `'042'` or `' 42'`, also on MySQL and MariaDB, which
  compare a string column with an integer numerically, and an index on the
  column can be used.
* Columns of other types (e.g. decimal or boolean), or if the schema cannot
  be read: a `match` value that is a string of digits only, without leading
  zeros and within the PHP integer range is passed as integer, other values
  as they are.

The schema cannot be read, for example, without the privileges to read it,
for a table with a column the schema manager does not know (e.g. with SQLite
a column declared without type), and for a table given as `schema.table` on
MySQL, MariaDB and SQLite (the type binding applies to PostgreSQL only
there). Then the pre-processor reports notice 1794700043 once per connection
and table, and uses the rule for columns of unknown type for all columns.

If a `match` field of the record is missing, `null` or `''`, no
query is run. A field holding an array or another non-scalar value is treated
the same way for now; this case is reserved for a later extension (e.g.
`IN`). Then, and if no row is found, the record is kept unchanged with
`onMissing: keep` (the default), and an exception is thrown with
`onMissing: fail`.

There are no implicit restrictions: rows that are marked as deleted or hidden
are found like other rows. State such restrictions in `values`, e.g.
`deleted: 0`. Booleans in `values` are passed as boolean parameters and are
meant for boolean columns only; use `0` and `1` for integer flags.

Without `orderBy`, the conditions should match at most one row; otherwise the
database decides which row is used. With `orderBy`, the first row in this
order is used.

This is a first version of the lookup pre-processor
([#139](https://github.com/CPS-IT/import-export-core/issues/139)). Only
equality conditions combined with AND are supported.

## When to use

* The target expects values in the record that the source stores in another
  table with a reference to the record, e.g. the title and alternative text
  of a file in a metadata table.

## Requirements

* The package `doctrine/dbal` (^4.3).
* The constructor needs a `ConnectionProviderInterface`, e.g.
  `Dbal\ConnectionRegistry`. The default instantiator (`new $className()`)
  cannot create the pre-processor; use a `ContainerInstantiator` with a
  container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* A connection with the name given in `connection`. `ConnectionRegistry`
  throws a `MissingResourceException` (code 1794700001) for an unknown name
  when the first record is processed.

## Options

<!-- generated:options processor.lookup@1 -->

- `table` (string, required): Table to read, optionally `schema.table`. Letters, digits and `_`, not starting with a digit.
- `connection` (string, default `default`, not empty): Name of the database connection in the connection provider of the application.
- `match` (map, required, not empty): Column => field of the record, a map, not a list: the column must equal the value of the field; several entries are combined with AND; a column must not occur twice (in any letter case). The value is passed with the type of the column, read once from the database schema: for an integer column, a string of digits only, without leading zeros and within the PHP integer range (e.g. `'42'`, not `'007'` or `'-5'`), is passed as integer, other strings as string; for a string, text, enum, binary or blob column, an integer is passed as string. For columns of other types, or if the schema cannot be read (e.g. for `schema.table` on MySQL, MariaDB or SQLite), such a string of digits is passed as integer, other values as they are. If a field is missing, `null` or `''`, no row is looked up (see `onMissing`); a field holding an array or another non-scalar value is treated the same way for now (this case is reserved for a later extension, e.g. `IN`). Column names: letters, digits and `_`, not starting with a digit.
- `values` (map): Column => constant, a map, not a list: further conditions, the column must equal the value (string, number or boolean); combined with `match` by AND. Strings and integers are passed with the type of the column as in `match`; for columns of other types, or if the schema cannot be read, values are passed as they are. Booleans are passed as boolean parameters and are meant for boolean columns only; use `0` and `1` for integer flags such as `deleted`. A column must not be in both `match` and `values` (in any letter case). Column names: letters, digits and `_`, not starting with a digit.
- `columns` (list of strings, required, not empty): Columns to copy into the record; a column must not occur twice (in any letter case). Existing values in the record are replaced; the values are set as returned by the database driver. Letters, digits and `_`, not starting with a digit.
- `prefix` (string, default `''`): Prefix of the fields that receive the columns: the field of a column is prefix + column name. Note that without prefix, a column with the name of a field of the record replaces its value, e.g. `uid` replaces the source ID of the record.
- `orderBy` (map): Sort order, column => `ASC` or `DESC` (not case-sensitive). The first row in this order is used. Without `orderBy`, the conditions should match at most one row; otherwise the database decides which row is used. Column names: letters, digits and `_`, not starting with a digit.
- `onMissing` (string, default `keep`): What happens if no row is found or a field of `match` is empty: `keep` leaves the record unchanged, `fail` throws an exception (code 1794700041 for an empty field, 1794700042 if no row is found) and the task fails. Values: `keep`, `fail`.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

Table and column names are quoted in the query; values are passed as
parameters. An invalid configuration throws an
`InvalidConfigurationException` (code 1451659793) when the task is created.

## Messages and errors

| Code | Type | When |
|---|---|---|
| 1451659793 | `InvalidConfigurationException` | The configuration is not valid, e.g. a column is in both `match` and `values`. Thrown when the task is created. |
| 1794700041 | `UnexpectedValueException` | With `onMissing: fail`: a field of `match` is missing or empty in the record. The task fails. |
| 1794700042 | `UnexpectedValueException` | With `onMissing: fail`: no row matches the record. The task fails. |
| 1794700043 | Notice | The types of the columns of `table` cannot be read, or the table has no integer or string columns. Values are passed by the rule for columns of unknown type. Reported once per connection and table. |

## Simple example

```yaml
preProcessors:
  10:
    component: processor.lookup@1
    config:
      table: sys_file_metadata
      match:
        file: uid
      values:
        sys_language_uid: 0
      columns: [title, alternative, description]
      prefix: metadata_
```

With the row `(file 7, sys_language_uid 0, title 'Harbour', alternative
'Boats in the harbour', description '')`:

```php
// before
['uid' => 7, 'name' => 'harbour.jpg']
// after
['uid' => 7, 'name' => 'harbour.jpg', 'metadata_title' => 'Harbour',
    'metadata_alternative' => 'Boats in the harbour', 'metadata_description' => '']
```

## Complex example

A person may have several addresses; the address changed last is copied into
the record. Deleted addresses are excluded explicitly, and a person without
address makes the task fail:

```yaml
preProcessors:
  10:
    component: processor.lookup@1
    config:
      connection: legacy
      table: tx_persons_address
      match:
        person: uid
      values:
        deleted: 0
      columns: [street, city]
      prefix: address_
      orderBy:
        tstamp: desc
      onMissing: fail
```

```php
// after LookupPreProcessor
['uid' => 3, 'name' => 'Jane Doe', 'address_street' => 'Main Street 1', 'address_city' => 'Springfield']
```

See also the generated
[reference](../../Components.md#lookuppreprocessor).
