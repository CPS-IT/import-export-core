# LookupPreProcessor

`CPSIT\ImportExportCore\Dbal\LookupPreProcessor`

Identifier: `processor.lookup@1`

Role: pre-processor (key `preProcessors` in the task)

Looks up rows of a table for each record and copies selected columns into
the record, e.g. the metadata of a file, the ID of a parent record or a list
of related rows.

For each record, the pre-processor runs one query:

```sql
SELECT <columns> FROM <table>
WHERE <column> <op> <prefix + value of the field of the record> [AND ...]   -- match
  [AND <column> = <constant> ...]                                           -- values
  [AND <filter>]                                                            -- filter
[ORDER BY <order of keepOrder>, <orderBy>]
LIMIT 1                                                                     -- without multiple
```

Without `multiple`, each column of the first row is written to its field:
`prefix` + column name for a column given by name, `field` for a column given
as `{column, field}`. The values are set as returned by the database driver.
Existing values in these fields are replaced; other fields are not changed.
Without `prefix`, a column with the name of a field of the record replaces
its value: for example, the column `uid` of the looked up row would replace
the source ID of the record. Use a prefix, write the column to another field
(`{column: uid, field: parent}`), or leave such columns out of `columns`.

With `multiple: {field: <field>}`, all matching rows (at most `limit`) are
written as a list into this field. Each row is a map with the fields of
`columns` as keys, e.g. `[{title: 'News', id: 7}, ...]`.

## Conditions

`match`, `values` and `filter` are combined with AND.

* `match` compares columns with values of the record. An entry given as
  string (`file: uid`) means `column = value of the field`. An entry given as
  map has the keys `field` (required), `prefix` (put in front of the value),
  `op` (default `=`) and `keepOrder`. The operators are `=`, `<>`, `<`, `<=`,
  `>`, `>=`, `like`, `notLike`, `in` and `notIn`.
* With `in` and `notIn`, the field may hold an array of integers and strings,
  or a single value. `null` and `''` items are left out; the prefix is put in
  front of each item. With `keepOrder: true` (only with `in`, in one entry at
  most), the rows are sorted by the position of their value in the array,
  before `orderBy`; without `multiple`, the row of the first value that has a
  row is used.
* `values` are equality conditions on constants (`deleted: 0`).
* `filter` holds further conditions on constants in the form of
  [`filter` of the database source](../Sources/DataSourceDBAL.md#filter):
  comparisons (including `like`, `notLike`, `in`, `notIn`), NULL checks
  (`isNull`, `isNotNull`), the groups `all` (AND), `any` (OR) and `not`, and
  dates relative to the current time, e.g. `{date: P0D}` for now as Unix
  timestamp. The current time is taken once per record, in the time zone
  `timezone`. Values of the record cannot be used in `filter`; use `match`.

With `like` and `notLike`, the value is a pattern with the wildcards `%` and
`_`. The escape character is the default of the database (a backslash on
MySQL, MariaDB and PostgreSQL, none on SQLite), and whether the comparison is
case-sensitive depends on the database and the collation.

Each value of `match`, `values` and `filter` is passed as a parameter, with
the type of its column. The pre-processor reads the column types of `table`
once from the database schema (per pre-processor instance):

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

The same applies to each item of a list (`in`, `notIn`) and to the values of
`keepOrder`. Values within `exists` and `notExists` of `filter` refer to
another table and are passed as they are.

The schema cannot be read, for example, without the privileges to read it,
for a table with a column the schema manager does not know (e.g. with SQLite
a column declared without type), and for a table given as `schema.table` on
MySQL, MariaDB and SQLite (the type binding applies to PostgreSQL only
there). Then the pre-processor reports notice 1794700043 once per connection
and table, and uses the rule for columns of unknown type for all columns.

There are no implicit restrictions: rows that are marked as deleted or hidden,
or that are not yet or no longer visible by their start and end time, are
found like other rows. State such restrictions in `values` and `filter`, see
the example [Parent of a translation](#parent-of-a-translation). Booleans in `values` are passed as
boolean parameters and are meant for boolean columns only; use `0` and `1`
for integer flags.

Without `multiple` and without `orderBy` or `keepOrder`, the conditions should
match at most one row; otherwise the database decides which row is used.

## Missing values and rows

No query is run if a `match` field of the record is missing, `null` or `''`,
or holds an array or another non-scalar value (with `in` and `notIn`: an
empty array, an array with only `null` and `''` items, or an array with an
item that is not an integer or string). Then, and if no row is found:

* `onMissing: keep` (the default) keeps the record unchanged,
* `onMissing: remove` removes the fields of `columns` (with `multiple`: its
  field) from the record,
* `onMissing: fail` throws an exception and the task fails.

## Not supported yet

This is the second version of the lookup pre-processor
([#139](https://github.com/CPS-IT/import-export-core/issues/139)). Not
supported yet: joins, `groupBy`, SQL expressions in `columns` or `orderBy`,
lookups for child records (e.g. for each item of a list field), field names
derived from a TCA configuration, and values of the record in `filter` (so
conditions on values of the record can only be combined with AND).

## When to use

* The target expects values in the record that the source stores in another
  table with a reference to the record, e.g. the title and alternative text
  of a file in a metadata table.
* A translated record needs the ID of its parent in the default language,
  found by a reference such as an import ID.
* A field of the record holds a list of IDs, and the target expects the
  related rows (or some of their columns) in the order of the list.

## Requirements

* The package `doctrine/dbal` (^4.3).
* The constructor needs a `ConnectionProviderInterface`, e.g.
  `Dbal\ConnectionRegistry`. The default instantiator (`new $className()`)
  cannot create the pre-processor; use a `ContainerInstantiator` with a
  container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
  An optional second argument is a clock (`\Closure(): \DateTimeImmutable`)
  for the relative dates of `filter`; by default the system clock is used.
* A connection with the name given in `connection`. `ConnectionRegistry`
  throws a `MissingResourceException` (code 1794700001) for an unknown name
  when the first record is processed.

## Options

<!-- generated:options processor.lookup@1 -->

- `table` (string, required): Table to read, optionally `schema.table`. Letters, digits and `_`, not starting with a digit.
- `connection` (string, default `default`, not empty): Name of the database connection in the connection provider of the application.
- `match` (map, required, not empty): Column => field of the record, a map, not a list: conditions on values of the record, combined with AND; a column must not occur twice (in any letter case). Given as string, the column must equal the value of the field. Given as map `{field, prefix, op, keepOrder}`, `prefix` is put in front of the value and `op` selects the comparison; with `in` and `notIn` the field may hold an array. The value is passed with the type of the column, read once from the database schema: for an integer column, a string of digits only, without leading zeros and within the PHP integer range (e.g. `'42'`, not `'007'` or `'-5'`), is passed as integer, other strings as string; for a string, text, enum, binary or blob column, an integer is passed as string. For columns of other types, or if the schema cannot be read (e.g. for `schema.table` on MySQL, MariaDB or SQLite), such a string of digits is passed as integer, other values as they are. If a field is missing, `null` or `''`, or holds an array or another non-scalar value (except for `in` and `notIn`), no row is looked up (see `onMissing`). Column names: letters, digits and `_`, not starting with a digit.
  - map with `field`: Condition on the value of a field of the record.
    - `field` (string, required, not empty): Field of the record.
    - `prefix` (string, default `''`): Put in front of the value of the field (of each item for `in` and `notIn`), e.g. `news_` to find `news_42` for the value `42`.
    - `op` (string, default `'='`): Comparison of the column with the value. With `in` and `notIn`, the field may hold an array of integers and strings (`null` and `''` items are left out) or a single value; an empty array counts as empty field. With `like` and `notLike`, the value is a pattern with the wildcards `%` and `_`. Values: `'='`, `'<>'`, `'<'`, `'<='`, `'>'`, `'>='`, `like`, `notLike`, `in`, `notIn`.
    - `keepOrder` (boolean, default `false`): Only with `op: in`, and in one entry at most: sorts the rows by the position of their value in the array of the record, before `orderBy`. Without `multiple`, the row of the first value that has a row is used.
- `values` (map): Column => constant, a map, not a list: further conditions, the column must equal the value (string, number or boolean); combined with `match` and `filter` by AND. Strings and integers are passed with the type of the column as in `match`; for columns of other types, or if the schema cannot be read, values are passed as they are. Booleans are passed as boolean parameters and are meant for boolean columns only; use `0` and `1` for integer flags such as `deleted`. A column must not be in both `match` and `values` (in any letter case). Column names: letters, digits and `_`, not starting with a digit.
- `filter` (map): Further conditions on constants, combined with `match` and `values` by AND, in the form of `filter` of `source.database@1`: comparisons (`=`, `<>`, `<`, `<=`, `>`, `>=`, `like`, `notLike`, `in`, `notIn`), NULL checks, `all`/`any`/`not` groups (AND, OR, NOT), dates relative to the current time (e.g. `{date: P0D}` for now) and `exists`/`notExists` on a related table. Values on columns of `table` are passed with the type of the column as in `values`; values within `exists` and `notExists` are passed as they are. Conditions may be nested at most 8 levels deep. Values of the record cannot be used here; use `match`.
  - map with `all`: All conditions of the non-empty list apply (AND).
    - `all` (list of maps, required, not empty): Conditions that must all apply.
  - map with `any`: One of the conditions of the non-empty list applies (OR).
    - `any` (list of maps, required, not empty): Conditions of which at least one must apply.
  - map with `not`: The condition does not apply.
    - `not` (map, required): One condition of `filter`: a group (`all`, `any`, `not`), a comparison, a NULL check, or `exists`/`notExists` on a related table.
  - map with `field`, `op` and `value`: Compares a column with a value. For `in` and `notIn`, `value` is a non-empty list of integers or strings; for `like` and `notLike` a string; otherwise a number, string, boolean or relative date.
    - `field` (string, required): Column name: letters, digits and `_`, not starting with a digit.
    - `op` (string, required): Comparison operator. `in` and `notIn` need a list as `value`, `like` and `notLike` a string (a pattern with the wildcards `%` and `_`; the escape character is the default of the database: a backslash on MySQL, MariaDB and PostgreSQL, none on SQLite). Values: `'='`, `'<>'`, `'<'`, `'<='`, `'>'`, `'>='`, `like`, `notLike`, `in`, `notIn`.
    - `value` (string, number or boolean, list of integers or strings, or map, required): Value to compare with: a number, string or boolean, a relative date, for `in` and `notIn` a non-empty list of integers or strings, for `like` and `notLike` a string. Passed as parameter.
      - map with `date`: A date relative to the start of the read, in the time zone `timezone`, e.g. `{date: -P2Y, from: today}` for today two years ago.
        - `date` (string, required): ISO 8601 duration with an optional sign, e.g. `-P2Y`, `-P1D` or `PT12H`. Without sign, it is added.
        - `from` (string, default `now`): `now`, or `today` at 00:00. Values: `now`, `today`.
        - `format` (string, default `timestamp`): Unix timestamp, `Y-m-d` or `Y-m-d H:i:s`. Values: `timestamp`, `date`, `datetime`.
  - map with `field` and `op`: The column is NULL (`isNull`) or not (`isNotNull`).
    - `field` (string, required): Column name: letters, digits and `_`, not starting with a digit.
    - `op` (string, required): `isNull` or `isNotNull`; no `value`. Values: `isNull`, `isNotNull`.
  - map with `exists`: A row exists in a related table.
    - `exists` (map, required): Rows of a related table: `match` maps columns of that table to columns of the outer table; the optional `filter` refers to the columns of the related table.
      - `table` (string, required): Table name, optionally qualified by a schema (`schema.table`). Letters, digits and `_`, not starting with a digit.
      - `match` (map, required, not empty): Column of the related table => column of the outer table. The rows match if the values are equal. Column names: letters, digits and `_`, not starting with a digit.
      - `filter` (map): One condition of `filter`: a group (`all`, `any`, `not`), a comparison, a NULL check, or `exists`/`notExists` on a related table.
  - map with `notExists`: No row exists in a related table.
    - `notExists` (map, required): Rows of a related table: `match` maps columns of that table to columns of the outer table; the optional `filter` refers to the columns of the related table.
- `timezone` (string, not empty): Time zone of the relative dates in `filter`, an IANA name such as `Europe/Berlin`, known to PHP. Default: PHP's default time zone. The current time is taken once per record. Example: `Europe/Berlin`.
- `columns` (list of strings or maps, required, not empty): Columns to copy into the record: a column name, written to the field `prefix` + column name, or a map `{column, field}`, written to `field` (without `prefix`). A column must not occur twice (in any letter case), and a field must not occur twice. Existing values in the record are replaced; the values are set as returned by the database driver. Column names: letters, digits and `_`, not starting with a digit.
  - string: Column name: letters, digits and `_`, not starting with a digit.
  - map with `column` and `field`: Column with the field of the record that receives it.
    - `column` (string, required): Column name: letters, digits and `_`, not starting with a digit.
    - `field` (string, required, not empty): Field of the record that receives the column; `prefix` is not applied.
- `prefix` (string, default `''`): Prefix of the fields that receive the columns given by name: the field of such a column is prefix + column name. Not applied to columns given as map `{column, field}`. Note that without prefix, a column with the name of a field of the record replaces its value, e.g. `uid` replaces the source ID of the record.
- `orderBy` (map): Sort order, column => `ASC` or `DESC` (not case-sensitive), after the order of `keepOrder`. Without `multiple`, the first row in this order is used; without `orderBy`, the conditions should match at most one row then, otherwise the database decides which row is used. Column names: letters, digits and `_`, not starting with a digit.
- `multiple` (map): Writes all matching rows (in the order of `keepOrder` and `orderBy`) as a list into one field of the record, instead of copying the first row into the record. Each row is a map with the fields of `columns` as keys.
  - `field` (string, required, not empty): Field of the record that receives the list of rows. An existing value is replaced.
  - `limit` (integer, minimum 1): Maximum number of rows. Default: all matching rows.
- `onMissing` (string, default `keep`): What happens if no row is found or a field of `match` is empty: `keep` leaves the record unchanged, `remove` removes the fields of `columns` (or the field of `multiple`) from the record, `fail` throws an exception (code 1794700041 for an empty field, 1794700042 if no row is found) and the task fails. Values: `keep`, `fail`, `remove`.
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
| 1794700041 | `UnexpectedValueException` | With `onMissing: fail`: a field of `match` is missing or empty in the record, or holds a value that cannot be used (see [Missing values and rows](#missing-values-and-rows)). The task fails. |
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

## Parent of a translation

A translated news record refers to its parent by the source ID (`parent`);
the parent was imported with the import ID `news_` + source ID. The UID of
the parent in the default language is written to `l10n_parent`. Like the
default restrictions of TYPO3, the conditions exclude deleted and hidden
records and records that are not visible by their start and end time. If no
parent is found, `l10n_parent` is removed from the record:

```yaml
preProcessors:
  10:
    component: processor.lookup@1
    config:
      table: tx_news_domain_model_news
      match:
        import_id:
          field: parent
          prefix: news_
      values:
        sys_language_uid: 0
        deleted: 0
        hidden: 0
      filter:
        all:
          - { field: starttime, op: '<=', value: { date: P0D } }
          - any:
              - { field: endtime, op: '=', value: 0 }
              - { field: endtime, op: '>', value: { date: P0D } }
      columns:
        - { column: uid, field: l10n_parent }
      onMissing: remove
```

```php
// before
['id' => 'en-12', 'parent' => 12, 'title' => 'Harbour festival', 'l10n_parent' => 0]
// after, with the visible row (uid 81, import_id 'news_12', sys_language_uid 0)
['id' => 'en-12', 'parent' => 12, 'title' => 'Harbour festival', 'l10n_parent' => 81]
// after, without such a row
['id' => 'en-12', 'parent' => 12, 'title' => 'Harbour festival']
```

The query is equivalent to:

```sql
SELECT "uid" FROM "tx_news_domain_model_news"
WHERE "import_id" = :p1 AND "sys_language_uid" = :p2 AND "deleted" = :p3 AND "hidden" = :p4
  AND (("starttime" <= :now) AND ((("endtime" = :p5) OR ("endtime" > :now))))
LIMIT 1
```

## Related rows in the order of a list

A field of the record holds a list of category IDs. The categories that are
not deleted are written as a list into `categories`, in the order of the IDs
in the record; IDs without row are left out. Without any category, the field
is removed:

```yaml
preProcessors:
  10:
    component: processor.lookup@1
    config:
      table: sys_category
      match:
        uid:
          field: categoryIds
          op: in
          keepOrder: true
      values:
        deleted: 0
      columns:
        - { column: uid, field: id }
        - title
      multiple:
        field: categories
      onMissing: remove
```

```php
// before
['uid' => 5, 'categoryIds' => ['12', '3', '99']]
// after
['uid' => 5, 'categoryIds' => ['12', '3', '99'], 'categories' => [
    ['id' => 12, 'title' => 'Music'],
    ['id' => 3, 'title' => 'Theatre'],
]]
```

The order is set by `ORDER BY CASE "uid" WHEN :v1 THEN 0 WHEN :v2 THEN 1
... END`, with the values passed as parameters, so it does not depend on
functions of a particular database.

See also the generated
[reference](../../Components.md#lookuppreprocessor).
