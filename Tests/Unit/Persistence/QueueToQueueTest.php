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

namespace CPSIT\ImportExportCore\Tests\Unit\Persistence;

use CPSIT\ImportExportCore\Dbal\Queue\DbalQueueRepository;
use CPSIT\ImportExportCore\Dbal\Schema\SchemaInstaller;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Persistence\DataTargetQueue;
use CPSIT\ImportExportCore\Pipeline\PostProcessorInterface;
use CPSIT\ImportExportCore\Queue\InMemoryQueueRepository;
use CPSIT\ImportExportCore\Queue\QueueItem;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\Checkpoint;
use CPSIT\ImportExportCore\State\InMemoryCheckpointStore;
use CPSIT\ImportExportCore\Tests\Unit\Dbal\ConnectionFactoryTrait;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ArraySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Service/Fixtures/Components.php';

/**
 * A task that reads the queue "news" and writes the queue "other": the target
 * writes each record at once, so a failure in a later batch leaves the items
 * of earlier batches finished.
 */
class QueueToQueueTest extends TestCase
{
    use ConnectionFactoryTrait;

    /**
     * @return array<string, array{\Closure(): QueueRepositoryInterface}>
     */
    public static function repositoryProvider(): array
    {
        return [
            'in memory' => [static fn (): QueueRepositoryInterface => new InMemoryQueueRepository()],
            'dbal' => [static function (): QueueRepositoryInterface {
                $connection = self::createConnection();
                $repository = new DbalQueueRepository($connection);
                (new SchemaInstaller($connection))->install($repository);

                return $repository;
            }],
        ];
    }

    public function testTargetIsBatchAware(): void
    {
        self::assertInstanceOf(BatchAwareInterface::class, new DataTargetQueue(new InMemoryQueueRepository()));
    }

    /**
     * Records of batches written before the failure stay enqueued, and their
     * items are finished; only the items of the failed batch are failed.
     *
     * @param \Closure(): QueueRepositoryInterface $createRepository
     */
    #[DataProvider('repositoryProvider')]
    public function testFailureInLaterBatchKeepsEarlierBatchesFinished(\Closure $createRepository): void
    {
        $repository = $createRepository();
        self::enqueue($repository, 1, 2, 3, 4, 5, 6);

        $error = self::drain($repository, failAtId: 5);

        self::assertInstanceOf(\UnexpectedValueException::class, $error);
        self::assertSame(1794400111, $error->getCode());
        self::assertSame(4, $repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $repository->count('news', QueueItemStatus::Processing));
        self::assertSame([1, 2, 3, 4], self::claimIds($repository, 'other'));
    }

    /**
     * Records of the failed batch written before the failure stay enqueued.
     * When the failed items are enqueued again, the next run skips them as
     * duplicates and writes the others; no record is enqueued twice.
     *
     * @param \Closure(): QueueRepositoryInterface $createRepository
     */
    #[DataProvider('repositoryProvider')]
    public function testFailedItemsEnqueuedAgainAreWrittenOnce(\Closure $createRepository): void
    {
        $repository = $createRepository();
        self::enqueue($repository, 1, 2, 3, 4, 5, 6);

        self::assertInstanceOf(\UnexpectedValueException::class, self::drain($repository, failAtId: 6));
        self::assertSame(4, $repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $repository->count('news', QueueItemStatus::Failed));
        self::assertSame(5, $repository->count('other', QueueItemStatus::New));

        foreach ([5, 6] as $id) {
            self::assertTrue($repository->enqueue('news', ['id' => $id], true));
        }
        $result = new TaskResult();
        self::assertNull(self::drain($repository, result: $result));

        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(6, $repository->count('news', QueueItemStatus::Finished));
        self::assertSame(0, $repository->count('news', QueueItemStatus::Failed));
        self::assertSame([1, 2, 3, 4, 5, 6], self::claimIds($repository, 'other'));
    }

    /**
     * With a checkpoint store, a task writing a queue saves a checkpoint after
     * each batch and continues after it in the next run. Record 3 of the
     * failed batch was enqueued before the failure and is skipped as
     * duplicate.
     */
    public function testTaskWritingQueueResumesFromCheckpoint(): void
    {
        $repository = new InMemoryQueueRepository();
        $checkpoints = new InMemoryCheckpointStore();
        $processor = new DataTransferProcessor(2, checkpointStore: $checkpoints);
        $records = [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]];

        try {
            $processor->process(self::createTask(new ArraySource($records), $repository, 'fill', failAtId: 4));
            self::fail('Expected the target to fail');
        } catch (\UnexpectedValueException) {
        }
        self::assertEquals(new Checkpoint('fill', 1, 2), $checkpoints->get('fill'));

        $result = new TaskResult();
        $processor->process(self::createTask(new ArraySource($records), $repository, 'fill'), $result);

        self::assertSame(3, $result->getStatistics()->getRead());
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertTrue($checkpoints->get('fill')->isInitial());
        self::assertSame([1, 2, 3, 4, 5], self::claimIds($repository, 'other'));
    }

    private static function enqueue(QueueRepositoryInterface $repository, int ...$ids): void
    {
        foreach ($ids as $id) {
            $repository->enqueue('news', ['id' => $id]);
        }
    }

    /**
     * Runs the task from "news" (limit 6) to "other" in batches of 2.
     */
    private static function drain(
        QueueRepositoryInterface $repository,
        int $failAtId = 0,
        TaskResult $result = new TaskResult()
    ): ?\Throwable {
        $source = new DataSourceQueue($repository);
        $source->setConfiguration(['identifier' => 'news', 'limit' => 6]);
        try {
            (new DataTransferProcessor(2))->process(self::createTask($source, $repository, 'drain', $failAtId), $result);
        } catch (\RuntimeException $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * Task writing into the queue "other". The record with ID `$failAtId` is
     * converted to an object, which the target rejects with an exception.
     */
    private static function createTask(
        DataSourceInterface $source,
        QueueRepositoryInterface $repository,
        string $identifier,
        int $failAtId = 0
    ): TransferTask {
        $target = new DataTargetQueue($repository);
        $target->setConfiguration(['identifier' => 'other']);
        $task = new TransferTask();
        $task->setIdentifier($identifier);
        $task->setSource($source);
        $task->setTarget($target);
        $task->setPostProcessors([new class($failAtId) implements PostProcessorInterface {
            public function __construct(private readonly int $failAtId)
            {
            }

            public function process(mixed $convertedRecord, array $record): mixed
            {
                return ($record['id'] ?? null) === $this->failAtId ? (object)$record : $convertedRecord;
            }
        }]);

        return $task;
    }

    /**
     * Claims all new items of the queue and returns the IDs of their records.
     *
     * @return list<int>
     */
    private static function claimIds(QueueRepositoryInterface $repository, string $queue): array
    {
        return array_map(
            static fn (QueueItem $item): int => \is_int($item->data['id'] ?? null) ? $item->data['id'] : -1,
            $repository->claim($queue, 100)
        );
    }
}
