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

namespace CPSIT\ImportExportCore\Tests\Unit\DependencyInjection\Fixtures;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Pre-processor with an identifier, for container tests.
 */
#[AsComponent('processor.acme.prefix@1')]
final class PrefixPreProcessor implements PreProcessorInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public function isConfigurationValid(array $configuration): bool
    {
        return isset($configuration['field']) && \is_string($configuration['field']);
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

/**
 * Pre-processor without the attribute, registered with the tag only.
 */
final class UntaggedPreProcessor implements PreProcessorInterface
{
    public function process(array $record): array
    {
        return $record;
    }
}

/**
 * Pre-processor with two versions of its identifier; @1 is deprecated.
 */
#[AsComponent('processor.acme.versioned@1', deprecated: 'processor.acme.versioned@2')]
#[AsComponent('processor.acme.versioned@2')]
final class VersionedPreProcessor implements PreProcessorInterface
{
    public function process(array $record): array
    {
        return $record;
    }
}

/**
 * Replaces the identifier of a core pre-processor.
 */
#[AsComponent('processor.set-values@1', replace: true)]
final class ReplacingSetValuesPreProcessor implements PreProcessorInterface
{
    public function process(array $record): array
    {
        return $record;
    }
}

/**
 * Data target, registered under an identifier of the wrong role in tests.
 */
final class PlainTarget implements DataTargetInterface
{
    public function persist(array|object $object, ?array $configuration = null): bool
    {
        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
    }
}
