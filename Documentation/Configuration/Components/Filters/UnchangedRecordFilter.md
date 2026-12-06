# UnchangedRecordFilter

`CPSIT\ImportExportCore\State\Component\UnchangedRecordFilter`

Identifier: `filter.unchanged@1`

Role: filter (key `filters` in the task)

Skips records that were written in an earlier run and did not change since.
This is the incremental mode: a task that runs again writes only new and
changed records.

A record is unchanged if the ID map holds a mapping for its source ID, and
the checksum of that mapping is the checksum of the current record
(`IdMapping::recordChecksum()`). The processor stores the mapping and the
checksum after a record was written, if the task has the option `idMap`.

The filter runs after the pre-processors (it implements
`ProcessedRecordFilterInterface`). The checksum therefore covers the record
after the pre-processors, so changes in values that pre-processors add, e.g.
relation lists or resolved references, are detected. The source ID is taken
from the record as read from the source. Converters and post-processors are
not covered: after changing them, run the task once without this filter.
Changes to the configuration of the target, e.g. other fields, another
table or another key, are not detected either: they do not change the
checksum. Run the task once without this filter after such a change, too.

Records without a source ID (missing field, `null`, `''` or a value that is
not scalar) are accepted. Skipped records are counted as skipped in the
statistics of the result.

## Cost

The ID map is read and written for every record. With `DbalIdMap`, a
written record needs about four queries:

* one query in this filter, which reads the mapping;
* one query in `processor.target-id@1`, if the task uses it to set the
  target ID;
* two queries when the processor stores the mapping after the record was
  written: one to check whether a mapping exists, and one insert or update.

A skipped record needs the query of the filter, and the query of
`processor.target-id@1` if the task uses it (pre-processors run before the
filter). Without `processor.target-id@1`, a written record needs three
queries and a skipped record one.

## When to use

* A task runs repeatedly, e.g. every night, and most records do not change
  between the runs.
* Writing a record is expensive, or an update of an unchanged record would
  change data in the target, e.g. a modification date.

## Requirements

* The constructor needs an `IdMapInterface`. The default instantiator
  (`new $className()`) cannot create the filter; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* The task needs the option `idMap` with the same `namespace` and
  `sourceIdField`, and a target that reports target IDs
  (`IdentifyingTargetInterface`), e.g. `DataTargetDBAL`. Without `idMap`,
  no mappings are stored and every record is written. With `idMap` and a
  target that does not implement `IdentifyingTargetInterface`, the task
  fails with an `InvalidConfigurationException` (code 1794600031). See
  [ID map](../../../Developer/State.md#id-map).
* A record without a source ID passes the filter, but with `idMap` the task
  fails after writing it (`UnexpectedValueException`, code 1794600032).

## Options

<!-- generated:options filter.unchanged@1 -->

- `namespace` (string, required, not empty): Namespace of the records in the ID map, as in the `idMap` settings of the task.
- `sourceIdField` (string, required, not empty): Field holding the source ID, as in the `idMap` settings of the task.
- `targetIdField` (string, not empty): Field in which `processor.target-id@1` sets the target ID, as in the `idMap` settings of the task; left out of the checksum. Required if it differs from `sourceIdField`, otherwise records are written once more after their first run.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

The source ID and the target ID are in the same field `uid`:

```yaml
import:
  tasks:
    news:
      idMap:
        namespace: news
        sourceIdField: uid
      source:
        component: source.database@1
        config:
          connection: legacy
          table: news
      filters:
        10:
          component: filter.unchanged@1
          config:
            namespace: news
            sourceIdField: uid
      target:
        component: target.database@1
        config:
          table: tx_news
          key: [uid]
          idField: uid
```

## Complex example

Records of a CSV file are identified by `email` and written to a table with
the primary key `uid`. `TargetIdPreProcessor` sets `uid` from the ID map, so
existing rows are updated. `targetIdField` is set in all three places, so
`uid` is left out of the checksum. The filter is disabled when the record
has the field `force` set to 1:

```yaml
import:
  tasks:
    contacts:
      idMap:
        namespace: contacts
        sourceIdField: email
        targetIdField: uid
      source:
        component: source.csv@1
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          component: processor.value-rules@1
          config:
            rules:
              - rule: trim
                field: email
        20:
          component: processor.target-id@1
          config:
            namespace: contacts
            sourceIdField: email
            targetIdField: uid
      filters:
        10:
          component: filter.unchanged@1
          config:
            namespace: contacts
            sourceIdField: email
            targetIdField: uid
            disable:
              expression: "(record['force'] ?? '') == '1'"
      target:
        component: target.database@1
        config:
          table: contacts
          key: [uid]
          idField: uid
```

Note that the filter reads `email` from the record as read from the source,
before `ValueRulesPreProcessor` trims it. The ID map stores the source ID
from the same record. See also the generated
[reference](../../Components.md#unchangedrecordfilter).
