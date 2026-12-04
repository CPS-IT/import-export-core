# AddArraysPreProcessor

`CPSIT\ImportExportCore\Processor\AddArraysPreProcessor`

Identifier: `processor.add-arrays@1`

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

<!-- generated:options processor.add-arrays@1 -->

- `targetField` (string, required, not empty): Field that receives the values.
- `fields` (list of strings or string, required): Source fields, in order: a list of strings or a comma-separated string. Names are trimmed and empty names are dropped; at least one name is needed.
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
    component: processor.add-arrays@1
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
        component: source.xml@1
        config:
          file: var/import/products.xml
          element: product
          lists: [mainCategory, extraCategory]
      preProcessors:
        10:
          component: processor.add-arrays@1
          config:
            targetField: categories
            fields: [mainCategory, extraCategory]
        20:
          component: processor.value-rules@1
          config:
            rules:
              - rule: remove
                fields: [mainCategory, extraCategory]
        30:
          component: processor.implode-array@1
          config:
            fields:
              categories:
                wrap: ','
      target:
        component: target.database@1
        config:
          table: products
          key: [sku]
```

A product without any category element gets no field `categories`: both
source fields are empty lists, so nothing is appended.

See also the generated
[reference](../../Components.md#addarrayspreprocessor).
