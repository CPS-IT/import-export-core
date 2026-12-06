# DataSourceDBAL

`CPSIT\ImportExportCore\Dbal\DataSourceDBAL`

Identifier: `source.database@1`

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

The cursor is the value of `cursorField` in the last record read, as a
string. The next page is read with the condition `cursorField > :cursor`,
and the cursor is always bound as a string parameter. How the database
compares this string with the column depends on the database and the type
of the column. MySQL, MariaDB and SQLite convert the string for an integer
column, so the comparison is numeric. The behaviour on PostgreSQL has not
been verified; it might compare as text there. Use an integer column, e.g.
`uid`, as `cursorField`.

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

<!-- generated:options source.database@1 -->

- `table` (string, required): Table to read, optionally `schema.table`. Letters, digits and `_`, not starting with a digit.
- `connection` (string, default `default`, not empty): Name of the database connection in the connection provider of the application.
- `fields` (list of strings): Columns to read; all columns if not given or empty. A list; a comma-separated string is not accepted. Column names: letters, digits and `_`, not starting with a digit.
- `where` (map): Equality conditions, combined with AND: a scalar value means `=`, `null` means `IS NULL`, a non-empty list of integers or strings means `IN (...)`. Values are passed as parameters. Column names: letters, digits and `_`, not starting with a digit.
- `filter` (map): Further conditions, combined with `where` by AND: comparisons, NULL checks, `all`/`any`/`not` groups, relative dates and `exists`/`notExists` on a related table. Field and table names are checked, values are passed as parameters. Conditions may be nested at most 8 levels deep.
  - map with `all`: All conditions of the non-empty list apply (AND).
    - `all` (list of maps, required, not empty): Conditions that must all apply.
  - map with `any`: One of the conditions of the non-empty list applies (OR).
    - `any` (list of maps, required, not empty): Conditions of which at least one must apply.
  - map with `not`: The condition does not apply.
    - `not` (map, required): One condition of `filter`: a group (`all`, `any`, `not`), a comparison, a NULL check, or `exists`/`notExists` on a related table.
  - map with `field`, `op` and `value`: Compares a column with a value. For `in` and `notIn`, `value` is a non-empty list of integers or strings; for `like` and `notLike` a string; otherwise a number, string, boolean or relative date.
    - `field` (string, required): Column name: letters, digits and `_`, not starting with a digit.
    - `op` (string, required): Comparison operator. `in` and `notIn` need a list as `value`, `like` and `notLike` a string: a pattern with the wildcards `%` and `_`, meant for string columns; the escape character depends on the database and its settings: by default a backslash on MySQL and MariaDB (not with the SQL mode `NO_BACKSLASH_ESCAPES`) and on PostgreSQL, none on SQLite; SQL Server also treats `[...]` as character class. `notIn` never matches rows in which the column is NULL. Values: `'='`, `'<>'`, `'<'`, `'<='`, `'>'`, `'>='`, `like`, `notLike`, `in`, `notIn`.
    - `value` (string, number or boolean, list of integers or strings, or map, required): Value to compare with: a number, string or boolean, a relative date, for `in` and `notIn` a non-empty list of integers or strings, for `like` and `notLike` a string. Passed as parameter.
      - map with `date`: A date relative to the current time (see `timezone`), e.g. `{date: -P2Y, from: today}` for today two years ago, or `{date: P0D}` for now.
        - `date` (string, required): ISO 8601 duration with an optional sign, e.g. `-P2Y`, `-P1D` or `PT12H`. Without sign, it is added.
        - `from` (string, default `now`): `now`, or `today` at 00:00. Values: `now`, `today`.
        - `format` (string, default `timestamp`): Unix timestamp, `Y-m-d` or `Y-m-d H:i:s`. Values: `timestamp`, `date`, `datetime`.
  - map with `field` and `op`: The column is NULL (`isNull`) or not (`isNotNull`).
    - `field` (string, required): Column name: letters, digits and `_`, not starting with a digit.
    - `op` (string, required): `isNull` or `isNotNull`; no `value`. Values: `isNull`, `isNotNull`.
  - map with `exists`: A row exists in a related table.
    - `exists` (map, required): Rows of a related table: `match` maps columns of that table to columns of the outer table; the optional `filter` refers to the columns of the related table.
      - `table` (string, required): Table name, optionally qualified by a schema (`schema.table`). Letters, digits and `_`, not starting with a digit.
      - `match` (map, required, not empty): Column of the related table => column of the outer table. The rows match if the values are equal. Column names: letters, digits and `_`, not starting with a digit.
      - `filter` (map): One condition of `filter`: a group (`all`, `any`, `not`), a comparison, a NULL check, or `exists`/`notExists` on a related table.
  - map with `notExists`: No row exists in a related table.
    - `notExists` (map, required): Rows of a related table: `match` maps columns of that table to columns of the outer table; the optional `filter` refers to the columns of the related table.
- `timezone` (string, not empty): Time zone of the relative dates in `filter`, an IANA name such as `Europe/Berlin`, known to PHP. Default: PHP's default time zone. Example: `Europe/Berlin`.
- `orderBy` (map): Sort order, column => `ASC` or `DESC` (not case-sensitive). Not together with `cursorField`. Column names: letters, digits and `_`, not starting with a digit.
- `limit` (integer, minimum 1): Maximum number of records.
- `cursorField` (string): A unique, sortable column, e.g. `uid`. Records are read in ascending order of this column, in pages of `pageSize` records, and an interrupted task continues after the last processed record. Must be one of `fields`, if `fields` are given. Not together with `orderBy`. Letters, digits and `_`, not starting with a digit.
- `pageSize` (integer, default `1000`, minimum 1): Records per query with `cursorField`; without `cursorField` it has no effect.

<!-- /generated:options -->

The conditions of `filter` are explained under [Filter](#filter).

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Filter

A condition is one of:

| Form | Meaning |
|---|---|
| `{field: f, op: o, value: v}` | Comparison. `op` is one of `=`, `<>`, `<`, `<=`, `>`, `>=`, `like`, `notLike`, `in`, `notIn`. For `in` and `notIn`, `value` is a non-empty list of integers or strings; for `like` and `notLike` a string (a pattern with the wildcards `%` and `_`, meant for string columns; the escape character depends on the database and its settings); otherwise an integer, float, string, boolean or a relative date. |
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
Values are passed as parameters with the type of the PHP value; unlike in
`processor.lookup@1`, they are not converted to the type of their column.
`notIn` never matches rows in which the column is NULL.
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
  component: source.database@1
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
        component: source.database@1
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
          component: processor.value-rules@1
          config:
            rules:
              - rule: rename
                field: import_id
                from: uid
      target:
        component: target.database@1
        config:
          table: tx_news
          key: [import_id]
          idField: uid
```

See also the generated
[reference](../../Components.md#datasourcedbal).
