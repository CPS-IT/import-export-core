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

use CPSIT\ImportExportCore\Domain\Model\ResultInterface;

/**
 * Data sources implementing this interface are told when a batch of their
 * records was written.
 *
 * `DataTransferProcessor` calls `completeBatch()` after each batch, after
 * `flushBatch()` of the target, the ID mappings of the batch and the event
 * `BatchProcessed`, and before the checkpoint is saved. `$recordCount` is the
 * number of records of the batch: the next `$recordCount` records that
 * `getRecords()` returned in this run and that were not part of an earlier
 * batch, including records skipped by a filter, by a disabled target,
 * because `persist()` returned `false` or because the target rejected them
 * (`ReportsRejectedRecordsInterface`).
 *
 * To keep this count exact, it is called only if all of the following hold:
 *
 * * the target implements `BatchAwareInterface` (other targets may hold the
 *   records until `persistAll()`);
 * * the records were read from the source during the run, not passed with
 *   `withQueue()` or read in advance with `buildQueue()`;
 * * the run skips no records for a checkpoint (a resumed run of a source
 *   that is not resumable reads records of the earlier run again and drops
 *   them before the first batch).
 *
 * Sources implementing `PartialBatchCompletableSourceInterface` get
 * `completeBatchExcept()` instead for batches with records the target
 * rejected.
 *
 * If a batch fails, including the ID mappings after `flushBatch()`, it is
 * not called for that batch. `CompletableSourceInterface::complete()` is
 * still called once after `persistAll()`.
 */
interface BatchCompletableSourceInterface
{
    public function completeBatch(int $recordCount, ResultInterface $result): void;
}
