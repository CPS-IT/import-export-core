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
 * Marker interface for data sources whose runs must not continue from a
 * checkpoint, e.g. sources that claim new records in each run, such as a
 * queue.
 *
 * By default, a task with a batch aware target saves a checkpoint after each
 * batch, and the next run after a failure skips the records already processed
 * (or continues from the cursor of a `ResumableSourceInterface` source). For a
 * source that returns other records in each run, this would skip records that
 * were never processed; a source that marks its records as done would mark
 * them as finished without writing them.
 *
 * `DataTransferProcessor` neither uses nor saves a checkpoint for a task whose
 * source implements this interface, also if it implements
 * `ResumableSourceInterface`. A checkpoint saved for the task earlier is
 * ignored and cleared when the task completed. The source keeps track of its
 * progress itself, e.g. by the status of its items.
 */
interface NonResumableSourceInterface
{
}
