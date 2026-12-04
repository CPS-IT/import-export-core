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

namespace CPSIT\ImportExportCore\Queue;

/**
 * Claim aware queue repositories that can release a single claimed item.
 *
 * `DataSourceQueue` uses it if the repository implements it: when a task
 * fails, the items the run claimed but did not read yet are released, so that
 * the next run claims them again. Without it, they are marked as failed.
 */
interface ClaimReleasingQueueRepositoryInterface extends ClaimAwareQueueRepositoryInterface
{
    /**
     * Sets the item back to new and removes its claim token if it is still in
     * processing with the claim token of `$item`.
     *
     * @return bool whether the item was released; false if it does not exist,
     *              has no claim token, or is not claimed with it
     */
    public function releaseClaimed(QueueItem $item): bool;
}
