# CleanPreProcessor

`CPSIT\ImportExportCore\Processor\CleanPreProcessor`

Identifier: `processor.clean@1`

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

<!-- generated:options processor.clean@1 -->

- `fields` (map, required, not empty): Field => options, a map, not a list, e.g. `{teaser: {strip_tags: true, trim: true}}`. Each field needs at least one option; a boolean option set to `false` is not applied. The options are applied in this order, independent of their order in the configuration: `str_replace`, `stripslashes`, `strip_emptytags`, `strip_tags`, `htmlspecialchars`, `strip_spaces`, `trim`, `ltrim`, `rtrim`, `strtolower`, `strtoupper`.
  - `str_replace` (map): Replaces every occurrence of `search` with `replace` (`str_replace()`).
    - `search` (string, required, not empty)
    - `replace` (string, required)
  - `stripslashes` (boolean): Removes backslashes used for escaping (`stripslashes()`).
  - `strip_emptytags` (boolean): Removes empty HTML elements, e.g. `<p></p>`, `<p class="x"> </p>` or `<p class='x'></p>`, in one pass: an element that becomes empty is kept, e.g. `<div><span></span></div>` becomes `<div></div>`. If the regular expression fails, e.g. at the PCRE limits, the value is kept.
  - `strip_tags` (boolean): Removes HTML and PHP tags (`strip_tags()`).
  - `htmlspecialchars` (boolean): Converts `&`, `"`, `'`, `<` and `>` to HTML entities (`htmlspecialchars()`).
  - `strip_spaces` (boolean): Removes all whitespace, also inside the value.
  - `trim` (boolean): Removes whitespace at the start and the end (`trim()`).
  - `ltrim` (boolean): Removes whitespace at the start (`ltrim()`).
  - `rtrim` (boolean): Removes whitespace at the end (`rtrim()`).
  - `strtolower` (boolean): Converts ASCII letters to lower case (`strtolower()`); other letters, e.g. `Ä`, are not changed.
  - `strtoupper` (boolean): Converts ASCII letters to upper case (`strtoupper()`); other letters are not changed.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

The component applies an option that is set to any value except `false` and
`null`, e.g. `true` or `1`; `trim: 0` also applies `trim`. Other option names
are not allowed.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.clean@1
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
        component: source.database@1
        config:
          connection: legacy
          table: news
          fields: [uid, title, teaser, bodytext, path]
      preProcessors:
        10:
          component: processor.clean@1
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
        component: target.database@1
        config:
          table: tx_news
          key: [uid]
          idField: uid
```

For `bodytext`, `str_replace` runs first, then `stripslashes`,
`strip_emptytags` and `trim`, in the order of the list above.

See also the generated
[reference](../../Components.md#cleanpreprocessor).
