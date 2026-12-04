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

namespace CPSIT\ImportExportCore\DependencyInjection;

use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Queue\ClaimReleasingQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\QueueItem;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;

/**
 * Placeholder for `QueueRepositoryInterface`,
 * `ClaimAwareQueueRepositoryInterface` and
 * `ClaimReleasingQueueRepositoryInterface` in containers built with
 * `CoreServices`. Every method throws, so that a missing queue repository is
 * noticed instead of items being kept in memory only.
 *
 * @internal
 */
final class UnconfiguredQueueRepository implements ClaimReleasingQueueRepositoryInterface
{
    public const int EXCEPTION_CODE = 1794230061;

    public function enqueue(string $queue, array $data, bool $requeue = false): bool
    {
        throw $this->createException();
    }

    public function claim(string $queue, int $limit): array
    {
        throw $this->createException();
    }

    public function complete(QueueItem $item): void
    {
        throw $this->createException();
    }

    public function fail(QueueItem $item): void
    {
        throw $this->createException();
    }

    public function release(string $queue): int
    {
        throw $this->createException();
    }

    public function count(string $queue, QueueItemStatus $status): int
    {
        throw $this->createException();
    }

    public function failClaimed(QueueItem $item): bool
    {
        throw $this->createException();
    }

    public function completeClaimed(QueueItem $item): bool
    {
        throw $this->createException();
    }

    public function releaseClaimed(QueueItem $item): bool
    {
        throw $this->createException();
    }

    private function createException(): InvalidConfigurationException
    {
        return new InvalidConfigurationException(
            'No QueueRepositoryInterface configured; register an implementation in the container, '
            . 'e.g. CPSIT\\ImportExportCore\\Dbal\\Queue\\DbalQueueRepository.',
            self::EXCEPTION_CODE
        );
    }
}
