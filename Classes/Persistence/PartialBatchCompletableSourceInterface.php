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
 * Data sources implementing this interface are told which records of a
 * completed batch the target rejected, e.g. so that a queue can keep the
 * items of these records instead of finishing them.
 *
 * `DataTransferProcessor` calls `completeBatchExcept()` instead of
 * `completeBatch()`, under the same conditions and at the same time (see
 * `BatchCompletableSourceInterface`), if the target rejected at least one
 * record of the batch (`ReportsRejectedRecordsInterface`). Batches without
 * rejected records still get `completeBatch()`.
 *
 * `$rejectedPositions` are the positions of the rejected records in the batch,
 * counted from 0 in the order in which `getRecords()` returned them, in
 * ascending order. Records skipped by a filter, by a disabled target or
 * because `persist()` returned `false` (e.g. a duplicate) are not part of it:
 * the target did not write them on purpose.
 *
 * The processor asks the target for each record (`isRejected()`), and array
 * records are compared by value: identical array records in one batch
 * cannot be told apart. If the target rejects one of two identical records,
 * the positions of both are passed, e.g. both queue items are failed. This
 * errs on the safe side: enqueued again, the accepted record is written
 * again.
 */
interface PartialBatchCompletableSourceInterface extends BatchCompletableSourceInterface
{
    /**
     * @param int $recordCount the number of records of the batch, including the rejected ones
     * @param non-empty-list<int<0, max>> $rejectedPositions positions of the rejected records in the batch
     */
    public function completeBatchExcept(int $recordCount, array $rejectedPositions, ResultInterface $result): void;
}
