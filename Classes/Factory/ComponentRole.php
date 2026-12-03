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

namespace CPSIT\ImportExportCore\Factory;

use CPSIT\ImportExportCore\Component\ComponentInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\ConverterInterface;
use CPSIT\ImportExportCore\Pipeline\FilterInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\InitializerInterface;
use CPSIT\ImportExportCore\Pipeline\PostProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Role of a component in a task.
 *
 * The value is the prefix of the component identifiers of the role, e.g.
 * `processor` in `processor.set-values@1`.
 */
enum ComponentRole: string
{
    case Initializer = 'initializer';
    case Source = 'source';
    case Filter = 'filter';
    case PreProcessor = 'processor';
    case Converter = 'converter';
    case PostProcessor = 'post-processor';
    case Target = 'target';
    case Finisher = 'finisher';

    /**
     * Prefix of the identifiers of the role.
     */
    public function prefix(): string
    {
        return $this->value;
    }

    /**
     * Interface a component of the role implements.
     *
     * @return class-string<ComponentInterface>
     */
    public function interface(): string
    {
        return match ($this) {
            self::Initializer => InitializerInterface::class,
            self::Source => DataSourceInterface::class,
            self::Filter => FilterInterface::class,
            self::PreProcessor => PreProcessorInterface::class,
            self::Converter => ConverterInterface::class,
            self::PostProcessor => PostProcessorInterface::class,
            self::Target => DataTargetInterface::class,
            self::Finisher => FinisherInterface::class,
        };
    }

    /**
     * Key of the role in the configuration of a task.
     */
    public function taskKey(): string
    {
        return match ($this) {
            self::Initializer => 'initializers',
            self::Source => 'source',
            self::Filter => 'filters',
            self::PreProcessor => 'preProcessors',
            self::Converter => 'converters',
            self::PostProcessor => 'postProcessors',
            self::Target => 'target',
            self::Finisher => 'finishers',
        };
    }

    /**
     * Tells if a task holds a list of components of the role (all roles
     * except source and target).
     */
    public function isList(): bool
    {
        return $this !== self::Source && $this !== self::Target;
    }

    /**
     * Returns the role whose interface is exactly `$interface`, or null.
     */
    public static function tryFromInterface(string $interface): ?self
    {
        foreach (self::cases() as $role) {
            if ($role->interface() === $interface) {
                return $role;
            }
        }

        return null;
    }
}
