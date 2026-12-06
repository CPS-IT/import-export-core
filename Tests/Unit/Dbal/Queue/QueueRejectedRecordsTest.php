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

use CPSIT\ImportExportCore\Dbal\Queue\DbalQueueRepository;
use CPSIT\ImportExportCore\Dbal\Schema\SchemaInstaller;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\InMemoryCheckpointStore;
use CPSIT\ImportExportCore\Tests\Unit\Dbal\ConnectionFactoryTrait;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingFlushingTarget;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Service/Fixtures/Components.php';

/**
 * A queue source on SQLite and a target that rejects records after
 * `flushBatch()`: the items of rejected records are failed and can be
 * enqueued again with `requeue`.
 */
class QueueRejectedRecordsTest extends TestCase
{
    use ConnectionFactoryTrait;

    private Connection $connection;

    private DbalQueueRepository $repository;

    protected function setUp(): void
    {
        $this->connection = self::createConnection();
        $this->repository = new DbalQueueRepository($this->connection);
        (new SchemaInstaller($this->connection))->install($this->repository);
        foreach ([1, 2, 3, 4, 5] as $uid) {
            $this->repository->enqueue('news', ['uid' => $uid]);
        }
    }

    private function createTask(RejectingFlushingTarget $target): TransferTask
    {
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news', 'limit' => 10]);
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $task->setSource($source);
        $task->setTarget($target);

        return $task;
    }

    /**
     * UIDs of the records of the queue items with the status
     *
     * @return list<int>
     */
    private function uidsWithStatus(QueueItemStatus $status): array
    {
        $uids = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT data FROM import_export_queue_item WHERE status = ? ORDER BY id',
            [$status->value]
        ) as $data) {
            $record = json_decode((string)$data, true, 512, JSON_THROW_ON_ERROR);
            $uids[] = \is_array($record) && \is_int($record['uid'] ?? null) ? $record['uid'] : -1;
        }

        return $uids;
    }

    public function testItemsOfRejectedRecordsAreFailedAndCanBeRequeued(): void
    {
        $target = new RejectingFlushingTarget();
        $target->skippedIds = [2];
        $target->rejectedIds = [3, 5];
        $processor = new DataTransferProcessor(2, checkpointStore: new InMemoryCheckpointStore());

        $result = $processor->process($this->createTask($target));

        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(3, $result->getStatistics()->getSkipped());
        self::assertSame([1, 2, 4], $this->uidsWithStatus(QueueItemStatus::Finished));
        self::assertSame([3, 5], $this->uidsWithStatus(QueueItemStatus::Failed));
        self::assertSame([], $this->uidsWithStatus(QueueItemStatus::Processing));

        foreach ([3, 5] as $uid) {
            self::assertTrue($this->repository->enqueue('news', ['uid' => $uid], true));
        }
        $result = $processor->process($this->createTask(new RejectingFlushingTarget()));

        self::assertSame(2, $result->getStatistics()->getRead());
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame([1, 2, 3, 4, 5], $this->uidsWithStatus(QueueItemStatus::Finished));
    }
}
