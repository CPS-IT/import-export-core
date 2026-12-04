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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Adds the tags of `#[AsComponent]` to the definitions of the core
 * components (`CoreServices::COMPONENTS`) that have no tag yet, e.g.
 * because they are not autoconfigured.
 *
 * Register it with `PassConfig::TYPE_BEFORE_OPTIMIZATION` and the priority
 * `PRIORITY` (100). It then runs after the autoconfiguration of Symfony and
 * before passes with a priority from 1 to 99, which can remove tags, and
 * before `ComponentPass` (priority 0):
 *
 * ```php
 * $container->addCompilerPass(new CoreComponentTagPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, CoreComponentTagPass::PRIORITY);
 * $container->addCompilerPass(new ComponentPass());
 * ```
 */
final class CoreComponentTagPass implements CompilerPassInterface
{
    public const int PRIORITY = 100;

    public function __construct(private readonly string $tag = ComponentPass::TAG)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        ComponentPass::tagFromAttributes($container, CoreServices::COMPONENTS, $this->tag);
    }
}
