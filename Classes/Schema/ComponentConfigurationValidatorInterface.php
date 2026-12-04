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
 * Validates the `config` map of a component against the schema of its
 * identifier, e.g. `processor.set-values@1`.
 */
interface ComponentConfigurationValidatorInterface
{
    /**
     * Whether a schema is registered for the identifier. Components without
     * a schema are not validated.
     */
    public function hasSchema(string $identifier): bool;

    /**
     * Options at the top level set to null count as not set.
     *
     * @param array<array-key, mixed> $configuration
     * @return list<ConfigurationViolation> empty if the configuration is valid or there is no schema for the identifier
     */
    public function validate(string $identifier, array $configuration): array;
}
