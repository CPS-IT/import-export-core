# NotEmptyFilter

`CPSIT\ImportExportCore\Processor\NotEmptyFilter`

Identifier: `filter.not-empty@1`

Role: filter (key `filters` in the task)

Skips records in which one of the configured fields is empty. A field is
empty if it is missing or its value is `null`, `''`, `0`, `'0'` or `[]`.
Other values are not empty, e.g. `false`, `0.0`, `' '` or `'0 '`. Values are
not trimmed.

The filter runs after the pre-processors (it implements
`ProcessedRecordFilterInterface`), so it checks the record after the
pre-processors, not the record as read from the source.

Skipped records are counted as skipped in the statistics of the result. The
filter adds no message. With the option `idMap`, a skipped record gets no ID
mapping, so `UnchangedRecordFilter` does not skip it in the next run. Sources
that return all records in each run return it again in the next run, where
it is checked again. With `source.queue@1`, the items of skipped records are
marked as finished like the others (see
[#218](https://github.com/CPS-IT/import-export-core/issues/218)).

The filter does not delete rows written in earlier runs, and an existing ID
mapping is kept.

Note that `UnsetEmptyFieldsPreProcessor` also considers `false` and `0.0`
empty, and `ValueRulesPreProcessor` considers only missing fields, `null`
and `''` empty.

## When to use

* A record must not be written if a reference could not be resolved, e.g.
  a row of a relation table: `ResolveReferencePreProcessor` with
  `onMissing: empty` removes the unresolved ID and adds a warning (code
  1794600013); this filter then skips the record.
* A required field is empty in some records of the source.

## Requirements

None.

## Options

<!-- generated:options filter.not-empty@1 -->

- `fields` (list of strings or string, required): Fields that must not be empty: a list of strings or a comma-separated string. Names are trimmed and empty names are dropped; at least one name is needed.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Simple example

```yaml
filters:
  10:
    component: filter.not-empty@1
    config:
      fields: title
```

`['uid' => 3, 'title' => '']` is skipped, `['uid' => 4, 'title' => 'News']`
is processed.

## Complex example

The rows of a relation table reference two records that were imported by
earlier tasks. A row is written only if both references could be resolved:

```yaml
import:
  tasks:
    category-relations:
      source:
        component: source.database@1
        config:
          connection: legacy
          table: news_category_mm
      preProcessors:
        10:
          component: processor.resolve-reference@1
          config:
            field: uid_local
            namespace: news
            onMissing: empty
        20:
          component: processor.resolve-reference@1
          config:
            field: uid_foreign
            namespace: categories
            onMissing: empty
      filters:
        10:
          component: filter.not-empty@1
          config:
            fields: [uid_local, uid_foreign]
      target:
        component: target.database@1
        config:
          table: sys_category_record_mm
          key: [uid_local, uid_foreign]
          idField: ''
```

For each unresolved reference, the result has a warning (code 1794600013),
and the row is counted as skipped. When the referenced records exist in a
later run, the row is written then (the source returns all rows in each
run). See also the generated
[reference](../../Components.md#notemptyfilter).
