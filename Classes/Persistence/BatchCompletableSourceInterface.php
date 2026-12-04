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
 * records was written: the processor calls `completeBatch()` after
 * `flushBatch()` of a target implementing `BatchAwareInterface` (and after
 * the ID mappings of the batch were recorded), with the number of records of
 * the batch. These are the next `$recordCount` records the source returned
 * and that were not part of an earlier batch, including records skipped by a
 * filter or by the target.
 *
 * It is not called for targets that are not batch aware, since they may hold
 * the records until `persistAll()`. `CompletableSourceInterface::complete()`
 * is still called once after `persistAll()`.
 */
interface BatchCompletableSourceInterface
{
    public function completeBatch(int $recordCount, ResultInterface $result): void;
}
