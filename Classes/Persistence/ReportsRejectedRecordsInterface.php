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
 * The processor identifies the record by its position, as in
 * `IdentifyingTargetInterface::getTargetId()`: the 0-based index of the
 * `persist()` call that received it, counting every call of `persist()`,
 * also those that returned `false`. Records that were skipped before
 * `persist()`, e.g. by a filter or a disabled target, are not counted.
 *
 * * Batch aware targets (`BatchAwareInterface`): positions count from the
 *   `flushBatch()` before the current batch, so the first record of each
 *   batch that is passed to `persist()` has position 0. The processor asks
 *   after `flushBatch()`, about the batch that was just flushed.
 * * Other targets: positions count from the start of the transfer (the
 *   task), so the first `persist()` call of a task has position 0 and the
 *   positions continue across batches. The processor asks right after
 *   `persist()`. A target that is used for more than one task starts
 *   counting again after `persistAll()`, and has to implement
 *   `FailureAwareInterface` and start counting again in `fail()`: after a
 *   failed task, `persistAll()` is not called, but the processor starts
 *   the next task at 0.
 *
 * The processor starts again at 0 for each task, also after a task failed
 * (targets implementing `FailureAwareInterface` get `fail()` then). A task
 * run from a listener of the outer task, e.g. of `BatchProcessed`, gets its
 * own positions; it must not use the target instance of the outer task:
 * its `persistAll()` would make the target start counting again, while the
 * processor continues the positions of the outer task. Equal records, e.g.
 * two new records without ID, have different positions: a target has to
 * identify the record by its position, not by its value.
 */
interface ReportsRejectedRecordsInterface
{
    /**
     * Whether the target did not write the record.
     *
     * @param array<mixed>|object $record the record as passed to `persist()`
     * @param int<0, max> $position the 0-based index of the `persist()` call that received the record: for batch aware targets within the batch that was just flushed (counted from the `flushBatch()` before it), for other targets since the start of the transfer
     */
    public function isRejected(array|object $record, int $position): bool;
}
