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

namespace CPSIT\ImportExportCore\DependencyInjection;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds a compiled container with the services of the core, for
 * applications without an own container and for tests.
 *
 * ```php
 * $container = ContainerFactory::create(static function (ContainerBuilder $container): void {
 *     $container->register(MyPreProcessor::class)->setAutowired(true)->setAutoconfigured(true)->setPublic(true);
 * });
 * $taskFactory = $container->get(TransferTaskFactory::class);
 * ```
 *
 * The callback runs after `CoreServices::configure()`, so it can add
 * services and change or replace the definitions of the core.
 * Applications with an own Symfony container call `CoreServices::configure()`
 * or register `ComponentPass` themselves.
 */
final class ContainerFactory
{
    /**
     * @param (callable(ContainerBuilder): void)|null $configure
     */
    public static function create(?callable $configure = null): ContainerInterface
    {
        $container = new ContainerBuilder();
        CoreServices::configure($container);
        if ($configure !== null) {
            $configure($container);
        }
        $container->compile();

        return $container;
    }
}
