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

namespace CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Sets a value.
 *
 * Configuration:
 *
 * - `field` (string, required): the field
 *   to set
 */
#[AsComponent('processor.acme.valid@1', deprecated: 'processor.acme.valid@2')]
#[AsComponent('processor.acme.valid@2')]
final class ValidPreProcessor implements PreProcessorInterface
{
    public function process(array $record): array
    {
        return $record;
    }
}
