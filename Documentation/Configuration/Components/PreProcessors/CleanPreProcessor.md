# CleanPreProcessor

`CPSIT\ImportExportCore\Processor\CleanPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Cleans string fields with PHP string functions. Each field gets its own set
of cleaning options.

The options of a field are applied in a fixed order, the order of the table
below, independent of their order in the configuration. A field that is
missing, `null` or not a string is kept as it is.

The pre-processor replaces `Clean` of t3import_export.

## When to use

* Values from a source contain markup, escaped quotes or whitespace that the
  target should not get.
* Values have to be normalized before they are compared or used as keys,
  e.g. lower case e-mail addresses.

## Requirements

None.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | map of field => options | | yes | The fields to clean. Must not be empty, and must be a map, not a list. Each field needs at least one option. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

Options of a field, in the order in which they are applied:

| Option | Value | Effect |
|---|---|---|
| `str_replace` | map: `search` (string, not empty), `replace` (string) | Replaces every occurrence of `search` with `replace` (`str_replace()`). |
| `stripslashes` | enabled | Removes backslashes used for escaping (`stripslashes()`). |
| `strip_emptytags` | enabled | Removes empty HTML elements, e.g. `<p></p>`, `<p class="x"> </p>` or `<p class='x'></p>`. One pass: `<div><span></span></div>` becomes `<div></div>`. If the regular expression fails, e.g. at the PCRE limits, the value is kept. |
| `strip_tags` | enabled | Removes HTML and PHP tags (`strip_tags()`). |
| `htmlspecialchars` | enabled | Converts `&`, `"`, `'`, `<` and `>` to HTML entities (`htmlspecialchars()`). |
| `strip_spaces` | enabled | Removes all whitespace, also inside the value. |
| `trim` | enabled | Removes whitespace at the start and the end (`trim()`). |
| `ltrim` | enabled | Removes whitespace at the start (`ltrim()`). |
| `rtrim` | enabled | Removes whitespace at the end (`rtrim()`). |
| `strtolower` | enabled | Converts ASCII letters to lower case (`strtolower()`); other letters, e.g. `Ä`, are not changed. |
| `strtoupper` | enabled | Converts ASCII letters to upper case (`strtoupper()`). |

An option is enabled if it is set to any value except `false` and `null`,
e.g. `true` or `1`. `trim: 0` also enables the option. Other option names
are not allowed.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\CleanPreProcessor
    config:
      fields:
        email:
          trim: true
          strtolower: true
```

`' Info@Example.ORG '` becomes `'info@example.org'`.

## Complex example

News records from a legacy database contain escaped quotes, empty
paragraphs and a teaser with markup. The body text is cleaned and kept as
HTML, the teaser becomes plain text, and the path segment loses all spaces
and slashes:

```yaml
import:
  tasks:
    news:
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: news
          fields: [uid, title, teaser, bodytext, path]
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\CleanPreProcessor
          config:
            fields:
              title:
                stripslashes: true
                trim: true
              bodytext:
                str_replace:
                  search: '&nbsp;'
                  replace: ' '
                stripslashes: true
                strip_emptytags: true
                trim: true
              teaser:
                strip_tags: true
                trim: true
              path:
                str_replace:
                  search: '/'
                  replace: '-'
                strip_spaces: true
                strtolower: true
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: tx_news
          key: [uid]
          idField: uid
```

For `bodytext`, `str_replace` runs first, then `stripslashes`,
`strip_emptytags` and `trim`, as in the table above.

See the options in the generated
[reference](../../Components.md#cleanpreprocessor).
