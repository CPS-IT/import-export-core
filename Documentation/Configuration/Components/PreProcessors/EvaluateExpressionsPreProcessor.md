# EvaluateExpressionsPreProcessor

`CPSIT\ImportExportCore\Processor\EvaluateExpressionsPreProcessor`

Identifier: `processor.evaluate-expressions@1`

Role: pre-processor (key `preProcessors` in the task)

Sets fields of the record from expressions. The expressions use the
[Symfony ExpressionLanguage](https://symfony.com/doc/current/reference/formats/expression_language.html).

The fields are evaluated in the configured order. Each expression gets the
variable `record` with the current record, including the fields set by
earlier expressions of the same pre-processor. The result of the expression
is written to the field; an existing value is replaced.

The pre-processor replaces `EvaluateExpressions` of t3import_export.

## When to use

* A value is computed from other fields, e.g. concatenated, converted or
  chosen with a condition.
* The rules of `ValueRulesPreProcessor` are not enough. If they are, prefer
  `ValueRulesPreProcessor`: it needs no expressions.

## Requirements

* The package `symfony/expression-language` 6.2 or newer (7.x from 7.2, or
  8), a dependency of the core.
* The application can pass its own `ExpressionEvaluatorInterface` as
  constructor argument. The default is `ExpressionEvaluator`.

## Options

<!-- generated:options processor.evaluate-expressions@1 -->

- `fields` (map, required, not empty): Field => expression of the Symfony ExpressionLanguage, with the variable `record`; the default evaluator adds the functions `upper`, `lower`, `trim`, `date` and `strtotime`. Expressions must not be empty.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

With the default `ExpressionEvaluator`, the expressions are parsed when the
task is created, before any record is read. An expression with a syntax
error, an unknown variable (only `record` is available) or an unknown
function makes the configuration invalid: the exception (code 1451659793)
names the expression and the error, and its previous exception has the code
1794172347. A task with such an expression is refused even if the source has
no records. Functions of your own must be registered on an injected
`ExpressionLanguage` before the task is configured, because Symfony refuses
new functions after the first parse.

A custom `ExpressionEvaluatorInterface` is not asked in advance; it reports
all its errors, including syntax errors, when the first record is processed.

Other errors are found when a record is processed:

| Exception | Code | When |
|---|---|---|
| `InvalidConfigurationException` | 1795400001 | The expression fails while it is evaluated, e.g. `record.title` on an array, or a function gets an argument of the wrong type. |
| `InvalidConfigurationException` | 1795400002 | A range (`1..n`) has more than 10000 elements. |

## Expressions

Besides the built-in syntax (`~` concatenates strings, `?:`, `??`,
`? :`, `in`, `matches`, ...), these functions are available:

| Function | PHP function | Argument `null` |
|---|---|---|
| `upper(string)` | `mb_strtoupper()` | returns `''` |
| `lower(string)` | `mb_strtolower()` | returns `''` |
| `trim(string)` | `trim()` | returns `''` |
| `date(format, timestamp)` | `date()` | timestamp `null` is the current time |
| `strtotime(string)` | `strtotime()` | returns `false` |

A missing key (`record['missing']`) is `null`, without a warning. Use
`record['missing'] ?? 'default'` for a default. Fields are read with
`record['name']`, not `record.name`.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.evaluate-expressions@1
    config:
      fields:
        title: "upper(trim(record['title']))"
        teaser: "record['teaser'] ?: record['abstract']"
```

## Complex example

Events are read from a CSV file. The expressions build the title, convert
the date, set the end time from the start time and hide events with the
status `archived`. `endtime` uses `starttime`, which the expression before
has set:

```yaml
import:
  tasks:
    events:
      source:
        component: source.csv@1
        config:
          file: var/import/events.csv
          delimiter: ';'
      preProcessors:
        10:
          component: processor.evaluate-expressions@1
          config:
            fields:
              title: "trim(record['name']) ~ ' (' ~ record['city'] ~ ')'"
              bodytext: "'<p>' ~ record['description'] ~ '</p>'"
              starttime: "strtotime(record['date'] ~ ' ' ~ (record['time'] ?? '00:00'))"
              endtime: "record['starttime'] ? record['starttime'] + 7200 : 0"
              hidden: "(record['status'] ?? '') == 'archived' ? 1 : 0"
              year: "date('Y', record['starttime'] ?: null)"
      target:
        component: target.csv@1
        config:
          file: var/export/events.csv
          fields: [title, bodytext, starttime, endtime, hidden, year]
```

`strtotime()` returns `false` for a date it cannot parse, so `endtime` is
0 then, and `year` is the current year.

See also the generated
[reference](../../Components.md#evaluateexpressionspreprocessor).
