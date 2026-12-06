# RelationListPreProcessor

`CPSIT\ImportExportCore\Dbal\RelationListPreProcessor`

Identifier: `processor.relation-list@1`

Role: pre-processor (key `preProcessors` in the task)

Sets the IDs related to a record, read from a relation (MM) table, e.g. the
categories of an event.

For each record, the pre-processor runs one query:

```sql
SELECT <foreignField> FROM <table>
WHERE <localField> = <ID of the record> [AND <where conditions>]
ORDER BY <sortField>, <foreignField>
```

The ID of the record is taken from `idField`. The ID and the values of
`where` are passed with the type of their column. The pre-processor reads the
column types of `table` once from the database schema (per pre-processor
instance):

* Integer column: a string of digits only, without leading zeros and within
  the PHP integer range is passed as integer. Other strings, such as `'007'`
  or `'-5'`, are passed as string; the database converts them or reports an
  error.
* String, text, enum, binary or blob column: an integer is passed as
  string. So the ID `42`
  matches `'42'` only, not `'042'`, also on MySQL and MariaDB, and an index on
  the column can be used.
* Columns of other types, or if the schema cannot be read: an ID of digits
  only, without leading zeros and within the PHP integer range, is passed as
  integer, other IDs as string; values of `where` are passed as they are.

The schema cannot be read, for example, without the privileges to read it,
for a table with a column the schema manager does not know (e.g. with SQLite
a column declared without type), and for a table given as `schema.table` on
MySQL, MariaDB and SQLite (the type binding applies to PostgreSQL only
there). Then the pre-processor reports notice 1794700044 once per connection
and table, and uses the rule for columns of unknown type for all columns.

The related IDs are strings. They
are written to `targetField` as a list, or, with `separator`, as a string
joined with `separator`. A record without ID (missing field, `null`, `''` or
a value that is not scalar) gets an empty list, or `''` with `separator`. An
existing value in `targetField` is replaced.

The IDs are source IDs. Combine with `ResolveReferencePreProcessor` to map
them to the target IDs.

## When to use

* The source stores relations in a separate table, and the target expects
  the related IDs in a field of the record, as list or comma-separated
  string.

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

<!-- generated:options processor.relation-list@1 -->

- `table` (string, required): Relation table, optionally `schema.table`. Letters, digits and `_`, not starting with a digit.
- `targetField` (string, required): Field that receives the IDs. Letters, digits and `_`, not starting with a digit.
- `connection` (string, default `default`, not empty): Name of the database connection in the connection provider of the application.
- `idField` (string, default `uid`): Field of the record holding its ID. The ID is passed with the type of `localField`, read once from the database schema: for an integer column, an ID of digits only, without leading zeros and within the PHP integer range, as integer, other IDs (e.g. `'007'` or `'-5'`) as string; for a string, text, enum, binary or blob column as string. For columns of other types, or if the schema cannot be read (e.g. for `schema.table` on MySQL, MariaDB or SQLite), an ID of digits only, without leading zeros and within the PHP integer range, is passed as integer, other IDs as string. Letters, digits and `_`, not starting with a digit.
- `localField` (string, default `uid_local`): Column of the relation table referring to the record. Letters, digits and `_`, not starting with a digit.
- `foreignField` (string, default `uid_foreign`): Column of the relation table with the related ID. Letters, digits and `_`, not starting with a digit.
- `sortField` (string, default `sorting`): Column for the order of the IDs; `''` for none. The IDs are also sorted by `foreignField`. Letters, digits and `_`, not starting with a digit.
- `where` (map): Further conditions on the relation table, combined with AND: a scalar value means `=`, `null` means `IS NULL`, a non-empty list of integers or strings means `IN (...)`. Strings and integers, also in lists, are passed with the type of the column: for an integer column, a string of digits only, without leading zeros and within the PHP integer range, as integer; for a string, text, enum, binary or blob column, an integer as string; otherwise as they are. A condition on `localField` (in any letter case) is not allowed, since `localField` is compared with the ID of the record.
- `separator` (string, not empty): If set, the IDs are joined to a string; otherwise the field receives a list.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

Table and column names are quoted in the query. An invalid configuration
throws an `InvalidConfigurationException` (code 1451659793) when the task is
created.

## Messages and errors

| Code | Type | When |
|---|---|---|
| 1451659793 | `InvalidConfigurationException` | The configuration is not valid, e.g. `where` has a condition on `localField`. Thrown when the task is created. |
| 1794700044 | Notice | The types of the columns of `table` cannot be read, or the table has no integer or string columns. Values are passed by the rule for columns of unknown type. Reported once per connection and table. |

To restrict the rows by the record, use `idField` and `localField`. To
filter by another column, add a condition on that column to `where`. Before
version 0.8.0 a condition on `localField` was ignored and, since 0.7.2,
reported as warning 1794700031.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.relation-list@1
    config:
      table: tx_events_speaker_mm
      targetField: speakers
```

With the rows `(uid_local 7, uid_foreign 3, sorting 2)` and
`(uid_local 7, uid_foreign 5, sorting 1)`:

```php
// before
['uid' => 7, 'title' => 'Workshop']
// after
['uid' => 7, 'title' => 'Workshop', 'speakers' => ['5', '3']]
```

## Complex example

The categories of an event are stored in a shared relation table. In this
table, `uid_local` holds the category and `uid_foreign` the record, and the
columns `tablenames` and `fieldname` tell which table and field a row belongs
to. The IDs are written as a comma-separated string and mapped to target IDs:

```yaml
import:
  tasks:
    events:
      source:
        component: source.database@1
        config:
          connection: legacy
          table: tx_events
          cursorField: uid
      preProcessors:
        10:
          component: processor.relation-list@1
          config:
            connection: legacy
            table: sys_category_record_mm
            targetField: categories
            idField: uid
            localField: uid_foreign
            foreignField: uid_local
            sortField: sorting_foreign
            where:
              tablenames: tx_events
              fieldname: [categories, category]
            separator: ','
        20:
          component: processor.resolve-reference@1
          config:
            field: categories
            namespace: categories
            separator: ','
            onMissing: empty
      target:
        component: target.database@1
        config:
          table: tx_events
```

```php
// after RelationListPreProcessor
['uid' => 12, 'title' => 'Concert', 'categories' => '4,6']
```

See also the generated
[reference](../../Components.md#relationlistpreprocessor).
