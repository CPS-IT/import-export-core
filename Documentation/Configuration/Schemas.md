# JSON schemas of the components

The options of each core component are described by a JSON Schema (draft
2020-12) in `Resources/Schema/`. The schemas are the language-neutral
contract of the component identifiers: an application, a control plane or
an editor can check a configuration without loading PHP classes.

The schemas are shipped with the package. The components check their
configuration themselves (`isConfigurationValid()`) when a task is created.
An application can also let the core validate the configurations against
the schemas when tasks are created (see
[Validation at runtime](#validation-at-runtime)); this is off by default.

## Files

| File | `$id` | Content |
|---|---|---|
| `common.v1.json` | `urn:cpsit:import-export:common:v1` | shared definitions: table and column names, connection, `where`, field lists, file locations, CSV characters, `disable` |
| `components/<identifier>.base.json` | `urn:cpsit:import-export:component:<identifier>.base` | base schema: the options of the component, open for further options |
| `components/<identifier>.json` | `urn:cpsit:import-export:component:<identifier>` | closed schema: the base schema and no other options |

`<identifier>` is the component identifier, e.g. `processor.set-values@1`.
Identifiers end with the version (`@1`), so the suffix `.base` of a base
schema cannot be confused with an identifier.

A schema describes the `config` map of a component, not the whole component
entry. The keys around it (`class`, `component`, `identifier`) are the same
for all components and belong to the configuration of the task. The option
`disable` is part of the schemas of filters, pre-processors and finishers,
since it is read from `config`. Sources and targets have no `disable`.

The base schema has a `title`, a `description`, the options with `default`
values and descriptions, and `examples` of valid configurations. The
options and examples in the reference [Components.md](Components.md) are
generated from it (`composer docs:reference`).

## Closed and base schema

The closed schema is the base schema plus `unevaluatedProperties: false`:

```json
{
    "$schema": "https://json-schema.org/draft/2020-12/schema",
    "$id": "urn:cpsit:import-export:component:processor.set-values@1",
    "$ref": "urn:cpsit:import-export:component:processor.set-values@1.base",
    "unevaluatedProperties": false
}
```

Use the closed schema to check a configuration of the core component: an
unknown option, e.g. a misspelled one, is an error. The components
themselves ignore unknown options.

Only the top level of a base schema is open. Nested maps, e.g. the rules of
`processor.value-rules@1` or `schema` of `processor.validate-xml@1`, allow
no other keys in both schemas.

## Wrapping a base schema in an application

An application that adds options to a core component, or annotations of its
own, references the base schema and closes its wrapper:

```json
{
    "$schema": "https://json-schema.org/draft/2020-12/schema",
    "$id": "urn:acme:component:processor.set-values@1",
    "$ref": "urn:cpsit:import-export:component:processor.set-values@1.base",
    "properties": {
        "label": {"type": "string"}
    },
    "unevaluatedProperties": false
}
```

`unevaluatedProperties` sees the options of the referenced base schema, so
the wrapper accepts them and its own options, and nothing else. With
`additionalProperties: false` instead, the options of the base schema would
be rejected. Do not wrap the closed schema: it rejects the options of the
wrapper.

An application that changes the type of an option, e.g. `file` as a map,
needs its own copy of the schema.

## Options set to null

A schema describes the complete `config` map, after all configuration files
are merged. An option at the top level of `config` that is set to `~`
(`null`), e.g. by a later file to remove it, counts as not set. Validators
drop such keys before validating; the schemas do not accept `null` for
options.

`null` keeps its meaning where it is a value: in `where` (`IS NULL`), in
`values` of `processor.set-values@1`, and in `value`, `otherwise` and
`equals` of `processor.value-rules@1`. In the map `schema` of
`processor.validate-xml@1` and `finisher.validate-xml@1`, `file: ~` or
`url: ~` counts as not set as well, so a later file can switch between them.

Known exceptions: the components still reject `null` for `filter` and
`timezone` of `source.database@1` and for `fields` of `source.csv@1` and
`target.csv@1` ([#182](https://github.com/CPS-IT/import-export-core/issues/182)).

## The option `disable`

The definition of `disable` in `common.v1.json` follows the condition
evaluator of the core (`ConditionEvaluator`): `true`, `1`, `'1'`,
`{expression: ...}` and `{if: {result: {hasMessage: ...}}}`. An application
that uses an evaluator of its own with other forms needs its own copy of the
schemas that contain `disable`.

## Validation at runtime

With opis/json-schema installed, the component factory can validate the
`config` map of each component against its schema when a task is created:

```bash
composer require opis/json-schema
```

```php
use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\DependencyInjection\CoreServices;

$container = ContainerFactory::create(CoreServices::enableConfigurationValidation(...));
```

Applications with an own Symfony container call
`CoreServices::enableConfigurationValidation($container)` after
`CoreServices::configure($container)`. Without a container, pass the
validator to the factory:

```php
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Schema\JsonSchemaConfigurationValidator;

$componentFactory = new ComponentFactory($registry, $instantiator, new JsonSchemaConfigurationValidator());
```

The validation is opt-in. Installing opis/json-schema, e.g. as a dependency
of another package, does not change the behaviour of an application: the
closed schemas reject unknown options, which the components themselves
ignore, so enabling the validation can make existing configurations fail.

A configuration that violates the schema fails the creation of the task
with an `InvalidConfigurationException`
(`ComponentFactory::SCHEMA_VIOLATION_EXCEPTION_CODE`, 1796136001). The
message names the task, the identifier and class of the component, and the
path of each invalid option:

```text
Invalid configuration of component "processor.set-values@1" (class "CPSIT\ImportExportCore\Processor\SetValuesPreProcessor") in task "news": config.values.a: The data (array) must match the type: string, number, boolean, null. config: Unknown option: "valuez".
```

Rules:

* The schema is looked up by identifier. A component named by an
  identifier in `class` or `component` uses that identifier. A component
  named by a short name, a class name or not named (the default class of a
  role) uses the identifier registered for its class
  (`ComponentIdentifierRegistryInterface::identifierOf()`). If the class is
  registered under several identifiers, `identifierOf()` prefers one that
  is not deprecated, then the highest major version.
* A component that replaces a core component (`replace()`, or
  `#[AsComponent(..., replace: true)]`) is validated against the schema of
  the identifier it replaces. If it has more options, register a
  [wrapper of the base schema](#wrapping-a-base-schema-in-an-application)
  and map it to the identifier with `setComponentSchema()` (see
  [Schemas of other components](#schemas-of-other-components)). The
  replaced core class, named by its class name, is no longer registered
  under the identifier and is not validated.
* Components without an identifier, and identifiers without a registered
  schema, e.g. of third-party components, are not validated. There is no
  notice for them.
* Options at the top level of `config` set to `null` count as not set and
  are dropped before validation (see [Options set to null](#options-set-to-null)).
  The components named there still reject `null` after the validation.
* The configuration is a PHP array, so empty maps and empty lists cannot be
  told apart. An empty array is validated as a map, and as a list where the
  schema rejects a map. If both are rejected, the errors of the list are
  reported, unless only the list has the wrong type.
* The rules of the components that the schemas do not express (see
  [What the schemas do not check](#what-the-schemas-do-not-check)) are still
  checked by the components.
* The schema files are read once and kept by the validator for the run:
  when the first configuration is validated, or earlier by
  `setComponentSchema()`.

### Schemas of other components

The validator finds schemas in a `ComponentSchemaRegistry`. It contains the
schemas of the core; further files are registered by their `$id`:

| Method | Registers |
|---|---|
| `addDirectory($directory)` | all `*.json` files in the directory and its subdirectories |
| `addFile($file)` | one file, e.g. definitions referenced by other schemas |
| `addComponentSchema($identifier, $file)` | one file as the schema of an identifier |
| `setComponentSchema($identifier, $id)` | the registered schema with the `$id` as the schema of an identifier |

A file whose `$id` is `urn:cpsit:import-export:component:<identifier>` is
the schema of that identifier, as for the core. Other packages should use
`$id`s of their own and map them with `addComponentSchema()` or
`setComponentSchema()`. A later registration of an `$id` or an identifier
replaces an earlier one, so an application can replace the schema of a core
identifier, e.g. with a [wrapper of the base schema](#wrapping-a-base-schema-in-an-application)
when it replaces the component with a class that has more options.

In the container, add the method calls to the definition of the registry:

```php
use CPSIT\ImportExportCore\Schema\ComponentSchemaRegistry;

CoreServices::enableConfigurationValidation($container);
$container->getDefinition(ComponentSchemaRegistry::class)
    ->addMethodCall('addFile', [__DIR__ . '/../Resources/Schema/common.json'])
    ->addMethodCall('addComponentSchema', ['processor.acme.prefix@1', __DIR__ . '/../Resources/Schema/processor.acme.prefix@1.json']);
```

Schemas must be registered before the first validation. An identifier
mapped to an `$id` that is not registered fails the creation of the task
with an `InvalidConfigurationException`
(`JsonSchemaConfigurationValidator::INVALID_SCHEMA_EXCEPTION_CODE`,
1796136005).

## Validators

The core uses opis/json-schema for the
[validation at runtime](#validation-at-runtime). Other validators work as
well. The schemas use `$ref` across files with URN identifiers. A validator has to
map these identifiers to the files, e.g. with
[opis/json-schema](https://opis.io/json-schema/):

```php
$validator = new \Opis\JsonSchema\CompliantValidator();
foreach ([...glob($dir . '/*.json'), ...glob($dir . '/components/*.json')] as $file) {
    $id = json_decode(file_get_contents($file))->{'$id'};
    $validator->resolver()->registerFile($id, $file);
}
// top-level options set to null count as not set
foreach (get_object_vars($configuration) as $key => $value) {
    if ($value === null) {
        unset($configuration->$key);
    }
}
$result = $validator->validate($configuration, 'urn:cpsit:import-export:component:processor.set-values@1');
```

Use `CompliantValidator`: the default `Validator` of opis/json-schema
inserts `default` values into the data, which the closed schemas then reject
as unevaluated options.

The configuration must be decoded as objects (`json_decode($json)`,
`Yaml::PARSE_OBJECT_FOR_MAP`), so that an empty map stays a map. Write empty
maps as `{}` in YAML: PHP treats `[]` and `{}` alike, the schemas do not.

## What the schemas do not check

Some rules of the components cannot be expressed in JSON Schema. They are
named in the description of the schema, e.g.:

* `source.database@1`: `cursorField` must be one of `fields`; `timezone`
  must be a time zone known to PHP; `filter` may be nested at most 8 levels.
* `source.xml@1`: the prefix of `element` must be defined in `namespaces`.
* `target.database@1`: in mode `update-only`, `key` must be `[idField]` if
  given, and `targetIdField` must differ from `idField`.
* `processor.evaluate-expressions@1`: the syntax of the expressions.
* `source.csv@1`, `target.csv@1`: names in a comma-separated `fields` must
  be unique.
* Integer options such as `limit` and `pageSize`: JSON Schema accepts `1.0`
  as integer, the components accept only integers (`1`).
* File types of `file`: they can be changed by the application.

In some places the schemas are stricter than the components: unknown keys in
nested maps, other letter case of a CSV `encoding`, values other than
booleans for the options of `processor.clean@1`, and values of `disable`
that the condition evaluator treats as "not disabled" (e.g. `'yes'`) are
accepted by the components, but not by the schemas.

## Editors

The YAML language server (used e.g. by the YAML extension of VS Code)
supports JSON Schema 2020-12, including `unevaluatedProperties`, since
version 1.20.0. It loads `$ref`s by file path or URL, though, not by URN.
The plan is to generate bundled schemas for editors: per component the
closed schema with the base schema and `common.v1.json` inlined
([#184](https://github.com/CPS-IT/import-export-core/issues/184)). Support
in PhpStorm has not been checked.
