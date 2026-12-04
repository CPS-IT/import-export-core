# SetValuesPreProcessor

`CPSIT\ImportExportCore\Processor\SetValuesPreProcessor`

Identifier: `processor.set-values@1`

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

<!-- generated:options processor.set-values@1 -->

- `values` (map, required, not empty): Field => value, a map, not a list. Field names must not be empty and must not be integers, also quoted, e.g. `10: x` or `'10': x`; values must be scalar (string, number, boolean) or `null`.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.set-values@1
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
        component: source.database@1
        config:
          connection: legacy
          table: pages
      preProcessors:
        10:
          component: processor.set-values@1
          config:
            values:
              pid: 1
              doktype: 1
              import_source: legacy
              tx_legacy_note: null
        20:
          component: processor.set-values@1
          config:
            values:
              doktype: 254
              hidden: 1
            disable:
              expression: "record['hidden'] != 1"
      target:
        component: target.database@1
        config:
          table: pages
          key: [import_source, uid]
          idField: uid
```

The record `['uid' => 7, 'title' => 'About', 'hidden' => 1]` becomes
`['uid' => 7, 'title' => 'About', 'hidden' => 1, 'pid' => 1, 'doktype' => 254, 'import_source' => 'legacy', 'tx_legacy_note' => null]`.

See also the generated
[reference](../../Components.md#setvaluespreprocessor).
