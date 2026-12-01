# StringToTimePreProcessor

`CPSIT\ImportExportCore\Processor\StringToTimePreProcessor`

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

The timestamp 0 (`1970-01-01 00:00:00 UTC`) also becomes `null`.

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

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | list of strings or comma-separated string | | yes | Fields to convert. Names are trimmed; empty names are dropped. At least one name is needed. |
| `multipleRowFields` | list of strings or comma-separated string | | no | Fields holding a list of child rows. The fields in `fields` are converted in each child row. At least one name is needed if the option is given. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\StringToTimePreProcessor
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
        class: CPSIT\ImportExportCore\File\DataSourceXML
        config:
          file: var/import/events.xml
          element: event
          lists: [dates]
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\StringToTimePreProcessor
          config:
            fields: [starttime, endtime]
            multipleRowFields: [dates]
        20:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: remove
                fields: [starttime, endtime]
                when:
                  field: starttime
                  empty: true
      target:
        class: CPSIT\ImportExportCore\File\DataTargetCSV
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

See the options in the generated
[reference](../../Components.md#stringtotimepreprocessor).
