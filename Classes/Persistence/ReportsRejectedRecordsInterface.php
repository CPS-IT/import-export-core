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

/**
 * Data targets implementing this interface report records that they accepted
 * in `persist()` but did not write, e.g. a file that the server of a file
 * target rejected when the batch was written.
 *
 * The processor asks for each record for which `persist()` did not return
 * `false`: for batch aware targets after `flushBatch()`, for other targets
 * right after `persist()`. A rejected record is counted as skipped instead of
 * persisted, is not collected in the result and gets no ID mapping; the
 * processor does not call `getTargetId()` of an `IdentifyingTargetInterface`
 * for it.
 *
 * Whether a rejected record is written again in a later run depends on the
 * source: with a source that returns all records in each run, ID map settings
 * and `UnchangedRecordFilter`, the record has no ID mapping and is passed
 * again. With a batch aware target, sources implementing
 * `PartialBatchCompletableSourceInterface` get the positions of the rejected
 * records of each batch: `DataSourceQueue` marks their items as failed, so
 * they can be enqueued again with `requeue`. Sources with their own change
 * tracking decide themselves.
 *
 * For batch aware targets, the processor counts the records of a batch that
 * `persist()` accepted and collects them in the result only after
 * `flushBatch()`: during `flushBatch()`, the result does not contain the
 * counts and records of the current batch yet. If `flushBatch()` throws,
 * these records are counted neither as persisted nor as skipped.
 *
 * The processor identifies the record by its position: the 0-based index of
 * the `persist()` call that received it, counting every call of
 * `persist()`, also those that returned `false`. For batch aware targets,
 * positions count from the last `flushBatch()`; for other targets, from the
 * start of the transfer (the task), across batches. The processor starts
 * again at 0 for each task, also after a task failed. These are the same
 * positions as in `IdentifyingTargetInterface::getTargetId()`. Equal
 * records have different positions: a target has to identify the record by
 * its position, not by its value.
 */
interface ReportsRejectedRecordsInterface
{
    /**
     * Whether the target did not write the record.
     *
     * @param array<mixed>|object $record the record as passed to `persist()`
     * @param int<0, max> $position the 0-based index of the `persist()` call that received the record, since the last `flushBatch()` for batch aware targets, since the start of the transfer for others
     */
    public function isRejected(array|object $record, int $position): bool;
}
