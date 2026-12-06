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

namespace CPSIT\ImportExportCore\Tests\Unit\Service;

use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Event\NullEventDispatcher;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\ReportsRejectedRecordsInterface;
use CPSIT\ImportExportCore\Queue\InMemoryQueueRepository;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\IdMapSettings;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ArraySource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingFlushingTarget;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingIdentifyingTarget;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ToObjectConverter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/Components.php';

/**
 * Targets implementing `ReportsRejectedRecordsInterface`.
 */
class DataTransferProcessorRejectedRecordsTest extends TestCase
{
    private InMemoryIdMap $idMap;

    protected function setUp(): void
    {
        $this->idMap = new InMemoryIdMap();
    }

    private function createSubject(int $batchSize = 3): DataTransferProcessor
    {
        return new DataTransferProcessor($batchSize, true, new NullEventDispatcher(), $this->idMap);
    }

    /**
     * @param iterable<mixed> $records
     */
    private function createTask(iterable $records, DataTargetInterface $target, bool $withIdMap = true): TransferTask
    {
        $task = new TransferTask();
        $task->setIdentifier('pages');
        $task->setSource(new ArraySource($records));
        $task->setTarget($target);
        if ($withIdMap) {
            $task->setIdMapSettings(new IdMapSettings('pages', 'uid'));
        }

        return $task;
    }

    /**
     * Object records are recognised by identity; the target is asked only
     * after `flushBatch()` (`RejectingFlushingTarget::isRejected()` throws
     * for records not flushed yet).
     */
    public function testBatchAwareTargetRejectsObjectRecordsAfterFlush(): void
    {
        $target = new RejectingFlushingTarget();
        $target->rejectedIds = [8];
        $task = $this->createTask([['id' => 1, 'uid' => 7], ['id' => 2, 'uid' => 8], ['id' => 3, 'uid' => 9]], $target);
        $task->setConverters([new ToObjectConverter()]);

        $result = $this->createSubject()->process($task);

        self::assertSame(['flush', 'isRejected:7', 'isRejected:8', 'isRejected:9'], $target->log);
        self::assertEquals([(object)['id' => 1, 'uid' => 7], (object)['id' => 3, 'uid' => 9]], $result->toArray());
        self::assertSame($target->records['100'], $result->toArray()[0]);
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame('100', $this->idMap->get('pages', '7')->targetId);
        self::assertFalse($this->idMap->has('pages', '8'));
        self::assertSame('101', $this->idMap->get('pages', '9')->targetId);
    }

    /**
     * The records the target accepted in the failed batch are counted neither
     * as persisted nor as skipped, and get no mapping; the target gets
     * `fail()` and the queue source no `completeBatch()`.
     */
    public function testRecordsOfBatchWhoseFlushFailsAreNotCounted(): void
    {
        $repository = new InMemoryQueueRepository();
        foreach ([7, 8] as $uid) {
            $repository->enqueue('pages', ['uid' => $uid]);
        }
        $source = new DataSourceQueue($repository);
        $source->setConfiguration(['identifier' => 'pages']);
        $target = new RejectingFlushingTarget();
        $target->failOnFlush = true;
        $target->skippedIds = [8];
        $task = $this->createTask([], $target);
        $task->setSource($source);
        $result = new TaskResult();

        try {
            $this->createSubject()->process($task, $result);
            self::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794600107, $exception->getCode());
        }

        self::assertSame(['flush', 'fail'], $target->log);
        self::assertSame(2, $result->getStatistics()->getRead());
        self::assertSame(0, $result->getStatistics()->getPersisted());
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame([], $result->toArray());
        self::assertFalse($this->idMap->has('pages', '7'));
        self::assertSame(0, $repository->count('pages', QueueItemStatus::Finished));
        self::assertSame(2, $repository->count('pages', QueueItemStatus::Failed));
    }

    public function testRejectingTargetDoesNotNeedToReportIds(): void
    {
        $target = new class() implements DataTargetInterface, BatchAwareInterface, ReportsRejectedRecordsInterface {
            /**
             * @var list<array<mixed>|object>
             */
            public array $written = [];

            /**
             * @var list<array<mixed>|object>
             */
            private array $pending = [];

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                $this->pending[] = $object;

                return true;
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): bool
            {
                return true;
            }

            public function flushBatch(ResultInterface $result): void
            {
                foreach ($this->pending as $record) {
                    if ($record !== ['uid' => 2]) {
                        $this->written[] = $record;
                    }
                }
                $this->pending = [];
            }

            public function isRejected(array|object $record): bool
            {
                return !\in_array($record, $this->written, true);
            }
        };

        $result = $this->createSubject(2)->process($this->createTask([['uid' => 1], ['uid' => 2], ['uid' => 3]], $target, false));

        self::assertSame([['uid' => 1], ['uid' => 3]], $result->toArray());
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(1, $result->getStatistics()->getSkipped());
    }

    public function testBatchAwareTargetIsNotAskedForRecordsPersistDidNotAccept(): void
    {
        $target = new RejectingFlushingTarget();
        $target->skippedIds = [8];
        $target->rejectedIds = [9];

        $result = $this->createSubject()->process($this->createTask([['uid' => 7], ['uid' => 8], ['uid' => 9]], $target));

        self::assertSame(['flush', 'isRejected:7', 'isRejected:9'], $target->log);
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
        self::assertSame([['uid' => 7]], $result->toArray());
    }

    public function testTargetThatIsNotBatchAwareIsNotAskedForRecordsPersistDidNotAccept(): void
    {
        $target = new RejectingIdentifyingTarget();
        $target->skippedIds = [8];
        $target->rejectedIds = [9];

        $result = $this->createSubject()->process($this->createTask([['uid' => 7], ['uid' => 8], ['uid' => 9]], $target));

        self::assertSame(['isRejected:7', 'isRejected:9'], $target->log);
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
        self::assertSame('100', $this->idMap->get('pages', '7')->targetId);
        self::assertFalse($this->idMap->has('pages', '9'));
    }

    /**
     * Current behaviour: the queue source marks the items of all records of a
     * completed batch as finished, also of rejected records, so they are not
     * read again.
     */
    public function testQueueSourceFinishesItemsOfRejectedRecords(): void
    {
        $repository = new InMemoryQueueRepository();
        foreach ([7, 8, 9] as $uid) {
            $repository->enqueue('pages', ['uid' => $uid]);
        }
        $source = new DataSourceQueue($repository);
        $source->setConfiguration(['identifier' => 'pages']);
        $target = new RejectingFlushingTarget();
        $target->rejectedIds = [7];
        $target->failOnPersistAll = true;
        $task = $this->createTask([], $target);
        $task->setSource($source);
        $result = new TaskResult();

        try {
            $this->createSubject(2)->process($task, $result);
            self::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794600106, $exception->getCode());
        }

        // persistAll() threw, so complete() of the source was not called:
        // completeBatch() of both batches finished all items, including the
        // one of the rejected record.
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame(3, $repository->count('pages', QueueItemStatus::Finished));
        self::assertSame(0, $repository->count('pages', QueueItemStatus::Failed));
        self::assertFalse($this->idMap->has('pages', '7'));
    }
}
