# StringToTimePreProcessor

`CPSIT\ImportExportCore\Processor\StringToTimePreProcessor`

Identifier: `processor.string-to-time@1`

Role: pre-processor (key `preProcessors` in the task)

Converts date strings to Unix timestamps with PHP's `strtotime()`. Dates
without a time zone are read in PHP's default time zone
(`date.timezone`).

Every configured field gets a value:

* a string that `strtotime()` can parse becomes the timestamp (integer)
* a string that cannot be parsed becomes `null`
* a value that is not a string, e.g. a number, becomes `null`
* a missing field is added with the value `null`

With `multipleRowFields`, the fields are also converted in each child row
of these fields. The fields of the record itself are converted as well, so
they are added with `null` if they are missing there. Child rows that are
not arrays, and `multipleRowFields` that are missing or hold no array, are
skipped.

A date that converts to the timestamp 0 (`1970-01-01 00:00:00 UTC`) gives
`0`. Before version 0.7.2 it became `null`.

The pre-processor replaces `StringToTime` of t3import_export.

## When to use

* A source returns dates as text, e.g. `2026-05-01` or `01.05.2026 18:00`,
  and the target stores Unix timestamps.
* Dates are in a list of child rows, e.g. the dates of an event read from
  XML.
* For a conversion with a condition or a fallback, use
  `EvaluateExpressionsPreProcessor` with `strtotime()`.

## Requirements

None. Set the default time zone of PHP if the dates have no time zone.

## Options

<!-- generated:options processor.string-to-time@1 -->

- `fields` (list of strings or string, required): Fields to convert: a list of strings or a comma-separated string. Names are trimmed and empty names are dropped; at least one name is needed.
- `multipleRowFields` (list of strings or string): Fields holding a list of child rows; the fields in `fields` are converted in each child row. A list of strings or a comma-separated string with at least one name.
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
    component: processor.string-to-time@1
    config:
      fields: starttime, endtime
```

## Complex example

Events are read from an XML file. Each event has a start and an end, and
further dates in repeated `<dates>` elements, each with `<starttime>` and
`<endtime>`. `lists` makes `dates` a list in every record. The second
pre-processor removes `starttime` and `endtime` again if the event itself
had no start. `DataTargetCSV` writes the list `dates` as JSON;
`DataTargetDBAL` would reject it, because it accepts only scalar values and
null (exception 1794700027):

```yaml
import:
  tasks:
    events:
      source:
        component: source.xml@1
        config:
          file: var/import/events.xml
          element: event
          lists: [dates]
      preProcessors:
        10:
          component: processor.string-to-time@1
          config:
            fields: [starttime, endtime]
            multipleRowFields: [dates]
        20:
          component: processor.value-rules@1
          config:
            rules:
              - rule: remove
                fields: [starttime, endtime]
                when:
                  field: starttime
                  empty: true
      target:
        component: target.csv@1
        config:
          file: var/export/events.csv
          fields: [event_id, starttime, endtime, dates]
```

Record before and after the first pre-processor:

```php
['event_id' => '5', 'starttime' => '2026-05-01 18:00', 'dates' => [['starttime' => '2026-05-08 18:00', 'endtime' => 'unknown']]]
['event_id' => '5', 'starttime' => 1777658400, 'dates' => [['starttime' => 1778263200, 'endtime' => null]], 'endtime' => null]
```

The timestamps are those of the time zone UTC.

See also the generated
[reference](../../Components.md#stringtotimepreprocessor).
