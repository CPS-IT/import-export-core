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

use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\Domain\Model\TransferSet;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Factory\TransferSetFactory;
use CPSIT\ImportExportCore\Factory\TransferTaskFactory;
use CPSIT\ImportExportCore\Persistence\NullDataSource;
use CPSIT\ImportExportCore\Persistence\NullDataTarget;
use CPSIT\ImportExportCore\Processor\SetValuesPreProcessor;
use CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor;
use CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\PrefixPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures\ReplacingSetValuesPreProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/Fixtures/Components.php';

class ContainerFactoryTest extends TestCase
{
    private const string CONFIGURATION = <<<'YAML'
        import:
          tasks:
            pages:
              source:
                component: source.null@1
              target:
                class: target.null@1
              preProcessors:
                10:
                  component: processor.set-values@1
                  config:
                    values:
                      title: Home
                20:
                  component: processor.acme.prefix@1
                  config:
                    field: title
                    prefix: 'Page: '
                30:
                  class: CPSIT\ImportExportCore\Processor\UnsetEmptyFieldsPreProcessor
                  config:
                    fields: subtitle
                40:
                  component: processor.target-id@1
                  config:
                    namespace: pages
                    sourceIdField: uid
          sets:
            all:
              tasks: pages
        YAML;

    public function testCreatesTaskFromConfigurationWithIdentifiers(): void
    {
        $set = $this->createSet(ContainerFactory::create(self::addPrefixPreProcessor(...)));

        $task = $set->getTasks()['pages'];
        self::assertInstanceOf(NullDataSource::class, $task->getSource());
        self::assertInstanceOf(NullDataTarget::class, $task->getTarget());
        $preProcessors = $task->getPreProcessors();
        self::assertInstanceOf(SetValuesPreProcessor::class, $preProcessors[10]);
        self::assertInstanceOf(PrefixPreProcessor::class, $preProcessors[20]);
        self::assertInstanceOf(UnsetEmptyFieldsPreProcessor::class, $preProcessors[30]);
        self::assertInstanceOf(TargetIdPreProcessor::class, $preProcessors[40]);

        $record = ['uid' => 1, 'title' => 'x'];
        foreach ([10, 20] as $position) {
            $record = $preProcessors[$position]->process($record);
        }
        self::assertSame(['uid' => 1, 'title' => 'Page: Home'], $record);
    }

    public function testEveryTaskGetsOwnComponents(): void
    {
        $container = ContainerFactory::create(self::addPrefixPreProcessor(...));

        $first = $this->createSet($container)->getTasks()['pages'];
        $second = $this->createSet($container)->getTasks()['pages'];

        self::assertNotSame($first->getPreProcessors()[10], $second->getPreProcessors()[10]);
        self::assertNotSame($container->get(SetValuesPreProcessor::class), $first->getPreProcessors()[10]);
    }

    public function testApplicationReplacesCoreIdentifier(): void
    {
        $container = ContainerFactory::create(static function (ContainerBuilder $container): void {
            self::addPrefixPreProcessor($container);
            $container->register(ReplacingSetValuesPreProcessor::class)->setAutoconfigured(true)->setPublic(true);
        });

        $task = $this->createSet($container)->getTasks()['pages'];

        self::assertInstanceOf(ReplacingSetValuesPreProcessor::class, $task->getPreProcessors()[10]);
    }

    public function testUnknownIdentifierFailsWhenTaskIsCreated(): void
    {
        $taskFactory = ContainerFactory::create()->get(TransferTaskFactory::class);
        self::assertInstanceOf(TransferTaskFactory::class, $taskFactory);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(ComponentRegistry::UNKNOWN_IDENTIFIER_EXCEPTION_CODE);
        $this->expectExceptionMessage('Available identifiers: source.csv@1, source.database@1, source.null@1, source.queue@1, source.xml@1.');

        $taskFactory->create('pages', ['source' => ['component' => 'source.missing@1'], 'target' => ['component' => 'target.null@1']]);
    }

    private static function addPrefixPreProcessor(ContainerBuilder $container): void
    {
        $container->register(PrefixPreProcessor::class)->setAutoconfigured(true)->setPublic(true);
    }

    private function createSet(\Psr\Container\ContainerInterface $container): TransferSet
    {
        $configuration = Yaml::parse(self::CONFIGURATION);
        self::assertIsArray($configuration);
        $setFactory = $container->get(TransferSetFactory::class);
        self::assertInstanceOf(TransferSetFactory::class, $setFactory);

        return $setFactory->create('all', $configuration['import']['sets']['all'], $configuration['import']['tasks']);
    }
}
