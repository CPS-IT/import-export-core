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

namespace CPSIT\ImportExportCore\Processor;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Pipeline\ProcessedRecordFilterInterface;

/**
 * Skips records in which one of the configured fields is empty. A field is
 * empty if it is missing or its value is `null`, `''`, `0`, `'0'` or `[]`.
 * Other values, e.g. `false`, `0.0` or `' '`, are not empty.
 *
 * The filter runs after the pre-processors, so it checks the pre-processed
 * record, e.g. a reference that `processor.resolve-reference@1` with
 * `onMissing: empty` could not resolve. Skipped records are counted as
 * skipped and get no ID mapping. Sources that return all records in each run
 * return them again in the next run; with `source.queue@1`, the items of
 * skipped records are marked as finished like the others.
 */
#[AsComponent('filter.not-empty@1')]
final class NotEmptyFilter implements ProcessedRecordFilterInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    private const array EMPTY_VALUES = [null, '', 0, '0', []];

    public function isConfigurationValid(array $configuration): bool
    {
        return null !== FieldList::parse($configuration['fields'] ?? null);
    }

    /**
     * For a record that no pre-processor changed.
     */
    public function accepts(array $record): bool
    {
        return $this->acceptsProcessed($record, $record);
    }

    public function acceptsProcessed(array $record, array $sourceRecord): bool
    {
        foreach (FieldList::parse($this->configuration['fields']) ?? [] as $field) {
            if (!\array_key_exists($field, $record) || \in_array($record[$field], self::EMPTY_VALUES, true)) {
                return false;
            }
        }

        return true;
    }
}
