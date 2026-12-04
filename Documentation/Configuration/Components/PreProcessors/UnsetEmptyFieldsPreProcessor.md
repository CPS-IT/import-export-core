# UnsetEmptyFieldsPreProcessor

`CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor`

Identifier: `processor.unset-empty@1`

Role: pre-processor (key `preProcessors` in the task)

Removes fields whose value is empty in the sense of PHP's `empty()`:
`null`, `''`, `'0'`, `0`, `0.0`, `false` and `[]`. Other fields and fields
that are missing are not changed.

Note that `ValueRulesPreProcessor` considers only missing fields, `null`
and `''` empty. `'0'` and `0` are not empty there.

The pre-processor replaces `UnsetEmptyFields` of t3import_export.

## When to use

* The target should keep its value, or use its default, if the source has
  no value: a field that is not in the record is not written.
* Empty lists, e.g. from XML, should not reach the target.
* Do not use it for fields where `0` or `'0'` is a valid value, e.g.
  `hidden` or a price. Use the rule `remove` of `ValueRulesPreProcessor`
  with a `when` condition instead.

## Requirements

None.

## Options

<!-- generated:options processor.unset-empty@1 -->

- `fields` (list of strings or string, required): Fields to check: a list of strings or a comma-separated string. Names are trimmed and empty names are dropped; at least one name is needed.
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
    component: processor.unset-empty@1
    config:
      fields: teaser, image
```

`['uid' => 3, 'teaser' => '', 'image' => '0']` becomes `['uid' => 3]`.

## Complex example

Contacts from a CSV file update existing rows. Empty cells must not
overwrite values in the table, so the optional fields are removed if they
are empty. The rows are matched by `email`, so `email` is not in the list:

```yaml
import:
  tasks:
    contacts:
      source:
        component: source.csv@1
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          component: processor.clean@1
          config:
            fields:
              phone:
                trim: true
              company:
                trim: true
        20:
          component: processor.unset-empty@1
          config:
            fields: [phone, company, street, city]
      target:
        component: target.database@1
        config:
          table: contacts
          key: [email]
          idField: ''
```

`CleanPreProcessor` runs first, so a `phone` or `company` cell with only
spaces is empty as well.

See also the generated
[reference](../../Components.md#unsetemptyfieldspreprocessor).
