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
 * Dispatched when an exception ends a task, including an exception of a
 * finisher, before the exception is passed on. Target and source were told
 * (`FailureAwareInterface::fail()`) and the checkpoint was handled before;
 * their error messages are in the result. `TaskFinished` is not dispatched
 * for the task.
 *
 * Also dispatched if the task fails before it started, e.g. because it has
 * no target; `TaskStarted` was not dispatched then. If a listener of
 * `TaskFinished` throws, the task fails after `TaskFinished` was dispatched,
 * and this event follows it.
 *
 * Not dispatched for exceptions of `DataTransferProcessor::buildQueue()`,
 * which reads records in advance, outside of `process()`.
 */
final readonly class TaskFailed
{
    public function __construct(
        public TransferTaskInterface $task,
        public string $taskKey,
        public ResultInterface $result,
        public \Throwable $exception,
    ) {
    }
}
