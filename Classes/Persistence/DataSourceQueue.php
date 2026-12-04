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

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Queue\ClaimAwareQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\ClaimReleasingQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\QueueItem;
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;

/**
 * Reads up to `limit` new records from a queue and claims them.
 *
 * The source keeps track of each claimed item: it is read once its record
 * was returned to the processor (records are returned one by one, and the
 * processor reads only as many as it needs for the current batch).
 *
 * * After each batch that a target implementing `BatchAwareInterface` wrote
 *   (`completeBatch()`), the items of that batch are marked as finished.
 * * After the task (`complete()`), all remaining claimed items are marked as
 *   finished.
 * * If the task fails (`fail()`), the items that were read and not finished
 *   are marked as failed: the batch that failed, or with a target that is not
 *   batch aware, all items read in the run. They have to be enqueued again
 *   with `requeue` to be processed again. Items that were claimed but not
 *   read yet are released: they are set back to new, without claim token,
 *   and the next run claims them again. Releasing needs a repository
 *   implementing `ClaimReleasingQueueRepositoryInterface`; with other
 *   repositories, these items are marked as failed as well.
 *
 * If the repository implements `ClaimAwareQueueRepositoryInterface`, only
 * items still in processing with the claim of the run are marked as finished,
 * failed or released; items released and claimed again, finished or failed in
 * the meantime are left as they are, and items that no longer exist are
 * skipped without an exception. An item released or enqueued again with
 * `requeue` while the run processes it stays new and is processed again by a
 * later run.
 */
#[AsComponent('source.queue@1')]
class DataSourceQueue implements DataSourceInterface, ConfigurableInterface, CompletableSourceInterface, BatchCompletableSourceInterface, FailureAwareInterface
{
    use ConfigurableTrait;

    public const string KEY_IDENTIFIER = 'identifier';
    public const string KEY_LIMIT = 'limit';
    public const int DEFAULT_LIMIT = 10;

    /**
     * Claimed items whose records were not read yet, in the order claimed
     *
     * @var array<string, QueueItem>
     */
    protected array $claimed = [];

    /**
     * Claimed items whose records were read and that are not finished yet, in
     * the order read
     *
     * @var array<string, QueueItem>
     */
    protected array $read = [];

    public function __construct(protected readonly QueueRepositoryInterface $repository)
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        if (!isset($configuration[self::KEY_IDENTIFIER])
            || !\is_string($configuration[self::KEY_IDENTIFIER])
            || $configuration[self::KEY_IDENTIFIER] === ''
        ) {
            return false;
        }

        return !isset($configuration[self::KEY_LIMIT])
            || (\is_int($configuration[self::KEY_LIMIT]) && $configuration[self::KEY_LIMIT] > 0);
    }

    /**
     * Claims the items when the first record is requested. An item counts as
     * read when its record is returned.
     *
     * @return \Generator<array<mixed>>
     */
    public function getRecords(array $configuration): iterable
    {
        $queue = $configuration[self::KEY_IDENTIFIER];
        $limit = $configuration[self::KEY_LIMIT] ?? self::DEFAULT_LIMIT;
        if (!\is_string($queue) || !\is_int($limit)) {
            return;
        }

        $items = $this->repository->claim($queue, $limit);
        foreach ($items as $item) {
            $this->claimed[$this->key($item)] = $item;
        }
        foreach ($items as $item) {
            $key = $this->key($item);
            if (!isset($this->claimed[$key])) {
                // released or failed in the meantime
                continue;
            }
            unset($this->claimed[$key]);
            $this->read[$key] = $item;
            yield $item->data;
        }
    }

    /**
     * Marks the first `$recordCount` items read and not finished yet as
     * finished.
     */
    public function completeBatch(int $recordCount, ResultInterface $result): void
    {
        foreach ($this->read as $key => $item) {
            if ($recordCount-- < 1) {
                break;
            }
            $this->completeItem($item);
            unset($this->read[$key]);
        }
    }

    /**
     * Marks all remaining claimed items as finished.
     */
    public function complete(ResultInterface $result): void
    {
        foreach ([...$this->read, ...$this->claimed] as $key => $item) {
            $this->completeItem($item);
            unset($this->read[$key], $this->claimed[$key]);
        }
    }

    /**
     * Marks the items read and not finished yet as failed and releases the
     * items not read yet (marks them as failed if the repository cannot
     * release single items).
     */
    public function fail(\Throwable $error): void
    {
        $read = $this->read;
        $claimed = $this->claimed;
        $this->read = [];
        $this->claimed = [];
        foreach ($read as $item) {
            $this->failItem($item);
        }
        foreach ($claimed as $item) {
            if ($this->repository instanceof ClaimReleasingQueueRepositoryInterface) {
                $this->repository->releaseClaimed($item);
            } else {
                $this->failItem($item);
            }
        }
    }

    protected function completeItem(QueueItem $item): void
    {
        if ($this->repository instanceof ClaimAwareQueueRepositoryInterface) {
            $this->repository->completeClaimed($item);
        } else {
            $this->repository->complete($item);
        }
    }

    protected function failItem(QueueItem $item): void
    {
        if ($this->repository instanceof ClaimAwareQueueRepositoryInterface) {
            $this->repository->failClaimed($item);
        } else {
            $this->repository->fail($item);
        }
    }

    private function key(QueueItem $item): string
    {
        return $item->queue . "\0" . $item->id;
    }
}
