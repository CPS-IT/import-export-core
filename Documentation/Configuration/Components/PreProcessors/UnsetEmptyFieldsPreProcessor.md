# UnsetEmptyFieldsPreProcessor

`CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor`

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

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | list of strings or comma-separated string | | yes | Fields to check. Names are trimmed; empty names are dropped. At least one name is needed. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor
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
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\CleanPreProcessor
          config:
            fields:
              phone:
                trim: true
              company:
                trim: true
        20:
          class: CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor
          config:
            fields: [phone, company, street, city]
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: contacts
          key: [email]
          idField: ''
```

`CleanPreProcessor` runs first, so a `phone` or `company` cell with only
spaces is empty as well.

See the options in the generated
[reference](../../Components.md#unsetemptyfieldspreprocessor).
