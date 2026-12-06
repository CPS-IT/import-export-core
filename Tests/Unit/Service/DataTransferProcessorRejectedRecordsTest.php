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
use CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor;
use CPSIT\ImportExportCore\State\IdMapSettings;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ArraySource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\BatchCompletingSource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\PartialBatchCompletingSource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingFilter;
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

            /**
             * @var list<int>
             */
            private array $rejectedPositions = [];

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
                $this->rejectedPositions = [];
                foreach ($this->pending as $position => $record) {
                    if ($record !== ['uid' => 2]) {
                        $this->written[] = $record;
                    } else {
                        $this->rejectedPositions[] = $position;
                    }
                }
                $this->pending = [];
            }

            public function isRejected(array|object $record, int $position): bool
            {
                return \in_array($position, $this->rejectedPositions, true);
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

        self::assertSame(['isRejected:7@0', 'isRejected:9@2'], $target->log);
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
        self::assertSame('100', $this->idMap->get('pages', '7')->targetId);
        self::assertFalse($this->idMap->has('pages', '9'));
    }

    /**
     * The queue source marks the item of a rejected record as failed, the
     * items of the other records of the batch as finished.
     */
    public function testQueueSourceFailsItemsOfRejectedRecords(): void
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
        // the items were finished or failed after their batches.
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame(2, $repository->count('pages', QueueItemStatus::Finished));
        self::assertSame(1, $repository->count('pages', QueueItemStatus::Failed));
        self::assertSame(0, $repository->count('pages', QueueItemStatus::Processing));
        self::assertFalse($this->idMap->has('pages', '7'));
    }

    /**
     * Items of records skipped by a filter or because `persist()` returned
     * `false` are finished; only the item of the rejected record is failed,
     * and `complete()` does not finish it afterwards.
     */
    public function testQueueSourceFinishesItemsOfSkippedRecords(): void
    {
        $repository = new InMemoryQueueRepository();
        foreach ([1, 2, 3, 4] as $id) {
            $repository->enqueue('pages', ['id' => $id, 'uid' => $id]);
        }
        $source = new DataSourceQueue($repository);
        $source->setConfiguration(['identifier' => 'pages']);
        $filter = new RejectingFilter();
        $filter->rejectedIds = [1];
        $target = new RejectingFlushingTarget();
        $target->skippedIds = [2];
        $target->rejectedIds = [3];
        $task = $this->createTask([], $target, false);
        $task->setSource($source);
        $task->setFilters([$filter]);

        $result = $this->createSubject(4)->process($task);

        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(3, $result->getStatistics()->getSkipped());
        self::assertSame(3, $repository->count('pages', QueueItemStatus::Finished));
        self::assertSame(1, $repository->count('pages', QueueItemStatus::Failed));
        self::assertSame(0, $repository->count('pages', QueueItemStatus::Processing));
    }

    /**
     * Positions count from 0 in each batch and include records skipped before
     * the rejected one; records `persist()` did not accept are not part of
     * them. Batches without rejected records get `completeBatch()`.
     */
    public function testSourceGetsPositionsOfRejectedRecordsPerBatch(): void
    {
        $records = [];
        foreach ([1, 2, 3, 4, 5, 6, 7] as $id) {
            $records[] = ['id' => $id, 'uid' => $id];
        }
        $source = new PartialBatchCompletingSource($records);
        $filter = new RejectingFilter();
        $filter->rejectedIds = [1];
        $target = new RejectingFlushingTarget();
        $target->skippedIds = [4];
        $target->rejectedIds = [2, 3, 6];
        $task = $this->createTask([], $target, false);
        $task->setSource($source);
        $task->setFilters([$filter]);

        $this->createSubject(3)->process($task);

        self::assertSame(['completeBatchExcept:3:1,2', 'completeBatchExcept:3:2', 'completeBatch:1'], $source->log);
    }

    /**
     * The non-batch-aware path records positions as well, but sources get no
     * batch completion for targets that are not batch aware.
     */
    public function testSourceGetsNoBatchCompletionForTargetThatIsNotBatchAware(): void
    {
        $source = new PartialBatchCompletingSource([['uid' => 7], ['uid' => 8]]);
        $target = new RejectingIdentifyingTarget();
        $target->rejectedIds = [8];
        $task = $this->createTask([], $target, false);
        $task->setSource($source);

        $result = $this->createSubject()->process($task);

        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame([], $source->log);
    }

    /**
     * Regression test for issue #232: of two records that are equal after
     * `TargetIdPreProcessor` removed the ID, only the rejected one is counted
     * as skipped and gets no mapping, and only its position is passed to the
     * source.
     */
    public function testBatchAwareTargetRejectsOneOfTwoEqualRecords(): void
    {
        $source = new PartialBatchCompletingSource([['uid' => 7, 'title' => 'Weekly'], ['uid' => 8, 'title' => 'Weekly']]);
        $target = new RejectingFlushingTarget();
        $target->rejectedPositions = [1];
        $task = $this->createTask([], $target);
        $task->setSource($source);
        $task->setPreProcessors([$this->createTargetIdPreProcessor()]);

        $result = $this->createSubject()->process($task);

        self::assertSame(['completeBatchExcept:2:1'], $source->log);
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertSame('100', $this->idMap->get('pages', '7')->targetId);
        self::assertFalse($this->idMap->has('pages', '8'));
    }

    public function testTargetThatIsNotBatchAwareRejectsOneOfTwoEqualRecords(): void
    {
        $target = new RejectingIdentifyingTarget();
        $target->rejectedPositions = [0];
        $task = $this->createTask([['uid' => 7, 'title' => 'Weekly'], ['uid' => 8, 'title' => 'Weekly']], $target);
        $task->setPreProcessors([$this->createTargetIdPreProcessor()]);

        $result = $this->createSubject()->process($task);

        self::assertSame(['isRejected:@0', 'isRejected:@1'], $target->log);
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertFalse($this->idMap->has('pages', '7'));
        self::assertSame('100', $this->idMap->get('pages', '8')->targetId);
    }

    /**
     * After a failed task, the processor starts the next task at position 0,
     * also for a target that is not batch aware, whose positions otherwise
     * continue across batches.
     */
    public function testPositionsStartAtZeroAfterAFailedTask(): void
    {
        $subject = $this->createSubject(1);
        $target = new RejectingIdentifyingTarget();
        $target->failOnId = 9;
        try {
            $subject->process($this->createTask([['uid' => 7], ['uid' => 8], ['uid' => 9]], $target));
            self::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794600111, $exception->getCode());
        }
        $target->failOnId = null;
        $target->rejectedPositions = [0];

        $result = $subject->process($this->createTask([['uid' => 10], ['uid' => 11]], $target));

        self::assertSame(['isRejected:7@0', 'isRejected:8@1', 'fail', 'isRejected:10@0', 'isRejected:11@1'], $target->log);
        self::assertSame(1, $result->getStatistics()->getSkipped());
        self::assertFalse($this->idMap->has('pages', '10'));
        self::assertSame('102', $this->idMap->get('pages', '11')->targetId);
    }

    private function createTargetIdPreProcessor(): TargetIdPreProcessor
    {
        $preProcessor = new TargetIdPreProcessor($this->idMap);
        $preProcessor->setConfiguration(['namespace' => 'pages', 'sourceIdField' => 'uid']);

        return $preProcessor;
    }

    public function testSourceWithoutPartialCompletionGetsCompleteBatch(): void
    {
        $source = new BatchCompletingSource([['uid' => 7], ['uid' => 8], ['uid' => 9]]);
        $target = new RejectingFlushingTarget();
        $target->rejectedIds = [8];
        $task = $this->createTask([], $target, false);
        $task->setSource($source);

        $this->createSubject(2)->process($task);

        self::assertSame(['completeBatch:2', 'completeBatch:1'], $source->log);
    }

    /**
     * Positions of one batch are not passed with the next one.
     */
    public function testRejectedPositionsAreResetForEachBatch(): void
    {
        $source = new PartialBatchCompletingSource([['uid' => 7], ['uid' => 8], ['uid' => 9]]);
        $target = new RejectingFlushingTarget();
        $target->rejectedIds = [7];
        $task = $this->createTask([], $target, false);
        $task->setSource($source);

        $this->createSubject(1)->process($task);

        self::assertSame(['completeBatchExcept:1:0', 'completeBatch:1', 'completeBatch:1'], $source->log);
    }
}
