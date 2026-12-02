# ImplodeArrayPreProcessor

`CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Joins the values of an array field to a string, e.g. a list read from XML.
The keys of the array are dropped. The joined string replaces the field.

With `child`, the array in that key of the field is joined, e.g. the list
in `authors.name`. If that key holds a string, the string replaces the
field.

These fields are kept as they are:

* a field that is missing or `null`
* a field that holds no array
* with `child`: a field without that key, or whose key holds neither an
  array nor a string

The values of the array should be strings or numbers. If the array holds a
nested array, the field is kept as it is and the error 1796169600 (`Nested
array`) is logged with the field name. The other fields are still joined,
and the record is passed on. Before version 0.7.2 a nested array was joined
as the text `Array`, with a PHP warning.

The pre-processor replaces `ImplodeArray` of t3import_export.

## When to use

* A source returns a list, e.g. repeated XML elements or the IDs of
  `RelationListPreProcessor`, and the target expects a string such as
  `1,4,7`.
* An XML element wraps a list in a child element and only the list is
  needed.

## Requirements

None.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | map of field => options | | yes | The fields to join. Must not be empty, and must be a map, not a list. A field without options is written as `field: {}`. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

Options of a field:

| Option | Type | Default | Description |
|---|---|---|---|
| `child` | string | | Key of the array inside the field. Must not be empty. |
| `wrap` | string | `,` | Separator between the values. |

Other option names are not allowed. An invalid configuration throws an
`InvalidConfigurationException` (code 1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor
    config:
      fields:
        tags: {}
```

`['tags' => ['a' => 'php', 'b' => 'xml']]` becomes `['tags' => 'php,xml']`.

## Complex example

Books are read from an XML file. Each book has `<authors>` with `<name>`
elements and `<keywords>` with `<keyword>` elements. Several elements become
a list, a single element a string; `child` handles both. The authors are
joined with `; `, the keywords with `,`. An empty `<authors/>` is read as
`''` and kept:

```yaml
import:
  tasks:
    books:
      source:
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/books.xml
          element: book
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor
          config:
            fields:
              authors:
                child: name
                wrap: '; '
              keywords:
                child: keyword
      target:
        class: CPSIT\ImportExportCore\File\DataTargetCSV
        config:
          file: var/export/books.csv
          fields: [isbn, title, authors, keywords]
```

Record before and after. A single `<keyword>` element is read as a string,
two or more as a list; in both cases the field becomes a string:

```php
['isbn' => '978-3', 'title' => 'Example', 'authors' => ['name' => ['Ann', 'Bob']], 'keywords' => ['keyword' => 'php']]
['isbn' => '978-3', 'title' => 'Example', 'authors' => 'Ann; Bob', 'keywords' => 'php']
```

See the options in the generated
[reference](../../Components.md#implodearraypreprocessor).
