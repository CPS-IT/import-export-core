# ValueRulesPreProcessor

`CPSIT\ImportExportCore\Processor\ValueRulesPreProcessor`

Identifier: `processor.value-rules@1`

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

<!-- generated:options processor.value-rules@1 -->

- `rules` (list of maps, required, not empty): The rules, in order. A list (`- rule: ...`), not a map.
  - `rule` (string, required): Type of the rule; it defines the other keys. Values: `fallback`, `default`, `copy`, `rename`, `map`, `remove`, `trim`, `wrap`, `join`.
  - with `rule: fallback`: If `field` is empty, it gets the first non-empty value of the fields `from`.
    - `field` (string, required, not empty): Field to fill.
    - `from` (list of strings, required, not empty): Fields to take the value from, in order. Also for one field, a list is needed, e.g. `from: [abstract]`.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
      - `field` (string, required, not empty): Field whose value is tested.
      - `equals` (string, number, boolean or null): The value of `field` is `equals`, compared as strings as in `map`. `null` matches a missing field and `null`, nothing else.
      - `in` (list of strings, numbers, booleans or null): The value of `field` is one of the values, compared as in `equals`. An empty list never matches.
      - `empty` (boolean): `true`: the field is missing, `null` or `''`; `false`: otherwise.
  - with `rule: default`: If `field` is empty, it gets `value`.
    - `field` (string, required, not empty): Field to fill.
    - `value` (string, number, boolean or null, required): The default value.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: copy`: `field` gets the value of `from`; an existing value is replaced. If `from` is missing, `field` is set to `null`.
    - `field` (string, required, not empty): Target field.
    - `from` (string, required, not empty): Source field.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: rename`: `field` gets the value of `from`, and `from` is removed. If `from` is missing, `field` is set to `null`.
    - `field` (string, required, not empty): New field name.
    - `from` (string, required, not empty): Old field name.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: map`: `field` gets `values[current value]`, compared as strings (`5` and `'5'` are the same, `true` is `'1'`). Unmapped values are kept, or replaced by `otherwise` if it is given.
    - `field` (string, required, not empty): Field to map.
    - `values` (map, required, not empty): The mapping, value => new value. The new values must be scalar or `null`.
    - `otherwise` (string, number, boolean or null): Value for values without mapping; `otherwise: null` sets them to `null`.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: remove`: The fields `fields` are removed. A name with dots is a path into nested arrays, `*` stands for every element of an array (a list or a map), e.g. `address.street` or `children.*.hidden`; a field whose name is the whole path is removed instead.
    - `fields` (list of strings, required, not empty): The fields or paths to remove.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: trim`: Whitespace around the string in `field` is removed.
    - `field` (string, required, not empty): Field to trim.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: wrap`: A scalar value of `field` that is not `''` gets `prefix` before and `suffix` after it. `'0'` is not empty and is wrapped; `true` is wrapped as `1`, `false` as `0`.
    - `field` (string, required, not empty): Field to wrap.
    - `prefix` (string, default `''`): Text before the value.
    - `suffix` (string, default `''`): Text after the value.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
  - with `rule: join`: `field` gets the non-empty values of the fields `from`, joined by `separator`.
    - `field` (string, required, not empty): Target field.
    - `from` (list of strings, required, not empty): Fields to join, in order.
    - `separator` (string, default `' '`): Text between the values.
    - `when` (map, exactly 2 keys): The rule applies only if the condition holds: `field` and exactly one of `equals`, `in` or `empty`.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

Each rule is a map with the key `rule` (the name of the rule), the keys of
the rule and optionally `when`. Unknown rule names and unknown keys are not
allowed. An invalid configuration throws an `InvalidConfigurationException`
(code 1451659793) when the task is created.

## Rules

### fallback

If `field` is empty, it gets the first non-empty value of the fields in
`from`. If all are empty, `field` is not changed.

### default

If `field` is empty, it gets `value`.

### copy

`field` gets the value of `from`. If `from` is missing, `field` is set to
`null`.

### rename

As `copy`, and `from` is removed afterwards. If `from` is missing, `field`
is set to `null`.

### map

Replaces the value of `field` by `values[value]`. Values are compared as
strings: `5` and `'5'` are the same, `true` is `'1'` and `false` is `'0'`.
A value without mapping is kept, or replaced by `otherwise` if that key is
given. A field that is missing, `null` or not scalar is not mapped; with
`otherwise`, it gets that value.

### remove

Removes fields. A name with dots is a path into nested arrays; `*` stands
for every element of an array, e.g. `address.street` or
`children.*.hidden`. This applies to every array, not only to lists: in a
map with keys, `*` stands for every value. If the record has a field whose
name is the whole path, e.g. `address.street`, that field is removed
instead. Missing fields and paths are ignored.

### trim

Removes whitespace at the start and the end of a string in `field`. Other
values are not changed.

### wrap

If `field` holds a scalar value that is not `''`, it becomes `prefix` .
value . `suffix`. `true` is written as `1`, `false` as `0`. Empty, missing
and non-scalar values are not changed.

### join

`field` gets the scalar, non-empty values of the fields in `from`, joined
by `separator`. Missing, empty and non-scalar values are left out. If no
value is left, `field` is set to `''`.

### Condition `when`

A rule with `when` is only applied if the condition matches. The condition
has the key `field` and exactly one test, `equals`, `in` or `empty`, see
the options above.

## Simple example

```yaml
preProcessors:
  10:
    component: processor.value-rules@1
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
        component: source.csv@1
        config:
          file: var/import/contacts.csv
          delimiter: ';'
      preProcessors:
        10:
          component: processor.value-rules@1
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
        component: target.database@1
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

See also the generated
[reference](../../Components.md#valuerulespreprocessor).
