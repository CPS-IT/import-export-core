# ImplodeArrayPreProcessor

`CPSIT\ImportExportCore\Processor\ImplodeArrayPreProcessor`

Identifier: `processor.implode-array@1`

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

The values of the array should be strings or numbers. Nested arrays are
dropped and only the other values are joined, e.g. `['a', ['b'], 'c']`
becomes `a,c`. The warning 1796169600 (`Nested array`) is logged with the
field name. A configuration can react to it with
`hasMessage: '1796169600'`. Before version 0.8.0 a nested array was joined
as the text `Array` (`a,Array,c`); before version 0.7.2 PHP also emitted an
"Array to string conversion" warning.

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

<!-- generated:options processor.implode-array@1 -->

- `fields` (map, required, not empty): Field => options, a map, not a list, e.g. `{keywords: {wrap: ', '}}`. A field without options is written as `field: {}` and joined with `,`.
  - `child` (string, not empty): Key of the array inside the field.
  - `wrap` (string, default `','`): Separator between the values.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

Other option names are not allowed. An invalid configuration throws an
`InvalidConfigurationException` (code 1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.implode-array@1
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
        component: source.xml@1
        config:
          file: var/import/books.xml
          element: book
      preProcessors:
        10:
          component: processor.implode-array@1
          config:
            fields:
              authors:
                child: name
                wrap: '; '
              keywords:
                child: keyword
      target:
        component: target.csv@1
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

See also the generated
[reference](../../Components.md#implodearraypreprocessor).
