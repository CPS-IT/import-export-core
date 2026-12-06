<?php

declare(strict_types=1);

/*
 * This file is part of the package cpsit/import-export-core.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or (at
 * your option) any later version.
 *
 * For the full license information, please read the LICENSE file that was
 * distributed with this source code.
 */

namespace CPSIT\ImportExportCore\Tests\Unit\DependencyInjection;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Condition\ConditionEvaluatorInterface;
use CPSIT\ImportExportCore\DependencyInjection\ComponentPass;
use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\DependencyInjection\CoreServices;
use CPSIT\ImportExportCore\DependencyInjection\UnconfiguredIdMap;
use CPSIT\ImportExportCore\DependencyInjection\UnconfiguredQueueRepository;
use CPSIT\ImportExportCore\Event\NullEventDispatcher;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentIdentifier;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\ComponentRole;
use CPSIT\ImportExportCore\Factory\TransferTaskFactory;
use CPSIT\ImportExportCore\Processor\CleanPreProcessor;
use CPSIT\ImportExportCore\Processor\SetValuesPreProcessor;
use CPSIT\ImportExportCore\Queue\ClaimAwareQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\ClaimReleasingQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;
use CPSIT\ImportExportCore\Schema\ComponentConfigurationValidatorInterface;
use CPSIT\ImportExportCore\Schema\ComponentSchemaRegistry;
use CPSIT\ImportExportCore\Schema\JsonSchemaConfigurationValidator;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\IdMapInterface;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use CPSIT\ImportExportCore\State\NullIdMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class CoreServicesTest extends TestCase
{
    /**
     * The identifiers of the core components (issue #133).
     */
    private const array IDENTIFIERS = [
        'source.database@1',
        'source.csv@1',
        'source.xml@1',
        'source.queue@1',
        'source.null@1',
        'filter.unchanged@1',
        'filter.not-empty@1',
        'processor.target-id@1',
        'processor.resolve-reference@1',
        'processor.relation-list@1',
        'processor.lookup@1',
        'processor.set-values@1',
        'processor.value-rules@1',
        'processor.clean@1',
        'processor.unset-empty@1',
        'processor.string-to-time@1',
        'processor.implode-array@1',
        'processor.add-arrays@1',
        'processor.evaluate-expressions@1',
        'processor.validate-xml@1',
        'processor.xml-mapper@1',
        'target.database@1',
        'target.csv@1',
        'target.queue@1',
        'target.null@1',
        'finisher.validate-xml@1',
    ];

    public function testAttributesDeclareTheIdentifiersOfTheCore(): void
    {
        $identifiers = array_merge(...array_values(self::findAttributedClasses()));
        sort($identifiers);
        $expected = self::IDENTIFIERS;
        sort($expected);

        self::assertSame($expected, $identifiers);
    }

    public function testComponentsListsTheClassesWithAttribute(): void
    {
        $expected = array_keys(self::findAttributedClasses());
        $actual = CoreServices::COMPONENTS;
        sort($expected);
        sort($actual);

        self::assertSame($expected, $actual);
    }

    public function testRegistersEveryAttributedClassUnderItsRole(): void
    {
        $registry = ContainerFactory::create()->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        foreach (self::findAttributedClasses() as $className => $identifiers) {
            foreach ($identifiers as $identifier) {
                $role = ComponentIdentifier::fromString($identifier)->role;
                self::assertTrue(is_a($className, $role->interface(), true), $className . ' implements ' . $role->interface());
                self::assertSame($className, $registry->resolve($role->interface(), $identifier), $identifier);
            }
        }
    }

    public function testRegistersNoOtherIdentifiers(): void
    {
        $registry = ContainerFactory::create()->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        $identifiers = [];
        foreach (ComponentRole::cases() as $role) {
            $identifiers = [...$identifiers, ...array_keys($registry->getRegistered($role->interface()))];
        }
        sort($identifiers);
        $expected = self::IDENTIFIERS;
        sort($expected);

        self::assertSame($expected, $identifiers);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function componentProvider(): iterable
    {
        foreach (CoreServices::COMPONENTS as $className) {
            yield $className => [$className];
        }
    }

    /**
     * @param class-string $className
     */
    #[DataProvider('componentProvider')]
    public function testContainerCreatesComponentWithItsDependencies(string $className): void
    {
        self::assertInstanceOf($className, ContainerFactory::create()->get($className));
    }

    public function testTagsOfCoreComponentsCanBeRemovedBeforeRegistration(): void
    {
        $container = new ContainerBuilder();
        $container->register(CleanPreProcessor::class)->setPublic(true);
        CoreServices::configure($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(SetValuesPreProcessor::class)->clearTag(ComponentPass::TAG);
                $container->getDefinition(CleanPreProcessor::class)->clearTag(ComponentPass::TAG);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
        $container->compile();
        $registry = $container->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        $registered = $registry->getRegistered(ComponentRole::PreProcessor->interface());

        self::assertArrayNotHasKey('processor.set-values@1', $registered);
        self::assertArrayNotHasKey('processor.clean@1', $registered);
        self::assertArrayHasKey('processor.value-rules@1', $registered);
    }

    public function testTagsCoreComponentDefinedWithoutAutoconfiguration(): void
    {
        $container = new ContainerBuilder();
        $container->register(CleanPreProcessor::class)->setPublic(true);
        CoreServices::configure($container);
        $container->compile();
        $registry = $container->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        self::assertSame(CleanPreProcessor::class, $registry->resolve(ComponentRole::PreProcessor->interface(), 'processor.clean@1'));
    }

    public function testKeepsExistingDefinitions(): void
    {
        $container = new ContainerBuilder();
        $container->register(InMemoryIdMap::class)->setPublic(true);
        $container->setAlias(IdMapInterface::class, InMemoryIdMap::class)->setPublic(true);

        CoreServices::configure($container);
        $container->compile();

        self::assertInstanceOf(InMemoryIdMap::class, $container->get(IdMapInterface::class));
    }

    /**
     * @return array<string, mixed>
     */
    private static function taskWithUnknownOption(): array
    {
        return [
            'source' => ['component' => 'source.null@1'],
            'target' => ['component' => 'target.null@1'],
            'preProcessors' => [['component' => 'processor.set-values@1', 'config' => ['values' => ['a' => 1], 'valuez' => 1]]],
        ];
    }

    public function testConfigurationsAreNotValidatedByDefault(): void
    {
        $container = ContainerFactory::create();
        $taskFactory = $container->get(TransferTaskFactory::class);
        self::assertInstanceOf(TransferTaskFactory::class, $taskFactory);

        self::assertFalse($container->has(ComponentConfigurationValidatorInterface::class));
        self::assertCount(1, $taskFactory->create('news', self::taskWithUnknownOption())->getPreProcessors());
    }

    public function testEnableConfigurationValidation(): void
    {
        $container = ContainerFactory::create(CoreServices::enableConfigurationValidation(...));
        $taskFactory = $container->get(TransferTaskFactory::class);
        self::assertInstanceOf(TransferTaskFactory::class, $taskFactory);
        self::assertInstanceOf(JsonSchemaConfigurationValidator::class, $container->get(ComponentConfigurationValidatorInterface::class));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentFactory::SCHEMA_VIOLATION_EXCEPTION_CODE);
        $this->expectExceptionMessage('in task "news": config: Unknown option: "valuez".');

        $taskFactory->create('news', self::taskWithUnknownOption());
    }

    public function testSchemasOfOtherComponentsAreAddedToTheRegistry(): void
    {
        $container = ContainerFactory::create(static function (ContainerBuilder $container): void {
            CoreServices::enableConfigurationValidation($container);
            $container->getDefinition(ComponentSchemaRegistry::class)
                ->addMethodCall('addFile', [__DIR__ . '/../Schema/Fixtures/ThirdParty/common.json'])
                ->addMethodCall('addComponentSchema', ['processor.acme.label@1', __DIR__ . '/../Schema/Fixtures/ThirdParty/label.json']);
        });
        $validator = $container->get(ComponentConfigurationValidatorInterface::class);
        self::assertInstanceOf(ComponentConfigurationValidatorInterface::class, $validator);

        self::assertTrue($validator->hasSchema('processor.acme.label@1'));
        self::assertTrue($validator->hasSchema('processor.set-values@1'));
    }

    public function testUnconfiguredIdMapThrowsWhenUsed(): void
    {
        $idMap = ContainerFactory::create()->get(IdMapInterface::class);
        self::assertInstanceOf(UnconfiguredIdMap::class, $idMap);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(UnconfiguredIdMap::EXCEPTION_CODE);
        $this->expectExceptionMessage('No IdMapInterface configured; register an implementation in the container');

        $idMap->has('pages', '1');
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function queueInterfaceProvider(): iterable
    {
        yield 'QueueRepositoryInterface' => [QueueRepositoryInterface::class];
        yield 'ClaimAwareQueueRepositoryInterface' => [ClaimAwareQueueRepositoryInterface::class];
        yield 'ClaimReleasingQueueRepositoryInterface' => [ClaimReleasingQueueRepositoryInterface::class];
    }

    /**
     * @param class-string $interface
     */
    #[DataProvider('queueInterfaceProvider')]
    public function testUnconfiguredQueueRepositoryThrowsWhenUsed(string $interface): void
    {
        $repository = ContainerFactory::create()->get($interface);
        self::assertInstanceOf(UnconfiguredQueueRepository::class, $repository);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(UnconfiguredQueueRepository::EXCEPTION_CODE);
        $this->expectExceptionMessage('No QueueRepositoryInterface configured; register an implementation in the container');

        $repository->count('queue', QueueItemStatus::New);
    }

    public function testDefinesDataTransferProcessorWithServicesOfContainer(): void
    {
        $dispatcher = new NullEventDispatcher();
        $container = ContainerFactory::create(static function (ContainerBuilder $container): void {
            $container->register(EventDispatcherInterface::class)->setSynthetic(true);
        });
        // synthetic services are set after compilation
        self::assertInstanceOf(ContainerBuilder::class, $container);
        $container->set(EventDispatcherInterface::class, $dispatcher);

        $processor = $container->get(DataTransferProcessor::class);

        self::assertInstanceOf(DataTransferProcessor::class, $processor);
        self::assertSame($dispatcher, (new \ReflectionProperty(DataTransferProcessor::class, 'eventDispatcher'))->getValue($processor));
        self::assertSame(
            $container->get(ConditionEvaluatorInterface::class),
            (new \ReflectionProperty(DataTransferProcessor::class, 'conditionEvaluator'))->getValue($processor)
        );
        self::assertSame(
            $container->get(IdMapInterface::class),
            (new \ReflectionProperty(DataTransferProcessor::class, 'idMap'))->getValue($processor)
        );
    }

    public function testAllowClassNamesParameterIsPassedToRegistry(): void
    {
        $container = ContainerFactory::create(static function (ContainerBuilder $container): void {
            $container->setParameter(CoreServices::ALLOW_CLASS_NAMES_PARAMETER, false);
        });
        $registry = $container->get(ComponentRegistry::class);
        self::assertInstanceOf(ComponentRegistry::class, $registry);

        $this->expectExceptionCode(ComponentRegistry::CLASS_NAMES_NOT_ALLOWED_EXCEPTION_CODE);

        $registry->resolve(ComponentRole::PreProcessor->interface(), NullIdMap::class);
    }

    /**
     * Classes below Classes/ with `#[AsComponent]`.
     *
     * @return array<class-string, list<string>> class name => identifiers
     */
    private static function findAttributedClasses(): array
    {
        $directory = \dirname(__DIR__, 3) . '/Classes';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $className = 'CPSIT\\ImportExportCore\\' . str_replace('/', '\\', substr($file->getPathname(), \strlen($directory) + 1, -4));
            if (!class_exists($className)) {
                continue;
            }
            foreach ((new \ReflectionClass($className))->getAttributes(AsComponent::class) as $attribute) {
                $classes[$className][] = $attribute->newInstance()->identifier;
            }
        }

        return $classes;
    }
}
