# DataTargetDBAL

`CPSIT\ImportExportCore\Dbal\DataTargetDBAL`

Role: data target (key `target` in the task)

Writes records into a database table via Doctrine DBAL.

Records must be arrays of column => scalar or `null`. Converters that return
objects cannot be combined with this target.

Without `key`, every record is inserted. With `key`, the target looks for a
row with the same values in the key fields. If there is one, the row is
updated with the values of the record; otherwise the record is inserted. A
record that has none of the key fields is inserted, e.g. a new record after
`TargetIdPreProcessor`. A record that has only some of the key fields throws
an exception. A key value `null` matches rows where the column is `NULL`.

Each batch is written in one transaction per connection. The transaction is
committed after the batch (`flushBatch()`) and at the end of the task
(`persistAll()`). If the task fails, the transaction of the current batch is
rolled back. With a checkpoint store, a resumed run continues after the last
committed batch.

The target reports the value of `idField` as target ID for the ID map: from
the record, from the existing row on update, or the generated ID after an
insert. So the target can be used with the task option `idMap`.

## When to use

* Records are imported into a database table without an application layer,
  e.g. from a legacy database or a CSV file.
* A task runs repeatedly and should update existing rows instead of
  inserting them again (`key`, or the ID map with `TargetIdPreProcessor`).
* Source and target are different databases: the source and the target name
  their connection separately.

## Requirements

* The package `doctrine/dbal` (^4.3). It is an optional dependency of the
  core.
* The constructor needs a `ConnectionProviderInterface`, e.g. a
  `ConnectionRegistry` with the connections of the application. The default
  instantiator (`new $className()`) cannot create the target; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* The table must exist. The target does not create tables or columns.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `table` | string | | yes | Table name, optionally `schema.table`. Letters, digits and `_`, not starting with a digit. |
| `connection` | string | `default` | no | Name of the connection in the connection provider. Must not be empty. |
| `key` | list of strings | `[]` | no | Columns that identify an existing row, e.g. `[import_source, import_id]`. Without `key`, all records are inserted. A comma-separated string is not accepted. |
| `idField` | string | `id` | no | Primary key column. Its value is reported as target ID. Set it to `''` for tables without such a column; the target reports no IDs then. |

Column names (`key`, `idField` and the fields of the records) must consist
of letters, digits and `_` and must not start with a digit. An invalid
configuration throws an `InvalidConfigurationException` (code 1451659793)
when the task is created.

Errors while records are written:

| Exception | Code | When |
|---|---|---|
| `MissingResourceException` | 1794700001 | The connection provider (`ConnectionRegistry`) has no connection with the name of `connection`. |
| `UnexpectedValueException` | 1794700021 | The record is not an array, e.g. a converter returned an object. |
| `UnexpectedValueException` | 1794700023 | A field name of the record is not a valid column name. |
| `UnexpectedValueException` | 1794700025 | The record has some, but not all, of the key fields. |
| `UnexpectedValueException` | 1794700026 | The record is empty. |
| `UnexpectedValueException` | 1794700027 | A value is not a scalar or `null`, e.g. a list. |
| `LogicException` | 1794700028 | The task has `idMap`, but the target got no ID for a record, e.g. with `idField: ''`. |

Errors of the database, e.g. a missing column, are passed on as exceptions
of Doctrine DBAL.

## Simple example

Inserts all records into the table `contacts` of the connection `default`:

```yaml
target:
  class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
  config:
    table: contacts
```

## Complex example

Copies pages from a legacy database into another database and updates them
in later runs. The source and the target use different connections. The
legacy ID is kept in the columns `import_source` and `import_id`, which form
the key; `SetValuesPreProcessor` sets `import_source`, and
`ValueRulesPreProcessor` renames `uid` to `import_id`. The target table has
the generated primary key `uid`, which is reported as target ID for the ID
map:

```yaml
import:
  tasks:
    pages:
      label: Pages from the legacy database
      idMap:
        namespace: pages
        sourceIdField: uid
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: pages
          fields: [uid, title, hidden]
          cursorField: uid
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              import_source: legacy
        20:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: rename
                field: import_id
                from: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          connection: default
          table: app.pages
          key: [import_source, import_id]
          idField: uid
```

See the options in the generated
[reference](../../Components.md#datatargetdbal).
