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

namespace CPSIT\ImportExportCore\Tests\Unit\Dbal\Queue;

use CPSIT\ImportExportCore\Dbal\ConnectionRegistry;
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;
use CPSIT\ImportExportCore\Dbal\Queue\DbalQueueRepository;
use CPSIT\ImportExportCore\Dbal\Schema\SchemaInstaller;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Pipeline\InitializerInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\Checkpoint;
use CPSIT\ImportExportCore\State\InMemoryCheckpointStore;
use CPSIT\ImportExportCore\Tests\Unit\Dbal\ConnectionFactoryTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * A queue source and a DBAL target on the same connection: if the task fails,
 * the target rolls back its batch, the items of committed batches are
 * finished, the items of the failed batch are failed and the items not read
 * yet are released.
 */
class QueueToDbalFailureTest extends TestCase
{
    use ConnectionFactoryTrait;

    private Connection $connection;

    private DbalQueueRepository $repository;

    protected function setUp(): void
    {
        $this->connection = self::createConnection();
        $this->repository = new DbalQueueRepository($this->connection);
        (new SchemaInstaller($this->connection))->install($this->repository);
        $this->connection->executeStatement('CREATE TABLE news (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
        foreach ([1, 2, 3, 4] as $id) {
            $this->repository->enqueue('news', ['id' => $id, 'title' => 'News ' . $id]);
        }
    }

    private function createTask(int $failAtId, int $limit = 4): TransferTask
    {
        $connections = new ConnectionRegistry(['default' => $this->connection]);
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news', 'limit' => $limit]);
        $target = new DataTargetDBAL($connections);
        $target->setConfiguration(['table' => 'news', 'key' => ['id']]);
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $task->setSource($source);
        $task->setTarget($target);
        $task->setPreProcessors([new class($failAtId) implements PreProcessorInterface {
            public function __construct(private readonly int $failAtId)
            {
            }

            public function process(array $record): array
            {
                if ($record['id'] === $this->failAtId) {
                    throw new \RuntimeException('Record broken');
                }

                return $record;
            }
        }]);

        return $task;
    }

    private function countRows(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM news');

        return is_numeric($count) ? (int)$count : -1;
    }

    /**
     * @return list<int>
     */
    private function fetchIds(): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn('SELECT id FROM news ORDER BY id'));
    }

    /**
     * IDs of the records of the queue items with the status
     *
     * @return list<int>
     */
    private function idsWithStatus(QueueItemStatus $status): array
    {
        $ids = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT data FROM import_export_queue_item WHERE status = ? ORDER BY id',
            [$status->value]
        ) as $data) {
            $record = json_decode((string)$data, true, 512, JSON_THROW_ON_ERROR);
            $ids[] = \is_array($record) && \is_int($record['id'] ?? null) ? $record['id'] : -1;
        }

        return $ids;
    }

    public function testClaimedItemsAreFailedAndOpenBatchIsRolledBack(): void
    {
        try {
            (new DataTransferProcessor(10))->process($this->createTask(3), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Record broken', $exception->getMessage());
        }

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(0, $this->countRows());
        self::assertSame(4, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    public function testItemsOfCommittedBatchesAreFinishedAndOfFailedBatchFailed(): void
    {
        try {
            (new DataTransferProcessor(2))->process($this->createTask(4), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException) {
        }

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([1, 2], $this->fetchIds());
        self::assertSame([1, 2], $this->idsWithStatus(QueueItemStatus::Finished));
        self::assertSame([3, 4], $this->idsWithStatus(QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    public function testItemsNotReadAreReleased(): void
    {
        try {
            (new DataTransferProcessor(2))->process($this->createTask(2), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, $this->countRows());
        self::assertSame([1, 2], $this->idsWithStatus(QueueItemStatus::Failed));
        self::assertSame([3, 4], $this->idsWithStatus(QueueItemStatus::New));
        self::assertSame(
            ['', ''],
            $this->connection->fetchFirstColumn(
                'SELECT claim_token FROM import_export_queue_item WHERE status = ? ORDER BY id',
                [QueueItemStatus::New->value]
            )
        );

        $result = (new DataTransferProcessor(2))->process($this->createTask(0), new TaskResult());

        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame([3, 4], $this->fetchIds());
        self::assertSame([3, 4], $this->idsWithStatus(QueueItemStatus::Finished));
    }

    /**
     * A queue source claims new items in each run, so a checkpoint of a failed
     * run must not be applied to the next run: no claimed item may be skipped
     * and marked as finished without being written.
     */
    public function testNextRunAfterFailureDoesNotSkipNewlyClaimedItems(): void
    {
        foreach ([5, 6] as $id) {
            $this->repository->enqueue('news', ['id' => $id, 'title' => 'News ' . $id]);
        }
        $processor = new DataTransferProcessor(1, checkpointStore: new InMemoryCheckpointStore());

        try {
            $processor->process($this->createTask(3, 3), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException) {
        }
        self::assertSame(2, $this->countRows());
        self::assertSame([1, 2], $this->idsWithStatus(QueueItemStatus::Finished));
        self::assertSame([3], $this->idsWithStatus(QueueItemStatus::Failed));

        $result = $processor->process($this->createTask(0, 3), new TaskResult());

        self::assertSame(3, $result->getStatistics()->getPersisted());
        self::assertSame([1, 2, 4, 5, 6], $this->fetchIds());
        self::assertSame([1, 2, 4, 5, 6], $this->idsWithStatus(QueueItemStatus::Finished));
        self::assertSame([3], $this->idsWithStatus(QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    /**
     * A checkpoint left by 0.7.0 or 0.7.1 for a queue task is ignored and
     * removed after the next successful run.
     */
    public function testStaleCheckpointOfQueueTaskIsIgnoredAndCleared(): void
    {
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('drain', 2, 2));
        $task = $this->createTask(0);
        $initializer = new class implements InitializerInterface {
            public ?bool $resumed = null;

            public function initialize(TaskContext $context): void
            {
                $this->resumed = $context->isResumed();
            }
        };
        $task->setInitializers([$initializer]);

        $result = (new DataTransferProcessor(2, checkpointStore: $checkpoints))->process($task, new TaskResult());

        self::assertFalse($initializer->resumed);
        self::assertSame(4, $result->getStatistics()->getPersisted());
        self::assertSame([1, 2, 3, 4], $this->fetchIds());
        self::assertSame(4, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertTrue($checkpoints->get('drain')->isInitial());
    }

    public function testFailedQueueRunSavesNoCheckpoint(): void
    {
        $checkpoints = new InMemoryCheckpointStore();

        try {
            (new DataTransferProcessor(1, checkpointStore: $checkpoints))->process($this->createTask(4), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException) {
        }

        self::assertSame([1, 2, 3], $this->fetchIds());
        self::assertTrue($checkpoints->get('drain')->isInitial());
    }

    public function testFailedQueueRunDoesNotApplyStaleCheckpoint(): void
    {
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('drain', 2, 2));

        try {
            (new DataTransferProcessor(1, checkpointStore: $checkpoints))->process($this->createTask(4), new TaskResult());
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException) {
        }

        self::assertSame([1, 2, 3], $this->fetchIds());
        self::assertSame([4], $this->idsWithStatus(QueueItemStatus::Failed));
        $checkpoint = $checkpoints->get('drain');
        self::assertSame(2, $checkpoint->batchNumber);
        self::assertSame(2, $checkpoint->recordsProcessed);
    }
}
