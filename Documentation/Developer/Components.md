# Writing components

A component is a class implementing one of the pipeline interfaces. The
processor calls it for each record or once per task (see
[Processing](Processing.md#order-of-processing)).

| Role | Interface | Method |
|---|---|---|
| initializer | `Pipeline\InitializerInterface` | `initialize(TaskContext $context): void` |
| data source | `Persistence\DataSourceInterface` | `getRecords(array $configuration): iterable` |
| filter | `Pipeline\FilterInterface` | `accepts(array $record): bool` |
| filter after pre-processing | `Pipeline\ProcessedRecordFilterInterface` | `acceptsProcessed(array $record, array $sourceRecord): bool` |
| pre-processor | `Pipeline\PreProcessorInterface` | `process(array $record): array` |
| converter | `Pipeline\ConverterInterface` | `convert(array $record): mixed` |
| post-processor | `Pipeline\PostProcessorInterface` | `process(mixed $convertedRecord, array $record): mixed` |
| data target | `Persistence\DataTargetInterface` | `persist(array\|object $object, ?array $configuration = null)`, `persistAll(mixed $result = null, ?array $configuration = null)` |
| finisher | `Pipeline\FinisherInterface` | `finish(TaskContext $context): void` |

Namespaces are relative to `CPSIT\ImportExportCore\`. Components return
values; they do not change their arguments. The interfaces in
`Component\` (e.g. `Component\PreProcessor\PreProcessorInterface`) are
deprecated, see [Legacy components](Legacy.md).

Sources and targets have optional interfaces, see
[Persistence](Persistence.md).

## Configuration

A component with options implements `ConfigurableInterface`, usually with
`ConfigurableTrait`. It receives its configuration once, when it is created.
`setConfiguration()` throws an `InvalidConfigurationException` if
`isConfigurationValid()` returns false, so an invalid configuration is found
when the task is created, not while records are processed.

```php
<?php

declare(strict_types=1);

namespace Vendor\Package\Processor;

use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Adds a prefix to the value of a field.
 *
 * Configuration:
 *
 * - `field` (string, required): the field
 * - `prefix` (string, default ''): the prefix
 */
final class PrefixPreProcessor implements PreProcessorInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public function isConfigurationValid(array $configuration): bool
    {
        return isset($configuration['field']) && \is_string($configuration['field'])
            && \is_string($configuration['prefix'] ?? '');
    }

    public function process(array $record): array
    {
        $field = $this->configuration['field'];
        if (isset($record[$field]) && \is_string($record[$field])) {
            $record[$field] = ($this->configuration['prefix'] ?? '') . $record[$field];
        }

        return $record;
    }
}
```

`isConfigurationValid([])` is also called for components configured without
`config`. If the component cannot work without options, it returns false.

The option `disable` is evaluated by the processor; the component does not
need to accept or check it. `isConfigurationValid()` must not reject unknown
keys for that reason. See [Conditions](Conditions.md).

## Documenting options

The options of a component are described by a JSON schema per component
identifier, `<identifier>.base.json` with a closed `<identifier>.json` (see
[JSON schemas of the components](../Configuration/Schemas.md)): type,
`required`, `default`, `enum` and a `description` per option, and `examples`
of the whole `config` map. The class docblock describes the behaviour: what
the component does, messages, exceptions and requirements. It has no list
of options (see
[decision 1](../Decisions/0001-documentation.md#amendment-options-from-the-schemas)).

A component of another package can ship its schema as well. Applications
that validate configurations at runtime register it with the
`ComponentSchemaRegistry` (see
[Schemas of other components](../Configuration/Schemas.md#schemas-of-other-components));
without a registered schema, the component is not validated.

The reference [Configuration/Components.md](../Configuration/Components.md)
is generated for the components of the core from their schemas (options and
examples) and docblocks (behaviour):

```bash
composer docs:reference
```

The reference shows per option the type, `required` or `default`, `enum` or
`const`, `minItems`, `maxItems`, `minProperties`, `maxProperties`,
`minLength` and `maxLength` (as "not empty", "at least N", "at most N" or
"exactly N"), `minimum` and `maximum`, the `description` and `examples`, and
the options of nested maps and lists defined in the component schema itself. Groups of
`oneOf` with one `required` option each become "Exactly one of ... is
required". The reference does not show these keywords, so a rule expressed
by them must also be stated in the `description` of the option:

* `if`/`then`/`else` (except `allOf` items whose `if` tests one constant,
  shown as variants such as the rules of `processor.value-rules@1`) and
  `not`
* `contains`, `propertyNames`, `patternProperties`, `pattern`,
  `exclusiveMinimum`, `exclusiveMaximum` and `uniqueItems`, e.g. a `pattern`
  that only requires a character other than whitespace
* `oneOf` groups other than the groups of `required` above
* `anyOf`/`oneOf` branches written inline instead of as `$ref` to a
  definition; only their types are shown
* the top-level `description` of the schema; the reference takes the
  behaviour from the class docblock
* the nested options of shared definitions in `common.v1.json`; only their
  description is shown

The core schemas do not use `dependentSchemas`: with the
`unevaluatedProperties: false` of a closed schema, Ajv reports every option
as unevaluated when the dependent schema does not apply
([#203](https://github.com/CPS-IT/import-export-core/issues/203)). Use an
`if`/`then` item in `allOf` instead.

The pages in [Configuration/Components/](../Configuration/Components/README.md)
are written by hand, except for the list of options: `composer
docs:reference` fills a block of each page with the options of one
identifier, rendered as in the reference. The block is marked by two lines
that must each start a line; inside fenced code blocks they are ignored. The
content between them is replaced on every run:

```markdown
## Options

<!-- generated:options processor.set-values@1 -->
<!-- /generated:options -->

Text written by hand, e.g. about errors.
```

The command fails if the directory of the pages is missing, or if a page
has no block, a block without end, an end without block, a block in a
block, a block without identifier, a block whose identifier has no schema
or a second block of the same identifier. Facts about an option normally
belong in the schema, not next to the block; notes on the behaviour may
stay next to it, and the page explains the behaviour and gives examples.

A new page must also be added to `nav` in `mkdocs.yml`; otherwise the
build of the [documentation site](../README.md#site) fails.

`composer lint` fails if a component has no `#[AsComponent]` attribute or no
schema, if its docblock still has a `Configuration` section (a line starting
with `Configuration` and ending with `:`, or `Configuration: none.`), if
the reference or a block of a page is not current, or if a page has no
valid block.

## Dependencies

`ComponentFactory` creates components with an `InstantiatorInterface`:

* `Instantiator` (default) calls `new $className()`. Components must not
  require constructor arguments.
* `ContainerInstantiator` gets the component from a PSR-11 container and
  clones it, because containers usually share their services. Classes the
  container does not know are passed to a fallback instantiator
  (`Instantiator` by default).

Components with dependencies, e.g. `DataSourceDBAL` (a
`ConnectionProviderInterface`) or `ResolveReferencePreProcessor` (an
`IdMapInterface`), declare them in the constructor and are registered in the
container of the application. `CoreServices` registers the components of the
core with autowiring and defaults for these services (see
[Services of the core](#services-of-the-core)).

Because every task gets its own clone, a component may keep state for one
task, e.g. a cache of looked-up values. It must not rely on state of other
tasks.

`clone` is shallow: objects referenced by the component are shared between
the clones. A component that keeps state for one configuration or task in
such an object has to copy the object in `__clone()`, as
`ValidateXMLPreProcessor` and `ValidateXMLFinisher` do with their loaded
schema. Shared objects without such state, e.g. resource loaders or
connection providers, can stay shared.

## Identifiers and short names

A configuration names the component in `class` or, with the same meaning, in
`component`. Setting both is an error (`InvalidConfigurationException`, code
1794230049). The value is one of:

* a component identifier registered for the role, e.g.
  `processor.acme.prefix@1`;
* a free-form short name registered for the role, e.g. `prefix`;
* a fully qualified class name.

`null`, `''` and `false` count as not set. Without a value, the default class
of the role is used.

The components of the core declare their identifiers with `#[AsComponent]`,
e.g. `processor.set-values@1`; the reference
[Configuration/Components.md](../Configuration/Components.md) lists them.
They are registered when the registry is built by a Symfony container (see
[Registering with an attribute](#registering-with-an-attribute)). A registry
created with `new ComponentRegistry()` is empty; class names and names
registered with `register()` work there.

### Identifier format

`<role>.<name>@<major>`, or `<role>.<vendor>.<name>@<major>` for components
of third parties (`ComponentIdentifier`):

* `<role>` is the prefix of a `ComponentRole`: `initializer`, `source`,
  `filter`, `processor` (pre-processor), `converter`, `post-processor`,
  `target` or `finisher`. `ComponentRole` also knows the interface of the
  role and its key in the task configuration.
* `<vendor>` and `<name>` consist of lowercase ASCII letters and digits.
  Single hyphens may separate groups of them (`set-values`, `l10n-parent`);
  a segment does not start or end with a hyphen and has no two hyphens in a
  row.
* `<major>` is required: an integer from 1 to 999999999 without leading
  zeros.
* Identifiers contain no backslash. The two-segment form is reserved for the
  core library and the packages maintained with it.

`@<major>` is the major version of the configuration contract of the
component. Adding an optional option that keeps the old behaviour keeps the
identifier. Removing or renaming options, or changing defaults or meaning,
needs a new identifier `@<major + 1>`, registered next to the old one.

### Registering with an attribute

A component declares its identifier with `Attribute\AsComponent`:

```php
use CPSIT\ImportExportCore\Attribute\AsComponent;

#[AsComponent('processor.acme.prefix@1')]
final class PrefixPreProcessor implements PreProcessorInterface, ConfigurableInterface
{
    // ...
}
```

The role is taken from the prefix of the identifier; the class must
implement the interface of that role. The attribute can be repeated, e.g.
for `@1` and `@2` of a component. Its optional arguments:

* `replace: true` replaces a class that another package registered under the
  identifier, see [Replacing a component](#replacing-a-component).
* `deprecated: true` marks the identifier as deprecated;
  `deprecated: 'processor.acme.prefix@2'` also names the identifier to use
  instead, see [Deprecating an identifier](#deprecating-an-identifier).

The attribute is read when a Symfony container
(`symfony/dependency-injection`) is built:

* `DependencyInjection\ComponentPass::registerAttributeForAutoconfiguration()`
  maps the attribute to the tag `import_export.component`
  (`ComponentPass::TAG`) for services with autoconfiguration.
* `DependencyInjection\ComponentPass`, a compiler pass, collects the tagged
  services and adds `register()`, `replace()` and `deprecate()` calls to the
  definition of the registry (service ID `ComponentRegistry::class` by
  default; the service ID and the tag can be passed to the constructor).

For a class one does not own, add the tag to its service instead of the
attribute. The tag has the same attributes: `identifier` (required),
`replace` (a boolean; the strings `true`/`false`, `1`/`0`, `yes`/`no`,
`on`/`off` are accepted) and `deprecated` (`true` or the identifier of the
replacement).

```yaml
# Services.yaml of a consuming application
services:
  Vendor\Package\Processor\LegacyPrefix:
    tags:
      - name: import_export.component
        identifier: processor.acme.legacy-prefix@1
```

The class of a tagged service is the class of its definition; a child
definition without an own class uses the class of its parent.

The components of the core (`CoreServices::COMPONENTS`) get their tags from
`DependencyInjection\CoreComponentTagPass` even if their definitions are
not autoconfigured. It runs with `PassConfig::TYPE_BEFORE_OPTIMIZATION` and
priority 100, after the autoconfiguration of Symfony, so passes with a
priority from 1 to 99 see all tags. `CoreServices::configure()` adds it.
`ComponentPass::tagFromAttributes($containerBuilder, $classNames)` does the
same for other classes: it adds the tags of their attributes to the
definitions with the class name as service ID that have no tag yet. Call it
after the definitions are loaded, e.g. in an own compiler pass. Definitions
with the tag `container.ignore_attributes` are skipped, like by the
autoconfiguration.

On the registry definition, use the tag (or `replace()`) to add
identifiers, not `register()` calls: the pass reads `register()` and
`replace()` calls with literal arguments that the definition already has and
checks them like tags, so a hand-written `register()` of an identifier that a
component also declares fails with the same message.

The container build fails with an `InvalidArgumentException` if

* a tag has no `identifier` (code 1794230050) or an invalid one
  (1794230051);
* the class of a tagged service does not exist (1794230052) or does not
  implement the interface of the role of the prefix (1794230053);
* several classes are registered under the same identifier without
  `replace` (1794230054); the message names the classes and their services
  or registry calls;
* several classes replace the same identifier (1794230055);
* there are tagged services, but no registry service (1794230056);
* `deprecated` is neither a boolean nor a valid identifier, e.g. `''`
  (1794230057), or an identifier is deprecated with different replacements
  (1794230058);
* `replace` is not a boolean (1794230059).

Registering the same class twice under an identifier is allowed.

If two packages replace the same identifier, the application decides which
class wins: it removes the tag from the service it does not want, e.g. with
`$containerBuilder->getDefinition(TheirTarget::class)->clearTag(ComponentPass::TAG)`
in a compiler pass of the type `PassConfig::TYPE_BEFORE_OPTIMIZATION` with a
priority from 1 to 99 (after the autoconfiguration at 100, before
`ComponentPass` at 0). Alternatively it removes the tags of both and
registers its own class with `replace: true`.

This works for the components of the core, too. To drop an identifier of the
core, an application removes the tag of its service in such a pass, adds the
tag `container.ignore_attributes` to the definition, or removes the
definition (`$containerBuilder->removeDefinition(...)`) if it does not use
the class at all.

#### Services of the core

`DependencyInjection\CoreServices::configure($containerBuilder)` adds the
services of the core to a `ContainerBuilder`:

* `ComponentRegistry` (also as `ComponentRegistryInterface` and
  `ComponentIdentifierRegistryInterface`), `ComponentFactory` with a
  `ContainerInstantiator`, `TransferTaskFactory` and `TransferSetFactory`;
* `ExpressionEvaluator`, `ConditionEvaluator` (also as their interfaces) and
  `DataTransferProcessor`, autowired: the processor gets the
  `IdMapInterface` and `ConditionEvaluatorInterface` of the container, and
  the `EventDispatcherInterface` and `CheckpointStoreInterface` if the
  container has them;
* the components of the core (`CoreServices::COMPONENTS`), public, not
  shared, autowired and autoconfigured;
* for the services that components need, if the container has none: an
  empty `ConnectionRegistry` as `ConnectionProviderInterface`, and
  placeholders for `IdMapInterface` (`UnconfiguredIdMap`) and
  `QueueRepositoryInterface`/`ClaimAwareQueueRepositoryInterface`/
  `ClaimReleasingQueueRepositoryInterface` (`UnconfiguredQueueRepository`).
  An application that registers its own queue repository should alias all
  three interfaces to it. The container compiles without them, but
  using one throws an `InvalidConfigurationException`, e.g. "No
  IdMapInterface configured; register an implementation in the container".
  The core does not choose an ID map or a queue for the application;
* the autoconfiguration of the attribute, the `CoreComponentTagPass`
  (priority 100) and the `ComponentPass` (priority 0).

Definitions that exist already are kept. The parameter
`import_export.allow_class_names` (default `true`) is passed to the
registry.

Applications without an own container use
`DependencyInjection\ContainerFactory`. It builds and compiles a container
with these services; a callback can add or change services before the
container is compiled:

```php
use CPSIT\ImportExportCore\Dbal\ConnectionProviderInterface;
use CPSIT\ImportExportCore\Dbal\State\DbalIdMap;
use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\Factory\TransferSetFactory;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\IdMapInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

$container = ContainerFactory::create(static function (ContainerBuilder $container): void {
    $container->register(PrefixPreProcessor::class)
        ->setAutowired(true)
        ->setAutoconfigured(true)
        ->setShared(false)
        ->setPublic(true);
    $container->register(MyConnectionProvider::class);
    $container->setAlias(ConnectionProviderInterface::class, MyConnectionProvider::class);
    $container->register(DbalIdMap::class)->setArgument('$connection', new Reference('app.connection'));
    $container->setAlias(IdMapInterface::class, DbalIdMap::class);
});
$setFactory = $container->get(TransferSetFactory::class);
$processor = $container->get(DataTransferProcessor::class);
```

Applications with an own Symfony container call
`CoreServices::configure()`, or, if they define the services themselves,
register the attribute and both passes:

```php
use CPSIT\ImportExportCore\DependencyInjection\ComponentPass;
use CPSIT\ImportExportCore\DependencyInjection\CoreComponentTagPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;

ComponentPass::registerAttributeForAutoconfiguration($containerBuilder);
$containerBuilder->addCompilerPass(new CoreComponentTagPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, CoreComponentTagPass::PRIORITY);
$containerBuilder->addCompilerPass(new ComponentPass());
```

Without `CoreComponentTagPass`, core components whose definitions are not
autoconfigured get no identifiers.

The services of the components are not shared: every `get()` returns a new
object, and `ContainerInstantiator` clones it once more, so state of an
object fetched elsewhere (e.g. messages) never reaches a task. Services
injected into the components, e.g. the ID map, are shared (see
[Dependencies](#dependencies)). Define own components with
`setShared(false)` (`shared: false`) as well.

### Registering in code

`ComponentRegistry` also works without a container:

```php
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

$registry = new ComponentRegistry();
$registry->register(PreProcessorInterface::class, 'processor.acme.prefix@1', PrefixPreProcessor::class);
$registry->register(PreProcessorInterface::class, 'prefix', PrefixPreProcessor::class);
$registry->setDefault(DataTargetInterface::class, MyDefaultTarget::class);
```

```yaml
preProcessors:
  10:
    component: processor.acme.prefix@1
    config:
      field: title
      prefix: 'News: '
```

Rules:

* Names are registered per role, so the same short name can be used for a
  pre-processor and a post-processor. An identifier must be registered for
  the interface of its role (`processor.` for `Pipeline\PreProcessorInterface`),
  otherwise `register()` throws an `InvalidArgumentException`. Identifiers
  cannot be registered for the deprecated interfaces in `Component\`.
* A name that contains `@` or starts with a role prefix and a dot is read as
  an identifier and must be valid. Other names without a backslash are
  free-form short names.
* `register()` throws an `InvalidArgumentException` (code 1794230042) if
  the name is already registered for the role with another class.
  Registering the same class again does nothing. Class names are compared
  without a leading backslash.
* `register()` and `setDefault()` throw an `InvalidClassException` if the
  class does not implement the role's interface (or its deprecated
  counterpart).

### Replacing a component

`replace()` registers a class under a name and overrides a class registered
before. It is the supported way for an application to use its own class for
an identifier, typically a subclass of the component of the core that adds
behaviour:

```php
$registry->replace(DataTargetInterface::class, 'target.database@1', MyDatabaseTarget::class);
```

`replace()` only checks that the class implements the role's interface; it
does not have to extend the replaced class. The replacement should accept
all options of the replaced component, because configurations using the
identifier expect them. A deprecation of the name is kept.

If the configurations are validated against the JSON schemas at runtime,
the replacement is validated against the schema of the identifier it
replaces. A replacement with more options needs a wrapper of the base
schema, mapped to the identifier with `setComponentSchema()` (see
[Validation at runtime](../Configuration/Schemas.md#validation-at-runtime)).

The order of `register()` and `replace()` does not matter. A `register()` of
a name that was replaced before still checks the name and the class, but
keeps the replacement. If `replace()` is called several times for a name,
the last call wins.

With a container, the replacing class gets the attribute with
`replace: true` (or the tag attribute `replace: true`):

```php
use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;

#[AsComponent('target.database@1', replace: true)]
final class MyDatabaseTarget extends DataTargetDBAL
{
    // ...
}
```

The service of the subclass must be autoconfigured. The order in which the
container sees the services does not matter. Two classes replacing the same
identifier make the container build fail (code 1794230055), because it
would depend on the order of the services which one wins.

### Deprecating an identifier

```php
$registry->deprecate(PreProcessorInterface::class, 'processor.acme.prefix@1', 'processor.acme.prefix@2');
```

Resolving a deprecated name triggers an `E_USER_DEPRECATED` error that names
the replacement. Class names are never deprecated this way.

### Resolution and errors

`resolve()` (used by `ComponentFactory`) returns the class for a value:

* a registered name: its class;
* a value that looks like an identifier but is not registered for the role:
  an `InvalidConfigurationException` with code 1794230045 that lists the
  identifiers registered for the role (and names the role of the prefix if it
  belongs to another role), 1794230046 if the identifier is registered for
  another role, or 1794230047 if it is not a valid identifier;
* a class name: the class, if it exists (1794230004) and implements the
  role's interface (1794230005).

The role's interface is always checked before a component is created.

Configurations come from integrators and administrators, so class names are
allowed by default. Applications that accept only registered names create
the registry with `new ComponentRegistry(allowClassNames: false)`; registered
names and the default class of a role keep working. Other values fail with
code 1794230048; the message lists the registered identifiers and short
names of the role.

`identifierOf($interface, $className)` returns the identifier registered for
a class, e.g. to suggest it instead of a class name. Not deprecated
identifiers and higher major versions are preferred; at the same major
version, the first in alphabetical order.

`replace()`, `deprecate()` and `identifierOf()` are declared in
`ComponentIdentifierRegistryInterface`, which extends
`ComponentRegistryInterface`.

## Messages

A component reports errors and notices with `LoggingInterface`, usually with
`LoggingTrait`. After each call, the processor moves the messages of the
component into the result (`ResultInterface::getMessages()`).

```php
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;

final class LookUp implements PreProcessorInterface, LoggingInterface
{
    use LoggingTrait;

    public const ERROR_CODES = [
        1795100001 => ['Missing reference', 'Record %s refers to %s, which does not exist.'],
    ];

    public function process(array $record): array
    {
        // ...
        $this->logError(1795100001, [$record['uid'], $record['parent']]);

        return $record;
    }
}
```

`LoggingTrait` reads the codes from the constants `ERROR_CODES` and
`NOTICE_CODES`. Message IDs are unique numbers, by convention a Unix
timestamp. Configurations can react to them with
`disable: {if: {result: {hasMessage: '1795100001'}}}`.

## Tests

Components of the core have unit tests in `Tests/Unit/`, in the same
namespace structure as `Classes/`. A component should be tested with valid and
invalid configurations, and with records that miss fields or hold unexpected
types. Unit tests must not need a database; DBAL components are tested with
SQLite in memory.
