# RelationListPreProcessor

`CPSIT\ImportExportCore\Dbal\RelationListPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Sets the IDs related to a record, read from a relation (MM) table, e.g. the
categories of an event.

For each record, the pre-processor runs one query:

```sql
SELECT <foreignField> FROM <table>
WHERE <localField> = <ID of the record> [AND <where conditions>]
ORDER BY <sortField>, <foreignField>
```

The ID of the record is taken from `idField`. An ID of digits only is passed
as integer, other IDs as string. The related IDs are strings. They are written
to `targetField` as a list, or, with `separator`, as a string joined with
`separator`. A record without ID (missing field, `null`, `''` or a value that
is not scalar) gets an empty list, or `''` with `separator`. An existing value
in `targetField` is replaced.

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

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `table` | string | | yes | Relation table, optionally `schema.table`. |
| `targetField` | string | | yes | Field that receives the IDs. |
| `connection` | string | `default` | no | Name of the connection in the connection provider. Must not be empty. |
| `idField` | string | `uid` | no | Field of the record holding its ID. |
| `localField` | string | `uid_local` | no | Column of the relation table referring to the record. |
| `foreignField` | string | `uid_foreign` | no | Column of the relation table with the related ID. |
| `sortField` | string | `sorting` | no | Column for the order of the IDs; `''` for none. The IDs are also sorted by `foreignField`. |
| `where` | map of column => value | | no | Further conditions, combined with AND: a scalar means `=`, `null` means `IS NULL`, a non-empty list of integers or strings means `IN (...)`. A condition on `localField` is ignored and reported as warning 1794700031, see below. |
| `separator` | string | | no | If set, the IDs are joined to a string. Must not be empty. Without it, the field receives a list. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

Table and column names must consist of letters, digits and `_`, and must not
start with a digit. They are quoted in the query. An invalid configuration
throws an `InvalidConfigurationException` (code 1451659793) when the task is
created.

## Messages and errors

| Code | Type | When |
|---|---|---|
| 1794700031 | warning message | `where` has a condition on `localField`. The condition is ignored, since `localField` is compared with the ID of the record. Reported once per configuration, when the first record is processed. |
| 1451659793 | `InvalidConfigurationException` | The configuration is not valid. Thrown when the task is created. |

To restrict the rows by the record, use `idField` and `localField`. To
filter by another column, add a condition on that column to `where`. The
configuration stays valid, so existing tasks keep working.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Dbal\RelationListPreProcessor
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
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: tx_events
          cursorField: uid
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Dbal\RelationListPreProcessor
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
          class: CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor
          config:
            field: categories
            namespace: categories
            separator: ','
            onMissing: empty
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: tx_events
```

```php
// after RelationListPreProcessor
['uid' => 12, 'title' => 'Concert', 'categories' => '4,6']
```

See the options in the generated
[reference](../../Components.md#relationlistpreprocessor).
