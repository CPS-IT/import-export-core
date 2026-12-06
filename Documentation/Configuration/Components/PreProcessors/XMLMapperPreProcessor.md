# XMLMapperPreProcessor

`CPSIT\ImportExportCore\Processor\XMLMapperPreProcessor`

Identifier: `processor.xml-mapper@1`

Role: pre-processor (key `preProcessors` in the task)

Marks fields of a record for writing as XML: as attribute, as text or CDATA
section of the parent element, under another element name, or as separate
row. The markers are keys starting with `@`: `@attribute`, `@value`,
`@cdata`, `@mapTo` and `@separateRow`. A target that writes XML reads them,
e.g. the XML stream target of the TYPO3 extension t3import_export. The core
has no XML target.

The pre-processor changes only the structure of the record. Fields that are
missing are skipped, except by `@cdata` (see below).

## When to use

* An export writes XML, and some fields must be attributes, text or CDATA
  sections instead of child elements, or need another element name.

## Requirements

None. The pre-processor has no constructor arguments.

## Options

<!-- generated:options processor.xml-mapper@1 -->

- `fields` (map, required, not empty): Field => rule. A rule is a rule string or a map of field => rule that applies inside the field. A map applies only to a field that is set and not `false`, `''` or `[]`. A field with a string or number, also `0` or `'0'`, becomes `{@value: value}` before the rules of a map apply inside it. In a map, the keys `mapTo`, `@separateRow` and `children` have a special meaning.
  - any key except the ones below (string or map)
    - string: A rule string consists of one or more of `@attribute`, `@value`, `@cdata` and `@separateRow`, separated by `|`. `@attribute`: the field is moved into `@attribute` of its parent; a field with `null` is not moved. `@value`: the field is moved into `@value` of its parent, i.e. it becomes the text of the parent element; this includes `null`. `@cdata`: a field with a value that is not `null` and not an array becomes `{@value: value, @cdata: true}`; otherwise, also if the field is missing, the parent gets `@cdata: true` if it has `@value` that is not `null`. `@value|@cdata` on a field with `null` therefore gives `@value: null` without `@cdata`. `@value|@cdata`: `@value`, then `@cdata`. `@separateRow`: the field (an array) gets `@separateRow: true`. Other combinations separated by `|` are accepted, but have no effect.
    - map: Field => rule. A map applies only to a field that is set and not `false`, `''` or `[]`. A field with a string or number, also `0` or `'0'`, becomes `{@value: value}` before the rules of a map apply inside it. The keys `mapTo`, `@separateRow` and `children` have a special meaning.
  - `mapTo` (string, not empty): Adds `@mapTo: name`, the element name in the XML.
  - `@separateRow` (boolean): Adds `@separateRow: true`. Value: `true`.
  - `children` (string or map): A map of field => rule that applies to every array in the field, e.g. to every element of a list.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Rules

`fields` maps a field name to a rule. A rule is a string or a map.

| Rule | Effect |
|---|---|
| `'@attribute'` | The field is moved into `@attribute` of its parent: `{id: 1}` becomes `{'@attribute': {id: 1}}`. A field with the value `null` is not moved. |
| `'@value'` | The field is moved into `@value` of its parent, so it becomes the text of the parent element. A field with the value `null` is moved as well: the parent gets `'@value': null`. |
| `'@cdata'` | A field with a value that is not `null` and not an array becomes `{'@value': value, '@cdata': true}`. Otherwise, also if the field is missing, the parent gets `'@cdata': true` if it has `@value` that is not `null`. |
| `'@value\|@cdata'` | `@value`, then `@cdata`: the field becomes the text of the parent, written as CDATA section. The order of the two parts does not matter. A field with `null` gives `'@value': null` without `@cdata`. |
| `'@separateRow'` | A field holding an array gets `'@separateRow': true`. |
| map | The rules of the map apply inside the field. See below. |

Several rules can be combined with `|`, but only `@value` together with
`@cdata` has an effect. Other combinations, e.g. `'@attribute|@value'`, are
accepted and do nothing.

A map applies to the field only if the field is set and not `false`, `''`
or `[]`. A field with a string or number, also `0` or `'0'`, becomes
`{'@value': value}` first. Up to version 0.8.2, a map was not applied to a
field with `0` or `'0'` (PHP's `empty()`). Inside a map, these keys have a special meaning:

| Key | Effect |
|---|---|
| `mapTo: name` | adds `'@mapTo': name`, the element name in the XML. Must be a non-empty string. |
| `'@separateRow': true` | adds `'@separateRow': true`. The value must be `true`. |
| `children: {field: rule}` | applies the rules to every array in the field, e.g. to every element of a list |

Maps can be nested. Every map must have at least one entry.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.xml-mapper@1
    config:
      fields:
        uid: '@attribute'
        bodytext: '@cdata'
```

```php
// before
['uid' => 5, 'title' => 'News', 'bodytext' => '<p>Text</p>']
// after
[
    'title' => 'News',
    'bodytext' => ['@value' => '<p>Text</p>', '@cdata' => true],
    '@attribute' => ['uid' => 5],
]
```

## Complex example

News are read from an XML file in which each `<news>` element has one
`<authors>` element per author. `lists: [authors]` makes `authors` a list in
every record. The list is written as element `authors` with one element
`author` per entry; the ID of an author becomes an attribute and the name the
text of the element. The title is renamed to `headline` and the teaser is
written as CDATA section:

```yaml
export:
  tasks:
    news:
      source:
        component: source.xml@1
        config:
          file: var/import/news.xml
          element: news
          lists: [authors]
      preProcessors:
        10:
          component: processor.xml-mapper@1
          config:
            fields:
              uid: '@attribute'
              title:
                mapTo: headline
              teaser:
                teaser: '@value|@cdata'
              authors:
                mapTo: authors
                children:
                  mapTo: author
                  id: '@attribute'
                  name: '@value'
      target:
        component: target.null@1
```

`NullDataTarget` stands for an XML target of the application.

```php
// before
[
    'uid' => '5',
    'title' => 'Release',
    'teaser' => 'New <b>version</b>',
    'authors' => [
        ['id' => '1', 'name' => 'Anna'],
        ['id' => '2', 'name' => 'Ben'],
    ],
]
// after
[
    'title' => ['@value' => 'Release', '@mapTo' => 'headline'],
    'teaser' => ['@value' => 'New <b>version</b>', '@cdata' => true],
    'authors' => [
        ['@mapTo' => 'author', '@attribute' => ['id' => '1'], '@value' => 'Anna'],
        ['@mapTo' => 'author', '@attribute' => ['id' => '2'], '@value' => 'Ben'],
        '@mapTo' => 'authors',
    ],
    '@attribute' => ['uid' => '5'],
]
```

The field `teaser` holds a string, so it becomes `{'@value': ...}` first. The
inner rule `teaser: '@value|@cdata'` then finds no field `teaser` in it and
marks the existing `@value` as CDATA.

See also the generated
[reference](../../Components.md#xmlmapperpreprocessor).
