# Import & Export core library

Core library of the TYPO3 extension
[Import & Export](https://github.com/dwenzel/t3import_export)
(`t3import_export`). It contains the parts of the import and export
functionality that do not depend on TYPO3:

* component interfaces (initializers, pre-processors, converters,
  post-processors, finishers) and traits for configurable, identifiable and
  logging components
* persistence interfaces for data sources and data targets
* messaging (`Message`, `MessageContainer`) and the task result model
* configuration handling, including loading and parsing YAML configuration
* the processor, task and set models, and factories that build them from
  configuration, with a registry for component types
* exceptions

The library is in an early stage. While the version is `0.x`, a new minor
version may contain breaking changes.

## Requirements

* PHP 8.3 or newer
* `symfony/expression-language` 6.2 or newer (7.x from 7.2, or 8)
* `symfony/dependency-injection` 7 (from 7.2) or 8
* `symfony/yaml` 6, 7 (from 7.2) or 8
* `psr/container` 1.1 or 2
* `psr/event-dispatcher` 1
* `psr/http-message` 1.1 or 2

## Installation

```bash
composer require cpsit/import-export-core
```

## Usage

Collect messages during processing:

```php
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Messaging\MessageContainer;

$container = new MessageContainer();
$container->addMessage(new Message('3 records imported', 'Import finished'));
$container->addMessage(
    new Message(
        'Column "title" is empty',
        'Record 2 skipped',
        Message::SEVERITY_WARNING
    )
);

foreach ($container->getMessages() as $message) {
    echo $message->getTitle() . ': ' . $message->getMessage() . PHP_EOL;
}
```

Load a YAML configuration file:

```php
use CPSIT\ImportExportCore\Configuration\YamlConfigurationLoader;
use CPSIT\ImportExportCore\Service\YamlConfigurationParser;

$loader = new YamlConfigurationLoader(new YamlConfigurationParser());
$configuration = $loader->load('config/import.yaml');
```

The loader returns the tasks and sets of the import and export sections:

```php
[
    'import' => ['tasks' => [/* identifier => task */], 'sets' => [/* ... */]],
    'export' => ['tasks' => [/* ... */], 'sets' => [/* ... */]],
]
```

Several files can be combined with `ConfigurationHandler::addConfiguration()`;
values of later files replace those of earlier ones.

Build a set and its tasks from the configuration. Components are given by
an identifier (e.g. `processor.set-values@1`), a short name registered for
their role, or a fully qualified class name (see
[Writing components](Documentation/Developer/Components.md#identifiers-and-short-names)).

`ContainerFactory` builds a Symfony container with the services of the core.
Its registry knows the identifiers of the core components and of all
autoconfigured services with `#[AsComponent]`, and components get their
dependencies from the container:

```php
use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\Factory\TransferSetFactory;
use CPSIT\ImportExportCore\State\IdMapInterface;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use Symfony\Component\DependencyInjection\ContainerBuilder;

$container = ContainerFactory::create(static function (ContainerBuilder $container): void {
    // own components and services, e.g. a ConnectionProviderInterface
    $container->register(MapFields::class)
        ->setAutowired(true)->setAutoconfigured(true)->setShared(false)->setPublic(true);
    $container->register(InMemoryIdMap::class);
    $container->setAlias(IdMapInterface::class, InMemoryIdMap::class)->setPublic(true);
});
$setFactory = $container->get(TransferSetFactory::class);
```

The container does not choose an ID map or a queue repository: until the
application registers `IdMapInterface` and `QueueRepositoryInterface`,
placeholders throw when they are used.

Without a container, register names in the registry yourself:

```php
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\TransferSetFactory;
use CPSIT\ImportExportCore\Factory\TransferTaskFactory;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

$registry = new ComponentRegistry();
$registry->register(PreProcessorInterface::class, 'mapFields', MapFields::class);

$setFactory = new TransferSetFactory(
    new TransferTaskFactory(new ComponentFactory($registry))
);
$set = $setFactory->create(
    'legacyData',
    $configuration['import']['sets']['legacyData'],
    $configuration['import']['tasks']
);
```

Process the tasks of the set in batches of 500 records, without keeping the
converted records in memory. The processor writes the ID map that components
such as `processor.resolve-reference@1` read, so both must use the same ID
map (`$container->get(DataTransferProcessor::class)` returns a processor
wired that way, with the default batch size):

```php
use CPSIT\ImportExportCore\Domain\Model\Dto\TaskDemand;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\Service\DemandProcessor;
use CPSIT\ImportExportCore\State\IdMapInterface;

$demand = new TaskDemand();
$demand->setTasks($set->getTasks());
$processor = new DataTransferProcessor(
    batchSize: 500,
    collectRecords: false,
    eventDispatcher: $dispatcher,
    idMap: $container->get(IdMapInterface::class),
);
$result = (new DemandProcessor($processor))->process($demand);
echo $result->getStatistics()->getPersisted() . ' records persisted' . PHP_EOL;
```

`ComponentFactory` creates components with `new` by default. Pass a
`ContainerInstantiator` to get them from a PSR-11 container; the container of
`ContainerFactory` does that.

## Development

```bash
composer install
composer test:unit    # unit tests
composer lint         # composer normalize, editorconfig, PHP-CS-Fixer
composer sca          # PHPStan
composer docs:reference  # generate the configuration reference from the schemas
```

The documentation is listed in [Documentation/README.md](Documentation/README.md)
and published at <https://cps-it.github.io/import-export-core/>, together
with the [API reference](https://cps-it.github.io/import-export-core/api/).
See [Documentation/Architecture.md](Documentation/Architecture.md) for the
structure of the library, [ROADMAP.md](ROADMAP.md) for the planned changes, and
[CONTRIBUTING.md](CONTRIBUTING.md) for the branching model, the workflow and
the release process. [UPGRADE.md](UPGRADE.md) describes how to migrate code
for breaking changes.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
