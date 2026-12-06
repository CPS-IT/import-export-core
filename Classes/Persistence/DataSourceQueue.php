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
 *   (`completeBatch()`), the items of that batch are marked as finished. If
 *   recording the ID mappings after `flushBatch()` fails, the written batch
 *   is marked as failed: enqueuing it again with `requeue` writes the records
 *   again. Records read in advance (`buildQueue()`) and runs that skip
 *   records for a checkpoint get no `completeBatch()`.
 *   `completeBatch()` and `completeBatchExcept()` assume one record per
 *   claimed item, returned in the order of `$claimed`; a subclass that
 *   returns records differently has to override both. Items of records that
 *   were skipped are marked as finished as well: records skipped by a
 *   filter, by a disabled target or because `persist()` returned `false`
 *   (e.g. a duplicate). They are not read again.
 * * Items of records that the target rejected after `flushBatch()`
 *   (`ReportsRejectedRecordsInterface`) are marked as failed instead
 *   (`completeBatchExcept()`): they are not read again either, but can be
 *   enqueued again with `requeue` to be processed again, like the items of a
 *   failed task. Before 0.10, they were marked as finished.
 * * After the task (`complete()`), all remaining claimed items are marked as
 *   finished.
 * * If the task fails (`fail()`), the items that were read and not finished
 *   are marked as failed: the batch that failed, or with a target that is not
 *   batch aware, all items read in the run. They have to be enqueued again
 *   with `requeue` to be processed again. Items that were claimed but not
 *   read yet are released first: they are set back to new, without claim
 *   token, and the next run claims them again. Releasing needs a repository
 *   implementing `ClaimReleasingQueueRepositoryInterface`; with other
 *   repositories, these items are marked as failed as well. If releasing or
 *   failing an item throws, the exception is passed on and the remaining
 *   items stay in processing until they are released.
 *
 * The source is not resumable (`NonResumableSourceInterface`): each run claims
 * new items, so the processor neither saves nor uses a checkpoint for it.
 *
 * Only items claimed by `getRecords()` of this class are released. Items that
 * a subclass adds to `$claimed` itself are treated as read: they are marked
 * as failed if the task fails, as before 0.8.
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
class DataSourceQueue implements DataSourceInterface, ConfigurableInterface, CompletableSourceInterface, PartialBatchCompletableSourceInterface, FailureAwareInterface, NonResumableSourceInterface
{
    use ConfigurableTrait;

    public const string KEY_IDENTIFIER = 'identifier';
    public const string KEY_LIMIT = 'limit';
    public const int DEFAULT_LIMIT = 10;

    /**
     * Claimed items not finished, failed or released yet, in the order
     * claimed
     *
     * @var array<array-key, QueueItem>
     */
    protected array $claimed = [];

    /**
     * Keys in `$claimed` of the items claimed by `getRecords()` whose records
     * were not returned yet
     *
     * @var array<array-key, true>
     */
    private array $unread = [];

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
        $keys = [];
        foreach ($items as $item) {
            $this->claimed[] = $item;
            $key = array_key_last($this->claimed);
            $keys[] = $key;
            $this->unread[$key] = true;
        }
        foreach ($keys as $key) {
            if (!isset($this->unread[$key], $this->claimed[$key])) {
                // released or failed in the meantime
                continue;
            }
            unset($this->unread[$key]);
            yield $this->claimed[$key]->data;
        }
    }

    /**
     * Marks the first `$recordCount` items that were read and are not finished
     * yet as finished.
     */
    public function completeBatch(int $recordCount, ResultInterface $result): void
    {
        $this->completeBatchExcept($recordCount, [], $result);
    }

    /**
     * Like `completeBatch()`, but marks the items at `$rejectedPositions`
     * (counted from 0 among these `$recordCount` items) as failed instead of
     * finished.
     *
     * @param list<int<0, max>> $rejectedPositions
     */
    public function completeBatchExcept(int $recordCount, array $rejectedPositions, ResultInterface $result): void
    {
        $rejected = array_fill_keys($rejectedPositions, true);
        $position = 0;
        foreach ($this->claimed as $key => $item) {
            if ($position >= $recordCount) {
                break;
            }
            if (isset($this->unread[$key])) {
                continue;
            }
            if (isset($rejected[$position++])) {
                $this->failItem($item);
            } else {
                $this->completeItem($item);
            }
            unset($this->claimed[$key]);
        }
    }

    /**
     * Marks all remaining claimed items as finished.
     */
    public function complete(ResultInterface $result): void
    {
        foreach ($this->claimed as $key => $item) {
            $this->completeItem($item);
            unset($this->claimed[$key], $this->unread[$key]);
        }
        $this->claimed = [];
        $this->unread = [];
    }

    /**
     * Releases the items not read yet (marks them as failed if the repository
     * cannot release single items), then marks the other claimed items as
     * failed. Releasing comes first, so that items not read are not left in
     * processing if failing an item throws, e.g. because the connection is
     * gone.
     */
    public function fail(\Throwable $error): void
    {
        $claimed = $this->claimed;
        $unread = $this->unread;
        $this->claimed = [];
        $this->unread = [];
        $read = [];
        foreach ($claimed as $key => $item) {
            if (!isset($unread[$key])) {
                $read[] = $item;
            } elseif ($this->repository instanceof ClaimReleasingQueueRepositoryInterface) {
                $this->repository->releaseClaimed($item);
            } else {
                $this->failItem($item);
            }
        }
        foreach ($read as $item) {
            $this->failItem($item);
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
}
