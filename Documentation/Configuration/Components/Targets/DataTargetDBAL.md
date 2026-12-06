# DataTargetDBAL

`CPSIT\ImportExportCore\Dbal\DataTargetDBAL`

Identifier: `target.database@1`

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
insert. So the target can be used with the task option `idMap`. The ID is
looked up by the position of the record in the batch, not by its value:
equal records of one batch, e.g. two new records without ID, get the IDs of
their own rows.

With `mode: update-only`, the target only updates rows that exist and never
inserts. See [Mode update-only](#mode-update-only).

## When to use

* Records are imported into a database table without an application layer,
  e.g. from a legacy database or a CSV file.
* A task runs repeatedly and should update existing rows instead of
  inserting them again (`key`, or the ID map with `TargetIdPreProcessor`).
* Source and target are different databases: the source and the target name
  their connection separately.
* A second task sets fields of rows written by a first task, e.g. references
  to records that did not exist yet when the first task ran
  (`mode: update-only`).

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

<!-- generated:options target.database@1 -->

- `table` (string, required): Table to write, optionally `schema.table`. Letters, digits and `_`, not starting with a digit.
- `connection` (string, default `default`, not empty): Name of the database connection in the connection provider of the application.
- `key` (list of strings, default `[]`): Columns that identify an existing row, e.g. `[import_source, import_id]`. In mode `upsert`, all records are inserted without `key`; a record without any of the key fields is inserted, a record with only some of them fails. In mode `update-only`, `key` must be empty or `[idField]`, and empty with `targetIdField`. A comma-separated string is not accepted. Column names: letters, digits and `_`, not starting with a digit.
- `idField` (string, default `id`): Primary key column. Its value is reported as target ID for the ID map: taken from the record, from the existing row on update, or from the generated ID after an insert. `''` for tables without such a column; the target reports no IDs then. Must not be empty in mode `update-only`. Letters, digits and `_`, not starting with a digit.
- `mode` (string, default `upsert`): `upsert`: updates existing rows and inserts the other records. `update-only`: only updates existing rows, never inserts. The target ID of a record is taken from `targetIdField`, or else from `idField`; records without a target ID are skipped (notice 1794700033), and so are records whose row does not exist (warning 1794700032). The row whose `idField` holds the target ID is updated with the fields of the record except `idField` and `targetIdField`. Values: `upsert`, `update-only`.
- `targetIdField` (string, not empty): Only in mode `update-only`, without `key`: field of the record holding the target ID, e.g. set by `processor.target-id@1`. Must differ from `idField`. The field is not written.

<!-- /generated:options -->

The field names of the records must be column names as well: letters, digits
and `_`, not starting with a digit. An invalid configuration throws an
`InvalidConfigurationException` (code 1451659793) when the task is created.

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
| `LogicException` | 1794700024 | `getTargetId()` was called with a position at which the target did not write a record in the current batch, e.g. the position of a `persist()` call that returned `false`. `DataTransferProcessor` does not ask for such records; only code that calls `getTargetId()` itself can get this exception. |

Errors of the database, e.g. a missing column, are passed on as exceptions
of Doctrine DBAL.

## Mode update-only

With `mode: update-only`, the target updates existing rows and never inserts
a row:

* The target ID of a record is taken from `targetIdField` if it is set,
  otherwise from `idField`. Records without a valid target ID (missing,
  empty, `null`, `0`, a number below 1, or not a string or number) are not
  written. The target reports one notice per batch (message ID 1794700033)
  with their number and the field.
* The row whose `idField` holds the target ID is updated. Exactly one row is
  touched, so `key` must be empty or `[idField]`, and is not allowed together
  with `targetIdField`. Finding rows by other columns without a target ID is
  not supported.
* The fields of the record are written, except `idField` and
  `targetIdField`; the primary key of the row is never changed. Other
  columns keep their values. The ID of the row is reported as target ID.
* A record whose row does not exist is not written. The target reports one
  warning per batch and table (message ID 1794700032) with the target IDs of
  these records, at most 20 of them, e.g.
  `2 record(s) were not written: table "pages" has no row with "uid" = 98, 99.`
* Lookups and updates use the transaction of the batch, like the writes in
  mode `upsert`: if the task fails, the updates of the current batch are
  rolled back.

In the processor, the target skips these records before `persist()`
(`isDisabled()`). They are counted as skipped in the statistics of the result
and get no entry in the ID map. With `UnchangedRecordFilter`, they are
processed again in the next run, e.g. after the missing row was written by
another task. The check uses the record after the pre-processors, so
converters and post-processors should not change the target ID. If they do,
`persist()` looks up the row again; a record whose row then does not exist is
not written either: `persist()` returns `false`, and the record is counted
as skipped and gets no entry in the ID map as well.

`targetIdField` lets the target ID be part of the checksum of the ID map of
the task (it is left out only if it is the `targetIdField` of the `idMap`
settings), so that a record is written again when its target ID changes.

## Simple example

Inserts all records into the table `contacts` of the connection `default`:

```yaml
target:
  component: target.database@1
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
        component: source.database@1
        config:
          connection: legacy
          table: pages
          fields: [uid, title, hidden]
          cursorField: uid
      preProcessors:
        10:
          component: processor.set-values@1
          config:
            values:
              import_source: legacy
        20:
          component: processor.value-rules@1
          config:
            rules:
              - rule: rename
                field: import_id
                from: uid
      target:
        component: target.database@1
        config:
          connection: default
          table: app.pages
          key: [import_source, import_id]
          idField: uid
```

## Example with mode update-only

A second task sets the field `parent` of the pages written by the task
above. `TargetIdPreProcessor` sets the target ID from the ID map of the
first task (namespace `pages`) in `target_uid`, and
`ResolveReferencePreProcessor` resolves the legacy parent ID. Pages without
an entry in the ID map, or whose row was deleted in the meantime, are
skipped; with `UnchangedRecordFilter` and the task's own ID map, they are
processed again in the next run.

The task must run after the first task: `ResolveReferencePreProcessor` fails
by default (`onMissing: fail`) if a parent page has no entry in the ID map.

```yaml
import:
  tasks:
    page-parents:
      label: Parents of the pages
      idMap:
        namespace: page-parents
        sourceIdField: uid
      source:
        component: source.database@1
        config:
          connection: legacy
          table: pages
          fields: [uid, pid]
      filters:
        10:
          component: filter.unchanged@1
          config:
            namespace: page-parents
            sourceIdField: uid
      preProcessors:
        10:
          component: processor.target-id@1
          config:
            namespace: pages
            sourceIdField: uid
            targetIdField: target_uid
        20:
          component: processor.resolve-reference@1
          config:
            field: pid
            namespace: pages
        30:
          component: processor.value-rules@1
          config:
            rules:
              - rule: rename
                field: parent
                from: pid
              - rule: remove
                fields: [uid]
      target:
        component: target.database@1
        config:
          connection: default
          table: app.pages
          idField: uid
          mode: update-only
          targetIdField: target_uid
```

See also the generated
[reference](../../Components.md#datatargetdbal).
