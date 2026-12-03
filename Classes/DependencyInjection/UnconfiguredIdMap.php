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

use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\State\IdMapInterface;
use CPSIT\ImportExportCore\State\IdMapping;

/**
 * Placeholder for `IdMapInterface` in containers built with `CoreServices`.
 * Every method throws, so that a missing ID map is noticed instead of
 * mappings being lost silently.
 *
 * @internal
 */
final class UnconfiguredIdMap implements IdMapInterface
{
    public const int EXCEPTION_CODE = 1794230060;

    public function set(IdMapping $mapping): void
    {
        throw $this->createException();
    }

    public function get(string $namespace, string $sourceId): IdMapping
    {
        throw $this->createException();
    }

    public function has(string $namespace, string $sourceId): bool
    {
        throw $this->createException();
    }

    public function all(string $namespace): iterable
    {
        throw $this->createException();
    }

    private function createException(): InvalidConfigurationException
    {
        return new InvalidConfigurationException(
            'No IdMapInterface configured; register an implementation in the container, '
            . 'e.g. CPSIT\\ImportExportCore\\Dbal\\State\\DbalIdMap, or CPSIT\\ImportExportCore\\State\\NullIdMap to keep no mappings.',
            self::EXCEPTION_CODE
        );
    }
}
