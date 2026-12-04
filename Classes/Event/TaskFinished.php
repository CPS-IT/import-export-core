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

namespace CPSIT\ImportExportCore\Event;

use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Domain\Model\TransferTaskInterface;

/**
 * Dispatched after the finishers of a task ran and its checkpoint was
 * cleared, only if the task succeeded up to this point. A failed task
 * dispatches `TaskFailed` instead. If a listener of this event throws, the
 * exception ends the task, and `TaskFailed` is dispatched after this event.
 */
final readonly class TaskFinished
{
    /**
     * @param int $recordCount records read for this task
     */
    public function __construct(
        public TransferTaskInterface $task,
        public string $taskKey,
        public int $recordCount,
        public ResultInterface $result,
    ) {
    }
}
