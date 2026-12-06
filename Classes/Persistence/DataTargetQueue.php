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
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;

/**
 * Writes records into a queue. Records that are already in the queue (same
 * checksum, see `QueueItem::checksum()`) are skipped, or set back to new with
 * `allowUpdate`. The checksum depends on the order of the fields: the same
 * values in another order are another record. Skipped records are counted
 * as skipped in the statistics of the result, not as persisted.
 *
 * A record that cannot be encoded as JSON, e.g. with a string that is not
 * valid UTF-8, throws the `JsonException` of the repository (the repositories
 * of the core encode with `QueueItem::encode()`); it is not wrapped in a
 * `PersistenceException`.
 *
 * Each record is written to the repository in `persist()`; the target has no
 * transaction. It is batch aware (`BatchAwareInterface`), so that the
 * processor knows that a batch was written once it is processed:
 *
 * * With a source implementing `BatchCompletableSourceInterface`, e.g.
 *   `DataSourceQueue` in a queue-to-queue task, the items of each batch are
 *   finished after the batch. If a later batch fails, only the items of that
 *   batch are failed; the records of earlier batches stay enqueued and their
 *   items stay finished. Records of the failed batch that were enqueued
 *   before the failure stay in the queue as well: when the failed items are
 *   enqueued again and processed, these records are skipped as duplicates,
 *   or set back to new with `allowUpdate`. Records read in advance
 *   (`buildQueue()`) get no `completeBatch()`: if such a task fails, all
 *   items read are failed, as before.
 * * With a checkpoint store, a checkpoint is saved after each batch, and a
 *   failed task continues after the last written batch in its next run.
 *   Tasks whose source implements `NonResumableSourceInterface`, such as
 *   `DataSourceQueue`, get no checkpoint, since each run returns other records.
 *
 * This relies on the repository writing each record in `enqueue()`, as
 * `InMemoryQueueRepository` and `DbalQueueRepository` do. `flushBatch()`
 * does nothing.
 */
#[AsComponent('target.queue@1')]
class DataTargetQueue implements DataTargetInterface, ConfigurableInterface, BatchAwareInterface
{
    use ConfigurableTrait;

    public const string KEY_IDENTIFIER = 'identifier';
    public const string KEY_ALLOW_UPDATE = 'allowUpdate';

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

        return !isset($configuration[self::KEY_ALLOW_UPDATE]) || \is_bool($configuration[self::KEY_ALLOW_UPDATE]);
    }

    /**
     * @throws \JsonException if the repository cannot encode the record, e.g. `DbalQueueRepository` and `InMemoryQueueRepository`
     * @return bool whether the record was added or set back to new; `false`
     *              for a record already in the queue without `allowUpdate`,
     *              which the processor counts as skipped
     */
    public function persist(array|object $object, ?array $configuration = null): bool
    {
        if (!\is_array($object)) {
            throw new \UnexpectedValueException(
                \sprintf('Only arrays can be written into a queue, got %s.', get_debug_type($object)),
                1794400111
            );
        }
        $configuration ??= $this->configuration;
        $queue = $configuration[self::KEY_IDENTIFIER] ?? '';
        if (!\is_string($queue) || $queue === '') {
            throw new \UnexpectedValueException('Missing queue identifier.', 1794400112);
        }

        return $this->repository->enqueue($queue, $object, ($configuration[self::KEY_ALLOW_UPDATE] ?? false) === true);
    }

    /**
     * Does nothing: the records of the batch were written in `persist()`.
     */
    public function flushBatch(ResultInterface $result): void
    {
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
    }
}
