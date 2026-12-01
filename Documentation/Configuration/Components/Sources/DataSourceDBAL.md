# DataSourceDBAL

`CPSIT\ImportExportCore\Dbal\DataSourceDBAL`

Role: data source (key `source` in the task)

Reads records from a database table via Doctrine DBAL. Each record is an
array of column => value, as returned by the database.

There is no SQL in the configuration. Table and column names are checked:
only letters, digits and underscores are allowed, and a table name may have
a schema (`schema.table`). Values are passed as query parameters.

Conditions are given in two options, combined with AND:

* `where`: simple equality conditions, field => value.
* `filter`: a structured condition with comparisons, NULL checks, groups,
  relative dates and subqueries on a related table (see below).

Without `cursorField`, the records are read with one query. With
`cursorField`, they are read in pages of `pageSize` records, in ascending
order of that field (keyset pagination). The source is resumable then: if a
task is interrupted, the next run continues after the last record of the
last completed batch. Checkpoints are only saved if the target is batch
aware, e.g. `DataTargetDBAL`, and the processor has a checkpoint store.
Without `cursorField` the cursor is always empty, and a resumed run reads
the table from the beginning and skips the records already processed.

## When to use

* Reading records from a database without TYPO3, e.g. migrating data from a
  legacy database into another one.
* Large tables: use `cursorField`, so the queries stay fast and an
  interrupted task can continue.
* Reading only records that changed recently: use `filter` with a relative
  date.

## Requirements

* The package `doctrine/dbal` (^4.3). It is an optional dependency of the
  core.
* The constructor needs a `ConnectionProviderInterface`, e.g. a
  `ConnectionRegistry` with the connections of the application. The default
  instantiator (`new $className()`) cannot create the source; use a
  `ContainerInstantiator` with a container that provides it. See
  [Writing components](../../../Developer/Components.md#dependencies) and
  [Persistence](../../../Developer/Persistence.md).

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `table` | string | | yes | Table name, optionally `schema.table`. |
| `connection` | string | `default` | no | Name of the connection in the connection provider. Must not be empty. |
| `fields` | list of strings | all fields (`*`) | no | Columns to read. A list; a comma-separated string is not accepted. |
| `where` | map of field => value | | no | Equality conditions, combined with AND. A scalar value means `=`, `null` means `IS NULL`, a non-empty list of integers or strings means `IN (...)`. |
| `filter` | condition | | no | Further conditions, combined with `where` by AND. See [Filter](#filter). |
| `timezone` | string | PHP's default time zone | no | Time zone of the relative dates in `filter`, an IANA name such as `Europe/Berlin`. |
| `orderBy` | map of field => `ASC` or `DESC` | | no | Sort order. The direction is not case-sensitive. Not allowed together with `cursorField`. |
| `limit` | int | | no | Maximum number of records. Must be at least 1. |
| `cursorField` | string | | no | A unique, sortable column, e.g. `uid`. Records are read in ascending order of this field, in pages of `pageSize`. Must be one of `fields`, if `fields` are given. |
| `pageSize` | int | 1000 | no | Records per query with `cursorField`. Must be at least 1. Without `cursorField` it has no effect. |

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Filter

A condition is one of:

| Form | Meaning |
|---|---|
| `{field: f, op: o, value: v}` | Comparison. `op` is one of `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `notIn`. For `in` and `notIn`, `value` is a non-empty list of integers or strings; otherwise an integer, float, string, boolean or a relative date. |
| `{field: f, op: isNull}`, `{field: f, op: isNotNull}` | NULL checks, without `value`. |
| `{all: [...]}` | All conditions of the non-empty list apply (AND). |
| `{any: [...]}` | One of the conditions of the non-empty list applies (OR). |
| `{not: condition}` | The condition does not apply. |
| `{exists: {table, match, filter}}` | A row exists in the related table `table`. `match` maps columns of that table to columns of the read table; it must not be empty. The optional `filter` refers to the columns of the related table. |
| `{notExists: {...}}` | Like `exists`, but no such row exists. |

A relative date is a map used as `value`:

| Key | Default | Description |
|---|---|---|
| `date` | | Required. An ISO 8601 duration with an optional sign, e.g. `-P2Y` (two years ago), `-P1D`, `PT12H`. Without sign, it is added. |
| `from` | `now` | `now` or `today` (today at 00:00). |
| `format` | `timestamp` | `timestamp` (Unix timestamp), `date` (`Y-m-d`) or `datetime` (`Y-m-d H:i:s`). |

The current time is taken once per read, in the time zone `timezone`.
Conditions can be nested at most 8 levels deep. A map with other keys than
the ones listed is not valid.

## Messages and errors

| Exception | Code | When |
|---|---|---|
| `MissingResourceException` | 1794700001 | `ConnectionRegistry` has no connection with the name `connection`. Thrown when the records are read. |
| `UnexpectedValueException` | 1794700012 | With `cursorField`: a record has no value or a non-scalar value in this field. |
| `UnexpectedValueException` | 1794700011 | `getRecords()` is called with an invalid configuration (not possible through the factories). |

Errors of the database, e.g. a missing table or column, are thrown by
Doctrine DBAL when the records are read.

## Simple example

Reads all visible pages from the connection `default`:

```yaml
source:
  class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
  config:
    table: pages
    where:
      hidden: 0
      deleted: 0
    orderBy:
      sorting: ASC
```

## Complex example

Reads news from the connection `legacy` in pages of 500 records. Only news of
the categories 3 or 7 are read that were changed since today two years ago,
whose status is neither `archived` nor `draft`, and that have at least one
visible attachment. The source ID `uid` is renamed to `import_id`, so the
target updates the rows of an earlier run and inserts new ones:

```yaml
import:
  tasks:
    news:
      label: News from the legacy database
      idMap:
        namespace: news
        sourceIdField: uid
      source:
        class: CPSIT\ImportExportCore\Dbal\DataSourceDBAL
        config:
          connection: legacy
          table: legacy.tx_news
          fields: [uid, title, teaser, bodytext, category, tstamp]
          where:
            deleted: 0
            category: [3, 7]
          filter:
            all:
              - field: tstamp
                op: '>='
                value:
                  date: -P2Y
                  from: today
              - not:
                  field: status
                  op: in
                  value: [archived, draft]
              - exists:
                  table: legacy.tx_news_attachment
                  match:
                    news: uid
                  filter:
                    field: hidden
                    op: '='
                    value: 0
          timezone: Europe/Berlin
          cursorField: uid
          pageSize: 500
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: rename
                field: import_id
                from: uid
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: tx_news
          key: [import_id]
          idField: uid
```

See the options in the generated
[reference](../../Components.md#datasourcedbal).
