# ValidateXMLPreProcessor

`CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor`

Identifier: `processor.validate-xml@1`

Role: pre-processor (key `preProcessors` in the task)

Checks that fields of a record hold well-formed XML and, with `schema`, that
the XML is valid against an XML schema (XSD).

A field is valid if it holds a string or a `DOMDocument` with XML, and libxml
reports no error or warning for it. A warning, e.g. for a namespace URI that
is not absolute, makes the field invalid like an error. This differs from
the check of the schema itself, which ignores warnings of libxml. A missing
field, an empty string (also only whitespace) or a value of another type is
invalid.

The fields are checked in the configured order. At the first invalid field,
the record gets the field `xmlValidationFailed` with the value `true`, and the
remaining fields are not checked. The record is passed on in any case; a
condition on `xmlValidationFailed` can leave it out of later components.

Each error or warning of the XML parser or the schema validation is logged:

| Code | Type | Title | Text | When |
|---|---|---|---|---|
| 1646304431 | error | Validation Error | XML is invalid | An error or warning of libxml for the XML of a field. The additional information names the field, the record ID (from `identifier`), the libxml code and level, the message, line and column. |

The text of the message is followed by a line `Message ID 1646304431 in
component CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor`. No
message is logged for a missing or empty field.

The schema is loaded and checked once per task, when the first record is
processed. Schemas it names in `xs:include`, `xs:import`, `xs:redefine` or
`xs:override` are loaded with the same resource loader, relative to the
location of the naming schema.
Absolute paths and locations with a scheme or prefix (e.g. `https://`,
`EXT:`) are passed to the resource loader unchanged; the default loader
rejects them. A relative location with a colon has to start with `./`
(`./v1:types.xsd`). Under a schema loaded from a URL, other locations are
paths on its host; only a full URL leaves that host. A schema may include at most 100 schema documents,
including itself. libxml loads no other files or URLs, so external entities
and external DTDs in the records are not loaded.

## When to use

* Records hold XML, e.g. from an API or a text field, and only well-formed or
  schema-valid XML may reach the target.
* Before a converter that parses the XML of a field.

## Requirements

* PHP extensions `libxml` and `dom`.
* The default resource loader (`FileResourceLoader`) reads schema files
  relative to the working directory. For `schema.url`, the application has to
  pass a loader that supports URLs, e.g. `HttpResourceLoader`, as constructor
  argument.
* The allowed file types of schema files are passed as constructor argument.
  Default: `xsd`. Executable files are never allowed.

## Options

<!-- generated:options processor.validate-xml@1 -->

- `fields` (list of strings or string, required): Fields to check, in order: a list of strings or a comma-separated string with at least one name.
- `identifier` (string, default `uid`, not empty): Field with the ID of the record, used in the messages.
- `schema` (map): The XML schema: `{file: ...}` or `{url: ...}`, exactly one of both, passed to the resource loader; with the default loader, a path relative to the working directory. Without `schema`, only well-formedness is checked.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

Errors when the first record is processed:

| Exception | Code | When |
|---|---|---|
| `InvalidConfigurationException` | 1795200801 | A schema file has a type that is not allowed. |
| `MissingResourceException` | 1646301113 | The schema, or a schema it includes, cannot be loaded or is empty. |
| `ParseException` | 1795200903 | The schema is not a valid XML schema, has an empty `schemaLocation` or includes more than 100 schemas. |

## Simple example

Checks that `bodytext` holds well-formed XML:

```yaml
preProcessors:
  10:
    component: processor.validate-xml@1
    config:
      fields: bodytext
```

```php
// before
['uid' => 4, 'bodytext' => '<p>Text</b>']
// after
['uid' => 4, 'bodytext' => '<p>Text</b>', 'xmlValidationFailed' => true]
```

## Complex example

Records from a CSV file hold an XML document in `payload` and in `metadata`.
Both are validated against a schema, and the record ID in the messages is
taken from `orderId`. For invalid records, the pre-processor with key 20 is
disabled, so they get no `status`. The records are written in any case:

```yaml
import:
  tasks:
    orders:
      source:
        component: source.csv@1
        config:
          file: var/import/orders.csv
      preProcessors:
        10:
          component: processor.validate-xml@1
          config:
            fields: [payload, metadata]
            identifier: orderId
            schema:
              file: config/schema/order.xsd
        20:
          component: processor.set-values@1
          config:
            values:
              status: imported
            disable:
              expression: "record['xmlValidationFailed'] ?? false"
      target:
        component: target.csv@1
        config:
          file: var/export/orders.csv
          fields: [orderId, status]
```

See also the generated
[reference](../../Components.md#validatexmlpreprocessor).
