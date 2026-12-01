# SetValuesPreProcessor

`CPSIT\ImportExportCore\Processor\SetValuesPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Sets fields to constant values, e.g. a record type or a storage page.
Existing values are replaced; missing fields are added.

## When to use

* All records of a task get the same value in a field, e.g. `pid`,
  `doktype` or a source marker such as `import_source`.
* Combined with `disable`, a value is set only for some records.
* To set a value only if the field is empty, use the rule `default` of
  `ValueRulesPreProcessor` instead.

## Requirements

None.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `values` | map of field => value | | yes | Field name => value. Must not be empty, and must be a map, not a list. Field names must be strings that are not empty; values must be scalar (string, integer, float, boolean) or `null`. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

Field names that are integers, e.g. `10: x`, are not allowed. An invalid
configuration throws an `InvalidConfigurationException` (code 1451659793)
when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
    config:
      values:
        pid: 12
```

## Complex example

Pages are imported into a page tree. All pages get the storage page and a
source marker. Pages that are hidden in the source are set to a different
page type with a second pre-processor that is disabled for visible pages:

```yaml
import:
  tasks:
    pages:
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: pages
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              pid: 1
              doktype: 1
              import_source: legacy
              tx_legacy_note: null
        20:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              doktype: 254
              hidden: 1
            disable:
              expression: "record['hidden'] != 1"
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: pages
          key: [import_source, uid]
          idField: uid
```

The record `['uid' => 7, 'title' => 'About', 'hidden' => 1]` becomes
`['uid' => 7, 'title' => 'About', 'hidden' => 1, 'pid' => 1, 'doktype' => 254, 'import_source' => 'legacy', 'tx_legacy_note' => null]`.

See the options in the generated
[reference](../../Components.md#setvaluespreprocessor).
