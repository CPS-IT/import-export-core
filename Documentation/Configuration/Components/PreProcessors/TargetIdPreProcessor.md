# TargetIdPreProcessor

`CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Sets the target ID of a record that was written in an earlier run, so the
target updates that record instead of inserting it again (upsert by ID map).

The pre-processor reads the source ID from `sourceIdField` and looks it up in
the ID map under `namespace`:

* If there is a mapping, its target ID is written to `targetIdField`. Target
  IDs are strings.
* If there is no mapping, or the record has no source ID (missing field,
  `null`, `''` or a value that is not scalar), `targetIdField` is removed
  from the record. A source ID therefore never reaches the target ID column,
  and the target inserts the record.

The source ID is read before `targetIdField` is changed, so both may be the
same field. In that case a new record loses the field. The ID map still gets
the source ID, because the processor takes it from the record as read from
the source.

## When to use

* A task runs repeatedly and should update the records it wrote before,
  while the target table has no columns for the source ID.
* Together with `UnchangedRecordFilter` for an incremental import, see
  [Incremental mode](../../../Developer/State.md#incremental-mode).

## Requirements

* The constructor needs an `IdMapInterface`. The default instantiator
  (`new $className()`) cannot create the pre-processor; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* The task needs the option `idMap` with the same `namespace` and
  `sourceIdField`, and a target that reports target IDs
  (`IdentifyingTargetInterface`), e.g. `DataTargetDBAL`. Without `idMap`,
  no mappings are stored and every record is written. With `idMap` and a
  target that does not implement `IdentifyingTargetInterface`, the task
  fails with an `InvalidConfigurationException` (code 1794600031). See
  [ID map](../../../Developer/State.md#id-map).
* A record without a source ID is passed on, but with `idMap` the task
  fails after writing it (`UnexpectedValueException`, code 1794600032).
* The target must update by `targetIdField`, e.g. `DataTargetDBAL` with
  `key: [<targetIdField>]` and `idField: <targetIdField>`.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `namespace` | string | | yes | Namespace of the records in the ID map, as in the `idMap` settings of the task. Must not be empty. |
| `sourceIdField` | string | | yes | Field holding the source ID. Must not be empty. |
| `targetIdField` | string | value of `sourceIdField` | no | Field for the target ID. Must not be empty if given. If it differs from `sourceIdField`, set the same `targetIdField` in the `idMap` settings of the task, so the field is left out of the checksum. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

Source and target use the same ID field `uid`:

```yaml
import:
  tasks:
    pages:
      idMap:
        namespace: pages
        sourceIdField: uid
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: pages
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor
          config:
            namespace: pages
            sourceIdField: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: pages
          key: [uid]
          idField: uid
```

In the first run, `uid` is removed from every record and the rows are
inserted with new IDs. The ID map stores source `uid` => new `uid`. In the
next run, the record with the source `uid` 7 gets the new `uid`, e.g. `'215'`,
and updates that row.

## Complex example

Records of a CSV file are identified by `email` and written to a table with
the primary key `uid`. The pre-processor writes the target ID to `uid`;
`targetIdField` is also set in `idMap` and in `UnchangedRecordFilter`, so
`uid` is left out of the checksum:

```yaml
import:
  tasks:
    contacts:
      idMap:
        namespace: contacts
        sourceIdField: email
        targetIdField: uid
      source:
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor
          config:
            namespace: contacts
            sourceIdField: email
            targetIdField: uid
        20:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              pid: 12
      filters:
        10:
          class: CPSIT\ImportExportCore\State\Component\UnchangedRecordFilter
          config:
            namespace: contacts
            sourceIdField: email
            targetIdField: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: contacts
          key: [uid]
          idField: uid
```

A record before and after the pre-processor, with a mapping
`anna@example.org` => `42` from an earlier run:

```php
// before
['email' => 'anna@example.org', 'name' => 'Anna']
// after
['email' => 'anna@example.org', 'name' => 'Anna', 'uid' => '42']
```

A record without mapping keeps its fields; a field `uid` from the file would
be removed.

See the options in the generated
[reference](../../Components.md#targetidpreprocessor).
