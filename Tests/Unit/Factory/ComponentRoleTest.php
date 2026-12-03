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

use CPSIT\ImportExportCore\Component\PreProcessor\PreProcessorInterface as LegacyPreProcessorInterface;
use CPSIT\ImportExportCore\Factory\ComponentRole;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\ConverterInterface;
use CPSIT\ImportExportCore\Pipeline\FilterInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\InitializerInterface;
use CPSIT\ImportExportCore\Pipeline\PostProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComponentRoleTest extends TestCase
{
    /**
     * @return array<string, array{ComponentRole, string, class-string, string, bool}>
     */
    public static function roleProvider(): array
    {
        return [
            'initializer' => [ComponentRole::Initializer, 'initializer', InitializerInterface::class, 'initializers', true],
            'source' => [ComponentRole::Source, 'source', DataSourceInterface::class, 'source', false],
            'filter' => [ComponentRole::Filter, 'filter', FilterInterface::class, 'filters', true],
            'pre-processor' => [ComponentRole::PreProcessor, 'processor', PreProcessorInterface::class, 'preProcessors', true],
            'converter' => [ComponentRole::Converter, 'converter', ConverterInterface::class, 'converters', true],
            'post-processor' => [ComponentRole::PostProcessor, 'post-processor', PostProcessorInterface::class, 'postProcessors', true],
            'target' => [ComponentRole::Target, 'target', DataTargetInterface::class, 'target', false],
            'finisher' => [ComponentRole::Finisher, 'finisher', FinisherInterface::class, 'finishers', true],
        ];
    }

    /**
     * @param class-string $interface
     */
    #[DataProvider('roleProvider')]
    public function testDescribesRole(ComponentRole $role, string $prefix, string $interface, string $taskKey, bool $isList): void
    {
        self::assertSame($prefix, $role->prefix());
        self::assertSame($interface, $role->interface());
        self::assertSame($taskKey, $role->taskKey());
        self::assertSame($isList, $role->isList());
        self::assertSame($role, ComponentRole::from($prefix));
        self::assertSame($role, ComponentRole::tryFromInterface($interface));
    }

    public function testCoversAllRoles(): void
    {
        self::assertCount(\count(ComponentRole::cases()), self::roleProvider());
    }

    public function testFindsNoRoleForOtherInterfaces(): void
    {
        self::assertNull(ComponentRole::tryFromInterface(LegacyPreProcessorInterface::class));
        self::assertNull(ComponentRole::tryFromInterface(\Countable::class));
    }
}
