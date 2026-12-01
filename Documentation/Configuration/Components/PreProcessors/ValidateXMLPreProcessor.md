# ValidateXMLPreProcessor

`CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor`

Role: pre-processor (key `preProcessors` in the task)

Checks that fields of a record hold well-formed XML and, with `schema`, that
the XML is valid against an XML schema (XSD).

A field is valid if it holds a string or a `DOMDocument` with XML, and libxml
reports no error or warning for it. A missing field, an empty string (also
only whitespace) or a value of another type is invalid.

The fields are checked in the configured order. At the first invalid field,
the record gets the field `xmlValidationFailed` with the value `true`, and the
remaining fields are not checked. The record is passed on in any case; a
condition on `xmlValidationFailed` can leave it out of later components.

Each error of the XML parser or the schema validation is logged:

| Code | Type | When |
|---|---|---|
| 1646304431 | error | An error in the XML of a field. The additional information names the field, the record ID (from `identifier`), the libxml code and level, the message, line and column. |

No message is logged for a missing or empty field.

The schema is loaded and checked once per task, when the first record is
processed. Schemas it names in `xs:include`, `xs:import`, `xs:redefine` or
`xs:override` are loaded with the same resource loader, relative to the
location of the naming schema. With the default loader, absolute paths and
URLs are not allowed. A schema may include at most 100 schema documents,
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

| Name | Type | Default | Required | Description |
|---|---|---|---|---|
| `fields` | list or comma-separated string | | yes | Fields to check. Must contain at least one name. |
| `identifier` | string | `uid` | no | Field with the ID of the record, used in the messages. Must not be empty. |
| `schema` | map | | no | The XML schema: `{file: ...}` or `{url: ...}`, exactly one of both. Without `schema`, only well-formedness is checked. |
| `disable` | bool or condition | | no | Disables the pre-processor, see [Disabling components](../../README.md#disabling-components). |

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
    class: CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor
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
        class: CPSIT\ImportExportCore\File\DataSourceCSV
        config:
          file: var/import/orders.csv
      preProcessors:
        10:
          class: CPSIT\ImportExportCore\Processor\ValidateXMLPreProcessor
          config:
            fields: [payload, metadata]
            identifier: orderId
            schema:
              file: config/schema/order.xsd
        20:
          class: CPSIT\ImportExportCore\Processor\SetValuesPreProcessor
          config:
            values:
              status: imported
            disable:
              expression: "record['xmlValidationFailed'] ?? false"
      target:
        class: CPSIT\ImportExportCore\File\DataTargetCSV
        config:
          file: var/export/orders.csv
          fields: [orderId, status]
```

See the options in the generated
[reference](../../Components.md#validatexmlpreprocessor).
