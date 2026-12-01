# ValueRulesPreProcessor

`CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Applies declarative rules to the fields of a record: fallback, default
value, copy, rename, value mapping, remove, trim, wrap and join. The rules
are applied in the configured order; each rule sees the result of the rules
before it. Every rule can have a condition `when`.

The rules need no expressions, so no code from the configuration is
executed. They cover the TypoScript rules of t3import_export used in
imports: `teaser // abstract`, MapFields, MapFieldValues, RemoveFields,
ConcatenateFields, `trim` and `wrap`.

A value is empty if the field is missing, `null` or `''`. `'0'`, `0` and
`false` are not empty.

## When to use

* Fields have to be renamed, copied, mapped to other values or removed
  before they reach the target.
* A field needs a value from another field or a default if it is empty.
* Several fields are joined to one, e.g. a name from first and last name.
* For computed values (dates, arithmetic, functions), use
  `EvaluateExpressionsPreProcessor`.

## Requirements

None.

## Options

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `rules` | list of rules | | yes | The rules, in order. Must not be empty, and must be a list (`- rule: ...`), not a map. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

Each rule is a map with the key `rule` (the name of the rule), the keys of
the rule and optionally `when`. Unknown rule names and unknown keys are not
allowed. An invalid configuration throws an `InvalidConfigurationException`
(code 1451659793) when the task is created.

In the tables below, "field name" is a string that is not empty, "list of
field names" a list of such strings with at least one element, and "value"
a scalar (string, integer, float, boolean) or `null`.

## Rules

### fallback

If `field` is empty, it gets the first non-empty value of the fields in
`from`. If all are empty, `field` is not changed.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Field to fill. |
| `from` | list of field names | yes | Fields to take the value from, in order. Also for one field, a list is needed: `from: [abstract]`. |

### default

If `field` is empty, it gets `value`.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Field to fill. |
| `value` | value | yes | The default value. |

### copy

`field` gets the value of `from`. If `from` is missing, `field` is set to
`null`.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Target field. An existing value is replaced. |
| `from` | field name | yes | Source field. |

### rename

As `copy`, and `from` is removed afterwards. If `from` is missing, `field`
is set to `null`.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | New field name. |
| `from` | field name | yes | Old field name. |

### map

Replaces the value of `field` by `values[value]`. Values are compared as
strings: `5` and `'5'` are the same, `true` is `'1'` and `false` is `'0'`.
A value without mapping is kept, or replaced by `otherwise` if that key is
given. A field that is missing, `null` or not scalar is not mapped; with
`otherwise`, it gets that value.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Field to map. |
| `values` | map of value => value | yes | The mapping. Must not be empty. The new values must be scalar or `null`. |
| `otherwise` | value | no | Value for values without mapping. `otherwise: null` sets them to `null`. |

### remove

Removes fields. A name with dots is a path into nested arrays; `*` stands
for every element of an array, e.g. `address.street` or
`children.*.hidden`. If the record has a field whose name is the whole
path, e.g. `address.street`, that field is removed instead. Missing fields
and paths are ignored.

| Key | Type | Required | Description |
|---|---|---|---|
| `fields` | list of field names or paths | yes | The fields to remove. |

### trim

Removes whitespace at the start and the end of a string in `field`. Other
values are not changed.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Field to trim. |

### wrap

If `field` holds a scalar value that is not `''`, it becomes `prefix` .
value . `suffix`. `true` is written as `1`, `false` as `0`. Empty, missing
and non-scalar values are not changed.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Field to wrap. |
| `prefix` | string | no | Text before the value. Default `''`. |
| `suffix` | string | no | Text after the value. Default `''`. |

### join

`field` gets the scalar, non-empty values of the fields in `from`, joined
by `separator`. Missing, empty and non-scalar values are left out. If no
value is left, `field` is set to `''`.

| Key | Type | Required | Description |
|---|---|---|---|
| `field` | field name | yes | Target field. |
| `from` | list of field names | yes | Fields to join, in order. |
| `separator` | string | no | Text between the values. Default `' '` (one space). |

### Condition `when`

A rule with `when` is only applied if the condition matches. The condition
has the key `field` and exactly one test:

| Test | Type | Matches if |
|---|---|---|
| `equals` | value | The value of `field` is `equals`, compared as strings as in `map`. `equals: null` matches a missing field and `null`, nothing else. |
| `in` | list of values | The value of `field` is one of the values, compared as in `equals`. An empty list never matches. |
| `empty` | bool | `empty: true` matches if the field is empty (missing, `null` or `''`); `empty: false` matches otherwise. |

## Simple example

```yaml
preProcessors:
  10:
    class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
    config:
      rules:
        - rule: fallback
          field: teaser
          from: [abstract]
        - rule: rename
          from: headline
          field: title
```

`['headline' => 'News', 'teaser' => '', 'abstract' => 'Short']` becomes
`['teaser' => 'Short', 'abstract' => 'Short', 'title' => 'News']`.

## Complex example

Contacts from a CSV file are prepared for a table. The rules trim the
e-mail address, build the name, map the salutation codes, set a default
country, mark the website with its scheme only if it has none, remove
helper fields, and map the category to a record type for partners and
resellers:

```yaml
import:
  tasks:
    contacts:
      source:
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor
          config:
            rules:
              - rule: trim
                field: email
              - rule: join
                field: name
                from: [first_name, last_name]
              - rule: map
                field: gender
                values:
                  1: m
                  2: f
                otherwise: ''
              - rule: default
                field: country
                value: DE
              - rule: copy
                field: www
                from: website
              - rule: wrap
                field: www
                prefix: 'https://'
                when:
                  field: website_has_scheme
                  equals: 0
              - rule: map
                field: type
                values:
                  partner: 2
                otherwise: 1
                when:
                  field: category
                  in: [partner, reseller]
              - rule: remove
                fields: [first_name, last_name, website, website_has_scheme, internal.notes]
      target:
        class: CPSIT\ImportExportCore\Dbal\DataTargetDBAL
        config:
          table: contacts
          key: [email]
          idField: ''
```

Record before and after:

```php
['email' => ' ann@example.org ', 'first_name' => 'Ann', 'last_name' => 'Lee', 'gender' => '2', 'country' => '', 'website' => 'example.org', 'website_has_scheme' => '0', 'category' => 'reseller', 'type' => 'reseller']
['email' => 'ann@example.org', 'gender' => 'f', 'country' => 'DE', 'category' => 'reseller', 'type' => 1, 'name' => 'Ann Lee', 'www' => 'https://example.org']
```

The rule `map` for `type` is applied only to partners and resellers;
`reseller` has no mapping, so it gets `otherwise`. The path `internal.notes`
is ignored because the record has no field `internal`.

See the options in the generated
[reference](../../Components.md#valuerulespreprocessor).
