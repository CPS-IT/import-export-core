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

namespace CPSIT\ImportExportCore\Schema;

/**
 * A violation of the schema of a component by its configuration
 */
final readonly class ConfigurationViolation
{
    /**
     * @param string $path path of the option in `config`, keys separated by dots, e.g. `rules.0.field`; empty for `config` itself
     */
    public function __construct(
        public string $path,
        public string $message,
    ) {
    }

    /**
     * The path with the prefix `config`, e.g. `config.rules.0`
     */
    public function describePath(): string
    {
        return $this->path === '' ? 'config' : 'config.' . $this->path;
    }
}
