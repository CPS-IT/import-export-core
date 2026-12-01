# XMLMapperPreProcessor

`CPSIT\ImportExportCore\Processor\XMLMapperPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Marks fields of a record for writing as XML: as attribute, as text or CDATA
section of the parent element, under another element name, or as separate
row. The markers are keys starting with `@`: `@attribute`, `@value`,
`@cdata`, `@mapTo` and `@separateRow`. A target that writes XML reads them,
e.g. the XML stream target of the TYPO3 extension t3import_export. The core
has no XML target.

The pre-processor changes only the structure of the record. Fields that are
missing are skipped.

## When to use

* An export writes XML, and some fields must be attributes, text or CDATA
  sections instead of child elements, or need another element name.

## Requirements

None. The pre-processor has no constructor arguments.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | map of field => rule | | yes | The rules, see above. Must not be empty. Rule strings may only contain `@attribute`, `@value`, `@cdata` and `@separateRow`, separated by `\|`. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Rules

`fields` maps a field name to a rule. A rule is a string or a map.

| Rule | Effect |
|---|---|
| `'@attribute'` | The field is moved into `@attribute` of its parent: `{id: 1}` becomes `{'@attribute': {id: 1}}`. A field with the value `null` is not moved. |
| `'@value'` | The field is moved into `@value` of its parent, so it becomes the text of the parent element. |
| `'@cdata'` | A field with a value that is not an array becomes `{'@value': value, '@cdata': true}`. Otherwise, if the parent has `@value`, the parent gets `'@cdata': true`. |
| `'@value\|@cdata'` | `@value`, then `@cdata`: the field becomes the text of the parent, written as CDATA section. The order of the two parts does not matter. |
| `'@separateRow'` | A field holding an array gets `'@separateRow': true`. |
| map | The rules of the map apply inside the field. See below. |

Several rules can be combined with `|`, but only `@value` together with
`@cdata` has an effect. Other combinations, e.g. `'@attribute|@value'`, are
accepted and do nothing.

A map applies to the field only if the field is not empty in the sense of
PHP's `empty()`. A field with a string or number becomes
`{'@value': value}` first. Inside a map, these keys have a special meaning:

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
    class: CPSIT\ImportExportCore\Processor\XMLMapperPreProcessor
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
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/news.xml
          element: news
          lists: [authors]
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\XMLMapperPreProcessor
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
        class: CPSIT\ImportExportCore\Persistence\NullDataTarget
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

See the options in the generated
[reference](../../Components.md#xmlmapperpreprocessor).
