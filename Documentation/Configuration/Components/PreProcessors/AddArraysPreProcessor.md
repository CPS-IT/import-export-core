# AddArraysPreProcessor

`CPSIT\ImportExportCore\Processor\AddArraysPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Appends the values of array fields to a target field. The source fields are
read in the configured order. Their keys are dropped; keys already in the
target field are kept. The source fields stay in the record.

* A source field that is missing, `null` or not an array is skipped.
* A missing target field is created as a list when the first value is
  appended.
* A target value that is not an array becomes the first element of the
  list, e.g. `'a'` becomes `['a', ...]`. This only happens if at least one
  source field holds an array.

The pre-processor replaces `AddArrays` of t3import_export.

## When to use

* Values of the same kind are in several fields, e.g. categories from two
  XML elements, and the target expects one list.
* A list has to be extended by the values of another list before it is
  joined, e.g. with `ImplodeArrayPreProcessor`.

## Requirements

None.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `targetField` | string | | yes | Field that receives the values. Must not be empty. |
| `fields` | list of strings or comma-separated string | | yes | Source fields, in order. Names are trimmed; empty names are dropped. At least one name is needed. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\AddArraysPreProcessor
    config:
      targetField: tags
      fields: keywords, topics
```

Record before and after:

```php
['tags' => 'news', 'keywords' => ['a' => 'php', 'b' => 'yaml'], 'topics' => ['import']]
['tags' => ['news', 'php', 'yaml', 'import'], 'keywords' => ['a' => 'php', 'b' => 'yaml'], 'topics' => ['import']]
```

## Complex example

Products are read from an XML file. The categories are in two child
elements. `lists` makes both fields lists in every record. The values are
collected in `categories`, the source fields are removed and the list is
joined to a comma-separated string for the target table:

```yaml
import:
  tasks:
    products:
      source:
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/products.xml
          element: product
          lists: [mainCategory, extraCategory]
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\AddArraysPreProcessor
          config:
            targetField: categories
            fields: [mainCategory, extraCategory]
        20:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: remove
                fields: [mainCategory, extraCategory]
        30:
          class: CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor
          config:
            fields:
              categories:
                wrap: ','
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: products
          key: [sku]
```

A product without any category element gets no field `categories`: both
source fields are empty lists, so nothing is appended.

See the options in the generated
[reference](../../Components.md#addarrayspreprocessor).
