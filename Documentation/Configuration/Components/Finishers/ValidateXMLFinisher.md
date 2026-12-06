# ValidateXMLFinisher

`CPSIT\ImportExportCore\File\ValidateXMLFinisher`

Identifier: `finisher.validate-xml@1`

Role: finisher (key `finishers` in the task)

Checks after the task that an XML file is well-formed and, with `schema`,
valid against an XML schema (XSD). Usually this is the file written by the
target of the same task.

The file is read element by element (`XMLReader`), so large files are not
held in memory. A DTD in the file is not used for validation, and libxml
loads no external entities or DTDs.

The finisher reports the result as a message and does not stop the task or
change the file, see [Messages and errors](#messages-and-errors).

The schema is loaded and checked before the file is read. Schemas it names
in `xs:include`, `xs:import`, `xs:redefine` or `xs:override` are loaded with
the same resource loader, relative to the location of the naming schema.
Absolute paths and locations with a scheme or prefix (e.g. `https://`,
`EXT:`) are passed to the resource loader unchanged; the default loader
rejects them. A relative location with a colon has to start with `./`
(`./v1:types.xsd`). Under a schema loaded from a URL, other locations are
paths on its host; only a full URL leaves that host. A
schema may include at most 100 schema documents, including itself.

## When to use

* An export writes an XML file that a third party reads, and the file must
  follow an agreed schema.
* An XML file is checked before another task or an application reads it.
  Configurations can react to the message codes, e.g. a later component with
  `disable: {if: {result: {hasMessage: '1508776068'}}}`.

## Requirements

* PHP extensions `dom`, `libxml` and `xmlreader`.
* The default resource loader (`FileResourceLoader`) reads files relative to
  the working directory. For `url`, the application has to pass a loader
  that supports URLs, e.g. `HttpResourceLoader`, as constructor argument.
* The allowed file types are passed as constructor arguments. Defaults:
  `xml` for `file`, `xsd` for schema files. Executable files are never
  allowed.

## Options

<!-- generated:options finisher.validate-xml@1 -->

- `file` (string): Location of the file, passed to the resource loader of the application. With the default loader, a path relative to the working directory. Must not be empty.
- `url` (string): URL of the file. Requires a resource loader that supports URLs, e.g. `HttpResourceLoader`. Must not be empty.
- `schema` (map): An XML schema (XSD): `{file: ...}` or `{url: ...}`, exactly one of both. `null` counts as not set, so that a later configuration file can switch from `file` to `url` or back. Schemas it includes or imports are loaded with the same resource loader, relative to the including schema. Schema files must have an allowed file type, by default `xsd`.
- `disable` (boolean, integer or string, or map): Disables the component: `true`, `1` or `'1'` always; `{expression: ...}` if the expression (Symfony ExpressionLanguage, variables `record` and `result`) is true; `{if: {result: {hasMessage: '1234,5678'}}}` if the result has a message with one of the IDs. With both `expression` and `if`, the component is disabled if one of them applies. `false`, `0` and `'0'` do not disable it. A disabled component is skipped for the current record only.

Exactly one of `file` and `url` is required.

<!-- /generated:options -->

See [Disabling components](../../README.md#disabling-components) for
`disable`.

An invalid configuration throws an `InvalidConfigurationException` (code
1451659793) when the task is created.

## Messages and errors

Messages:

| Code | Type | Title | Text | When |
|---|---|---|---|---|
| 1508914030 | notice | Validation succeeded | XML is valid. | The file is valid. |
| 1508776068 | notice | Validation failed | XML is invalid. There was 1 error. / XML is invalid. There were *n* errors. | The file is not valid. The errors (line, column, text) are in the additional information. |
| 1508914547 | error | Empty resource | Could not load resource or resource empty | The file cannot be loaded or is empty. The location of the file is in the additional information. |

Each text is followed by a line `Message ID <code> in component
CPSIT\ImportExportCore\File\ValidateXMLFinisher`.

Errors while the finisher runs:

| Exception | Code | When |
|---|---|---|
| `InvalidConfigurationException` | 1795200801 | `file` or a schema file has a type that is not allowed. |
| `MissingResourceException` | 1795200901 | The schema, or a schema it includes, cannot be loaded or is empty. |
| `ParseException` | 1795200904 | The schema is not a valid XML schema, has an empty `schemaLocation` or includes more than 100 schemas. |

A missing or empty XML file is not an exception; it is reported as error
1508914547.

## Simple example

Checks that the exported file is well-formed:

```yaml
finishers:
  10:
    component: finisher.validate-xml@1
    config:
      file: var/export/news.xml
```

## Complex example

An import task reads a delivered XML file and writes the products into a
table. After the import, the finisher checks the same file against a schema
that includes further schema files from the same directory. The result tells
the application whether the delivered file followed the schema (message
1508776068), even if the records could be read. The finisher is disabled if
the source returned no records:

```yaml
import:
  tasks:
    products:
      label: Products
      source:
        component: source.xml@1
        config:
          file: var/import/catalog.xml
          element: product
          recordNumberField: position
      target:
        component: target.database@1
        config:
          table: products
          key: [position]
          idField: ''
      finishers:
        10:
          component: finisher.validate-xml@1
          config:
            file: var/import/catalog.xml
            schema:
              file: config/schema/catalog.xsd
            disable:
              expression: "result.getRead() == 0"
```

See also the generated
[reference](../../Components.md#validatexmlfinisher).
