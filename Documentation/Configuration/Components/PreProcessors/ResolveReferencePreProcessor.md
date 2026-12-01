# ResolveReferencePreProcessor

`CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Replaces source IDs in a field with the target IDs from the ID map, e.g. the
parent page of a page or the categories of an event. The referenced records
must have been written before, by a task with the option `idMap` and the same
`namespace`.

The field may hold:

* one ID (string or number): it is replaced by its target ID
* a list of IDs: each ID is replaced, the result is a list
* a string with several IDs and `separator`: each ID is replaced, the result
  is a string joined with `separator`

IDs are trimmed before the lookup. Target IDs are strings. Empty values
(`null`, `''`, `0`, `'0'`, `[]`) are left unchanged, also a missing field.
Empty IDs inside a list or a separated string are dropped.

If an ID has no mapping, `onMissing` decides:

| `onMissing` | Effect |
|---|---|
| `fail` | throws an `UnexpectedValueException` (code 1794600012); the task fails |
| `keep` | the source ID is kept; a warning 1794600013 is logged |
| `empty` | the ID is removed (a single ID becomes `''`); a warning 1794600013 is logged |

A list that contains a value that is not scalar, e.g. a nested array, throws
an `UnexpectedValueException` (code 1794600011).

With a batch aware target, the ID map gets the mappings of a batch after the
batch was written. A record cannot refer to another record of the same batch.
Use a batch size of 1 or a second task for such references, see
[ID map](../../../Developer/State.md#id-map).

## When to use

* Records refer to other records by their source ID, and the target needs
  the IDs the referenced records got in the target.
* Related IDs were read with `RelationListPreProcessor` and have to be mapped
  to target IDs.

## Requirements

* The constructor needs an `IdMapInterface`. The default instantiator
  (`new $className()`) cannot create the pre-processor; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies).
* The referenced records were written by a task with `idMap` and the same
  `namespace`, before this pre-processor runs.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `field` | string | | yes | Field holding the reference. Must not be empty. |
| `namespace` | string | | yes | Namespace of the referenced records in the ID map. Must not be empty. |
| `separator` | string | | no | For fields holding several IDs as a string, e.g. `,`. Must not be empty if given. Without it, a string is one ID. |
| `onMissing` | string | `fail` | no | What happens if an ID has no mapping: `fail`, `keep` or `empty`, see above. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

The field `pid` holds the source ID of the parent page. Pages written in an
earlier task are in the namespace `pages`:

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor
    config:
      field: pid
      namespace: pages
```

With a mapping `3` => `118`:

```php
// before
['uid' => 9, 'pid' => 3, 'title' => 'News']
// after
['uid' => 9, 'pid' => '118', 'title' => 'News']
```

## Complex example

A set imports categories first and then events. The events task reads the
categories of each event from the relation table with
`RelationListPreProcessor` as a comma-separated string, and maps them to the
target IDs of the categories. Categories without mapping are removed and
logged. The storage page is mapped as well; it must exist:

```yaml
import:
  tasks:
    categories:
      idMap:
        namespace: categories
        sourceIdField: uid
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: sys_category
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor
          config:
            namespace: categories
            sourceIdField: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: sys_category
          key: [uid]
          idField: uid
    events:
      idMap:
        namespace: events
        sourceIdField: uid
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: tx_events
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
              fieldname: categories
            separator: ','
        20:
          class: CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor
          config:
            field: categories
            namespace: categories
            separator: ','
            onMissing: empty
        30:
          class: CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor
          config:
            field: pid
            namespace: pages
        40:
          class: CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor
          config:
            namespace: events
            sourceIdField: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: tx_events
          key: [uid]
          idField: uid
  sets:
    events:
      tasks: categories, events
```

`TargetIdPreProcessor` runs last, because it may remove `uid`, which
`RelationListPreProcessor` needs. With mappings `4` => `20` and `6` => `21`
and no mapping for `5`:

```php
// after RelationListPreProcessor
['uid' => 12, 'pid' => 3, 'categories' => '4,5,6']
// after ResolveReferencePreProcessor (categories)
['uid' => 12, 'pid' => 3, 'categories' => '20,21']
```

See the options in the generated
[reference](../../Components.md#resolvereferencepreprocessor).
