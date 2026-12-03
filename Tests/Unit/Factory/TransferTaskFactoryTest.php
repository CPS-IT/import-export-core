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

namespace CPSIT\ImportExportCore\Tests\Unit\Factory;

use CPSIT\ImportExportCore\Configuration\ConfigurationHandler;
use CPSIT\ImportExportCore\Configuration\ConfigurationLoaderInterface;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\ComponentRole;
use CPSIT\ImportExportCore\Factory\TransferTaskFactory;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyConverterAdapter;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyFinisherAdapter;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyInitializerAdapter;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyPostProcessorAdapter;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyPreProcessorAdapter;
use CPSIT\ImportExportCore\Tests\Unit\Factory\Fixtures\IdentifiableSource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\AppendingInitializer;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\FieldPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\InMemoryTarget;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\LogInitializer;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\MarkingPostProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\MarkPostProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ObjectConverter;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RecordingFinisher;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingFilter;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ResultFinisher;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\SetFieldPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ToObjectConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/Components.php';
require_once __DIR__ . '/../Service/Fixtures/Components.php';

class TransferTaskFactoryTest extends TestCase
{
    private TransferTaskFactory $subject;

    protected function setUp(): void
    {
        $registry = new ComponentRegistry();
        $registry->register(DataSourceInterface::class, 'test', IdentifiableSource::class);
        $registry->setDefault(DataTargetInterface::class, InMemoryTarget::class);
        $this->subject = new TransferTaskFactory(new ComponentFactory($registry));
    }

    public function testCreatesTask(): void
    {
        $task = $this->subject->create('import-news', [
            'label' => 'News',
            'description' => 'Imports news',
            'class' => \stdClass::class,
            'source' => ['class' => 'test', 'identifier' => 'legacy', 'config' => ['table' => 'news']],
            'target' => ['config' => ['table' => 'tx_news']],
            'initializers' => [['class' => LogInitializer::class]],
            'preProcessors' => [
                '20' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'b']],
                '10' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
            ],
            'converters' => [['class' => ToObjectConverter::class]],
            'postProcessors' => [['class' => MarkPostProcessor::class]],
            'finishers' => [['class' => ResultFinisher::class]],
            'filters' => [['class' => RejectingFilter::class]],
            'idMap' => ['namespace' => 'tx_news', 'sourceIdField' => 'uid'],
        ]);

        self::assertSame('import-news', $task->getIdentifier());
        self::assertSame('News', $task->getLabel());
        self::assertSame('Imports news', $task->getDescription());
        self::assertSame(\stdClass::class, $task->getTargetClass());

        $source = $task->getSource();
        self::assertInstanceOf(IdentifiableSource::class, $source);
        self::assertSame('legacy', $source->getIdentifier());
        self::assertSame(['table' => 'news'], $source->getConfiguration());

        $target = $task->getTarget();
        self::assertInstanceOf(InMemoryTarget::class, $target);
        self::assertSame(['table' => 'tx_news'], $target->getConfiguration());

        self::assertInstanceOf(LogInitializer::class, $task->getInitializers()[0]);
        self::assertSame([10, 20], array_keys($task->getPreProcessors()));
        $preProcessor = $task->getPreProcessors()[10];
        self::assertInstanceOf(FieldPreProcessor::class, $preProcessor);
        self::assertSame(['field' => 'a'], $preProcessor->getConfiguration());
        self::assertInstanceOf(ToObjectConverter::class, $task->getConverters()[0]);
        self::assertInstanceOf(MarkPostProcessor::class, $task->getPostProcessors()[0]);
        self::assertInstanceOf(ResultFinisher::class, $task->getFinishers()[0]);
        self::assertInstanceOf(RejectingFilter::class, $task->getFilters()[0]);
        self::assertSame('tx_news', $task->getIdMapSettings()->namespace);
        self::assertSame('uid', $task->getIdMapSettings()->sourceIdField);
    }

    public function testWrapsDeprecatedComponents(): void
    {
        $task = $this->subject->create('legacy', [
            'source' => ['class' => 'test'],
            'target' => [],
            'initializers' => [['class' => AppendingInitializer::class]],
            'preProcessors' => [['class' => SetFieldPreProcessor::class, 'config' => ['field' => 'a']]],
            'converters' => [['class' => ObjectConverter::class]],
            'postProcessors' => [['class' => MarkingPostProcessor::class]],
            'finishers' => [['class' => RecordingFinisher::class]],
        ]);

        self::assertInstanceOf(LegacyInitializerAdapter::class, $task->getInitializers()[0]);
        $preProcessor = $task->getPreProcessors()[0];
        self::assertInstanceOf(LegacyPreProcessorAdapter::class, $preProcessor);
        self::assertInstanceOf(SetFieldPreProcessor::class, $preProcessor->getComponent());
        self::assertSame(['field' => 'a'], $preProcessor->getConfiguration());
        self::assertInstanceOf(LegacyConverterAdapter::class, $task->getConverters()[0]);
        self::assertInstanceOf(LegacyPostProcessorAdapter::class, $task->getPostProcessors()[0]);
        self::assertInstanceOf(LegacyFinisherAdapter::class, $task->getFinishers()[0]);
    }

    public function testSortsComponentsByNumericKeys(): void
    {
        $task = $this->subject->create('sorted', [
            'source' => ['class' => 'test'],
            'target' => [],
            'preProcessors' => [
                '20' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '100' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '-5' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '15' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
            ],
        ]);

        self::assertSame([-5, 15, 20, 100], array_keys($task->getPreProcessors()));
    }

    public function testRunsComponentAddedByLaterConfigurationBetweenExistingOnes(): void
    {
        $step = static fn (string $value): array => [
            'class' => FieldPreProcessor::class,
            'config' => ['field' => 'step', 'value' => $value],
        ];
        $loader = $this->createStub(ConfigurationLoaderInterface::class);
        $loader->method('load')->willReturnMap([
            ['base.yaml', ['import' => ['tasks' => ['news' => [
                'source' => ['class' => 'test'],
                'target' => [],
                'preProcessors' => [10 => $step('10'), 20 => $step('20')],
            ]]]]],
            ['override.yaml', ['import' => ['tasks' => ['news' => [
                'preProcessors' => [15 => $step('15')],
            ]]]]],
        ]);
        $handler = (new ConfigurationHandler())
            ->addConfiguration($loader, 'base.yaml')
            ->addConfiguration($loader, 'override.yaml');
        $settings = $handler->getTasks()['import']['news'];
        self::assertIsArray($settings);

        $task = $this->subject->create('news', $settings);

        $steps = [];
        $record = [];
        foreach ($task->getPreProcessors() as $preProcessor) {
            $record = $preProcessor->process($record);
            $steps[] = $record['step'];
        }
        self::assertSame(['10', '15', '20'], $steps);
    }

    public function testKeepsOrderOfListsWithoutKeys(): void
    {
        $task = $this->subject->create('list', [
            'source' => ['class' => 'test'],
            'target' => [],
            'preProcessors' => [
                ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                ['class' => FieldPreProcessor::class, 'config' => ['field' => 'b']],
            ],
        ]);

        $preProcessors = $task->getPreProcessors();
        self::assertSame([0, 1], array_keys($preProcessors));
        self::assertInstanceOf(FieldPreProcessor::class, $preProcessors[0]);
        self::assertSame(['field' => 'a'], $preProcessors[0]->getConfiguration());
    }

    public function testPutsStringKeysAfterNumericKeysInConfiguredOrder(): void
    {
        $task = $this->subject->create('mixed', [
            'source' => ['class' => 'test'],
            'target' => [],
            'preProcessors' => [
                'last' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '20' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                'first' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '1.5' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
                '10' => ['class' => FieldPreProcessor::class, 'config' => ['field' => 'a']],
            ],
        ]);

        self::assertSame([10, 20, 'last', 'first', '1.5'], array_keys($task->getPreProcessors()));
    }

    public function testComponentListsAreOptional(): void
    {
        $task = $this->subject->create('minimal', ['source' => ['class' => 'test'], 'target' => []]);

        self::assertSame([], $task->getInitializers());
        self::assertSame([], $task->getPreProcessors());
        self::assertSame([], $task->getConverters());
        self::assertSame([], $task->getPostProcessors());
        self::assertSame([], $task->getFinishers());
        self::assertSame([], $task->getFilters());
        self::assertFalse($task->getIdMapSettings()->isEnabled());
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function invalidSettingsProvider(): array
    {
        return [
            'source missing' => [['target' => []], TransferTaskFactory::MISSING_SOURCE_EXCEPTION_CODE],
            'source not an array' => [['source' => 'test', 'target' => []], TransferTaskFactory::MISSING_SOURCE_EXCEPTION_CODE],
            'target missing' => [['source' => ['class' => 'test']], TransferTaskFactory::MISSING_TARGET_EXCEPTION_CODE],
            'list not an array' => [['source' => ['class' => 'test'], 'target' => [], 'finishers' => 'foo'], 1794230021],
            'list entry not an array' => [['source' => ['class' => 'test'], 'target' => [], 'finishers' => ['foo']], 1794230022],
            'idMap not an array' => [['source' => ['class' => 'test'], 'target' => [], 'idMap' => 'pages'], 1794600021],
            'idMap incomplete' => [['source' => ['class' => 'test'], 'target' => [], 'idMap' => ['namespace' => 'pages']], 1794600002],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('invalidSettingsProvider')]
    public function testThrowsForInvalidSettings(array $settings, int $code): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode($code);
        $this->expectExceptionMessage('"broken"');

        $this->subject->create('broken', $settings);
    }

    public function testCreatesComponentsByIdentifierInComponent(): void
    {
        $registry = new ComponentRegistry();
        $registry->register(DataSourceInterface::class, 'source.acme.array@1', IdentifiableSource::class);
        $registry->register(DataTargetInterface::class, 'target.acme.memory@1', InMemoryTarget::class);
        $registry->register(ComponentRole::PreProcessor->interface(), 'processor.acme.field@1', FieldPreProcessor::class);
        $subject = new TransferTaskFactory(new ComponentFactory($registry));

        $task = $subject->create('news', [
            'source' => ['component' => 'source.acme.array@1'],
            'target' => ['component' => 'target.acme.memory@1'],
            'preProcessors' => [10 => ['component' => 'processor.acme.field@1', 'config' => ['field' => 'a']]],
        ]);

        self::assertInstanceOf(IdentifiableSource::class, $task->getSource());
        self::assertInstanceOf(InMemoryTarget::class, $task->getTarget());
        self::assertInstanceOf(FieldPreProcessor::class, $task->getPreProcessors()[10]);
    }

    /**
     * @return array<string, array{ComponentRole, class-string, \Closure(TransferTask): mixed}>
     */
    public static function roleProvider(): array
    {
        return [
            'initializer' => [ComponentRole::Initializer, LogInitializer::class, static fn (TransferTask $task): mixed => $task->getInitializers()[0] ?? null],
            'source' => [ComponentRole::Source, IdentifiableSource::class, static fn (TransferTask $task): mixed => $task->getSource()],
            'filter' => [ComponentRole::Filter, RejectingFilter::class, static fn (TransferTask $task): mixed => $task->getFilters()[0] ?? null],
            'pre-processor' => [ComponentRole::PreProcessor, FieldPreProcessor::class, static fn (TransferTask $task): mixed => $task->getPreProcessors()[0] ?? null],
            'converter' => [ComponentRole::Converter, ToObjectConverter::class, static fn (TransferTask $task): mixed => $task->getConverters()[0] ?? null],
            'post-processor' => [ComponentRole::PostProcessor, MarkPostProcessor::class, static fn (TransferTask $task): mixed => $task->getPostProcessors()[0] ?? null],
            'target' => [ComponentRole::Target, InMemoryTarget::class, static fn (TransferTask $task): mixed => $task->getTarget()],
            'finisher' => [ComponentRole::Finisher, ResultFinisher::class, static fn (TransferTask $task): mixed => $task->getFinishers()[0] ?? null],
        ];
    }

    /**
     * The task keys and interfaces of `ComponentRole` match those that the
     * factory reads.
     *
     * @param class-string $className
     * @param \Closure(TransferTask): mixed $getComponent
     */
    #[DataProvider('roleProvider')]
    public function testReadsRoleFromTaskKeyOfComponentRole(ComponentRole $role, string $className, \Closure $getComponent): void
    {
        $registry = new ComponentRegistry();
        $registry->register($role->interface(), $role->prefix() . '.acme.test@1', $className);
        if ($role !== ComponentRole::Source) {
            $registry->setDefault(DataSourceInterface::class, IdentifiableSource::class);
        }
        if ($role !== ComponentRole::Target) {
            $registry->setDefault(DataTargetInterface::class, InMemoryTarget::class);
        }
        $subject = new TransferTaskFactory(new ComponentFactory($registry));

        $component = ['component' => $role->prefix() . '.acme.test@1', 'config' => ['field' => 'a']];
        $settings = ['source' => [], 'target' => []];
        $settings[$role->taskKey()] = $role->isList() ? [$component] : $component;

        $created = $getComponent($subject->create('task', $settings));

        self::assertInstanceOf($className, $created);
        self::assertInstanceOf($role->interface(), $created);
    }

    public function testRoleProviderCoversAllRoles(): void
    {
        self::assertCount(\count(ComponentRole::cases()), self::roleProvider());
    }
}
