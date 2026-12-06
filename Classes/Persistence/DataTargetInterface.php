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

namespace CPSIT\ImportExportCore\Persistence;

use CPSIT\ImportExportCore\Component\ComponentInterface;

/**
 * Interface DataTargetInterface
 */
interface DataTargetInterface extends ComponentInterface
{
    /**
     * Persist both new and updated records.
     *
     * Return `false` if the record was not written, e.g. because it is
     * already in the target and is not updated. The processor counts it as
     * skipped instead of persisted, does not collect it in the result and
     * records no ID mapping for it. Any other return value, including `true`
     * and `null` (or no return value), means that the record was written or
     * will be written, e.g. on `flushBatch()` or `persistAll()`. A target
     * that finds out only later, e.g. in `flushBatch()`, that it did not
     * write a record reports it with `ReportsRejectedRecordsInterface`.
     *
     * @param array<mixed>|object $object Record to persist. Either an array or an object, depending on the target.
     * @param array<string, mixed> $configuration Configuration array.
     * @return mixed `false` if the record was not written
     */
    public function persist(array|object $object, ?array $configuration = null);

    /**
     * Persists all record or objects
     *
     * @param mixed $result Result of the task, usually a ResultInterface
     * @param array<string, mixed>|null $configuration
     * @return mixed
     */
    public function persistAll(mixed $result = null, ?array $configuration = null);
}
