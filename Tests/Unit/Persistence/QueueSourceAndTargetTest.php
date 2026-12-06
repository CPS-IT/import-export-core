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

use CPSIT\ImportExportCore\Component\DisableableInterface;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetQueue;
use CPSIT\ImportExportCore\Persistence\NonResumableSourceInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;
use CPSIT\ImportExportCore\Queue\ClaimAwareQueueRepositoryInterface;
use CPSIT\ImportExportCore\Queue\InMemoryQueueRepository;
use CPSIT\ImportExportCore\Queue\QueueItem;
use CPSIT\ImportExportCore\Queue\QueueItemStatus;
use CPSIT\ImportExportCore\Queue\QueueRepositoryInterface;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ArraySource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\InMemoryTarget;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RejectingFilter;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ToObjectConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Service/Fixtures/Components.php';

class QueueSourceAndTargetTest extends TestCase
{
    private InMemoryQueueRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryQueueRepository();
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function sourceConfigurationProvider(): array
    {
        return [
            'identifier only' => [['identifier' => 'news'], true],
            'with limit' => [['identifier' => 'news', 'limit' => 5], true],
            'missing identifier' => [[], false],
            'empty identifier' => [['identifier' => ''], false],
            'limit not an int' => [['identifier' => 'news', 'limit' => '5'], false],
            'limit zero' => [['identifier' => 'news', 'limit' => 0], false],
        ];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('sourceConfigurationProvider')]
    public function testValidatesSourceConfiguration(array $configuration, bool $expected): void
    {
        self::assertSame($expected, (new DataSourceQueue($this->repository))->isConfigurationValid($configuration));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function targetConfigurationProvider(): array
    {
        return [
            'identifier only' => [['identifier' => 'news'], true],
            'with allowUpdate' => [['identifier' => 'news', 'allowUpdate' => true], true],
            'missing identifier' => [[], false],
            'allowUpdate not a bool' => [['identifier' => 'news', 'allowUpdate' => '1'], false],
        ];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('targetConfigurationProvider')]
    public function testValidatesTargetConfiguration(array $configuration, bool $expected): void
    {
        self::assertSame($expected, (new DataTargetQueue($this->repository))->isConfigurationValid($configuration));
    }

    /**
     * Each run claims new items, so the processor must not apply a
     * checkpoint of an earlier run.
     */
    public function testSourceIsNotResumable(): void
    {
        self::assertInstanceOf(NonResumableSourceInterface::class, new DataSourceQueue($this->repository));
    }

    public function testSourceClaimsAndCompletesItems(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $subject = new DataSourceQueue($this->repository);

        $records = iterator_to_array($subject->getRecords(['identifier' => 'news', 'limit' => 1]), false);

        self::assertSame([['id' => 1]], $records);
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Processing));

        $subject->complete(new TaskResult());
        $subject->complete(new TaskResult());

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::New));
    }

    public function testSourceUsesDefaultLimit(): void
    {
        for ($id = 1; $id <= 12; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }

        $records = iterator_to_array((new DataSourceQueue($this->repository))->getRecords(['identifier' => 'news']), false);

        self::assertCount(DataSourceQueue::DEFAULT_LIMIT, $records);
    }

    public function testTargetEnqueuesRecords(): void
    {
        $subject = new DataTargetQueue($this->repository);
        $subject->setConfiguration(['identifier' => 'news']);

        self::assertTrue($subject->persist(['id' => 1]));
        self::assertFalse($subject->persist(['id' => 1]));
        self::assertTrue($subject->persist(['id' => 1], ['identifier' => 'news', 'allowUpdate' => true]));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::New));
    }

    /**
     * Records already in the queue are not written: they count as skipped,
     * not as persisted, and are not collected in the result.
     */
    public function testDuplicatesCountAsSkipped(): void
    {
        $queueTarget = new DataTargetQueue($this->repository);
        $queueTarget->setConfiguration(['identifier' => 'news']);
        $task = new TransferTask();
        $task->setIdentifier('fill');
        $task->setSource(new ArraySource([['id' => 1], ['id' => 2], ['id' => 1]]));
        $task->setTarget($queueTarget);
        $processor = new DataTransferProcessor();

        $first = $processor->process($task, new TaskResult());
        $second = $processor->process($task, new TaskResult());

        self::assertSame(2, $first->getStatistics()->getPersisted());
        self::assertSame(1, $first->getStatistics()->getSkipped());
        self::assertSame([['id' => 1], ['id' => 2]], $first->toArray());
        self::assertSame(3, $second->getStatistics()->getRead());
        self::assertSame(0, $second->getStatistics()->getPersisted());
        self::assertSame(3, $second->getStatistics()->getSkipped());
        self::assertSame([], $second->toArray());
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::New));
    }

    public function testDuplicatesCountAsPersistedWithAllowUpdate(): void
    {
        $queueTarget = new DataTargetQueue($this->repository);
        $queueTarget->setConfiguration(['identifier' => 'news', 'allowUpdate' => true]);
        $task = new TransferTask();
        $task->setIdentifier('fill');
        $task->setSource(new ArraySource([['id' => 1], ['id' => 1]]));
        $task->setTarget($queueTarget);

        $result = (new DataTransferProcessor())->process($task, new TaskResult());

        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(0, $result->getStatistics()->getSkipped());
    }

    public function testTargetRejectsObjects(): void
    {
        $subject = new DataTargetQueue($this->repository);
        $subject->setConfiguration(['identifier' => 'news']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794400111);

        $subject->persist(new \stdClass());
    }

    public function testTargetRequiresQueueIdentifier(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794400112);

        (new DataTargetQueue($this->repository))->persist(['id' => 1]);
    }

    public function testStagedTransfer(): void
    {
        $processor = new DataTransferProcessor();

        $fill = new TransferTask();
        $fill->setIdentifier('fill');
        $fill->setSource(new ArraySource([['id' => 1], ['id' => 2], ['id' => 3]]));
        $queueTarget = new DataTargetQueue($this->repository);
        $queueTarget->setConfiguration(['identifier' => 'news']);
        $fill->setTarget($queueTarget);

        $target = new InMemoryTarget();
        $drain = new TransferTask();
        $drain->setIdentifier('drain');
        $queueSource = new DataSourceQueue($this->repository);
        $queueSource->setConfiguration(['identifier' => 'news', 'limit' => 2]);
        $drain->setSource($queueSource);
        $drain->setTarget($target);

        $processor->process($fill);
        $processor->process($fill);
        self::assertSame(3, $this->repository->count('news', QueueItemStatus::New));

        $processor->process($drain);
        self::assertSame([['id' => 1], ['id' => 2]], $target->persisted);
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Finished));

        $processor->process($drain);
        $processor->process($drain);
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $target->persisted);
        self::assertSame(3, $this->repository->count('news', QueueItemStatus::Finished));
    }

    public function testSourceMarksReadItemsAsFailedAndReleasesOthers(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $this->repository->enqueue('news', ['id' => 3]);
        $subject = new DataSourceQueue($this->repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 2]);
        self::assertInstanceOf(\Generator::class, $records);
        self::assertSame(['id' => 1], $records->current());

        $subject->fail(new \RuntimeException('Task failed'));
        $subject->fail(new \RuntimeException('Task failed'));
        $subject->complete(new TaskResult());

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::New));
        self::assertSame([['id' => 2], ['id' => 3]], array_map(
            static fn (QueueItem $item): array => $item->data,
            $this->repository->claim('news', 5)
        ));
    }

    public function testSourceMarksItemsNotReadAsFailedIfRepositoryCannotRelease(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $repository = new class($this->repository) implements ClaimAwareQueueRepositoryInterface {
            public function __construct(private readonly InMemoryQueueRepository $inner)
            {
            }

            public function claim(string $queue, int $limit): array
            {
                return $this->inner->claim($queue, $limit);
            }

            public function complete(QueueItem $item): void
            {
                $this->inner->complete($item);
            }

            public function completeClaimed(QueueItem $item): bool
            {
                return $this->inner->completeClaimed($item);
            }

            public function fail(QueueItem $item): void
            {
                $this->inner->fail($item);
            }

            public function failClaimed(QueueItem $item): bool
            {
                return $this->inner->failClaimed($item);
            }

            public function enqueue(string $queue, array $data, bool $requeue = false): bool
            {
                return $this->inner->enqueue($queue, $data, $requeue);
            }

            public function release(string $queue): int
            {
                throw new \LogicException('release() must not be called');
            }

            public function count(string $queue, QueueItemStatus $status): int
            {
                return $this->inner->count($queue, $status);
            }
        };
        $subject = new DataSourceQueue($repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 2]);
        self::assertInstanceOf(\Generator::class, $records);
        self::assertSame(['id' => 1], $records->current());

        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    public function testSourceDoesNotReleaseItemsReclaimedByAnotherRun(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $subject = new DataSourceQueue($this->repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 2]);
        self::assertInstanceOf(\Generator::class, $records);
        $records->current();
        $this->repository->release('news');
        $other = new DataSourceQueue($this->repository);
        iterator_to_array($other->getRecords(['identifier' => 'news', 'limit' => 2]), false);

        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Processing));
    }

    public function testCompleteBatchFinishesTheItemsOfTheBatch(): void
    {
        for ($id = 1; $id <= 5; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $subject = new DataSourceQueue($this->repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 5]);
        self::assertInstanceOf(\Generator::class, $records);
        $records->current();
        $records->next();

        $subject->completeBatch(2, new TaskResult());
        $records->next();
        $records->next();
        $subject->completeBatch(5, new TaskResult());
        $records->next();
        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(4, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    /**
     * Positions count among the items of the batch, after the items finished
     * by earlier batches; `complete()` leaves the failed items as they are.
     */
    public function testCompleteBatchExceptFailsItemsAtRejectedPositions(): void
    {
        for ($id = 1; $id <= 5; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $repository = self::recordingRepository($this->repository);
        $subject = new DataSourceQueue($repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 5]);
        self::assertInstanceOf(\Generator::class, $records);
        $records->current();
        $records->next();

        $subject->completeBatch(2, new TaskResult());
        $records->next();
        $records->next();
        $records->next();
        $subject->completeBatchExcept(3, [0, 2], new TaskResult());
        $subject->complete(new TaskResult());

        self::assertSame(['complete:1', 'complete:2', 'fail:3', 'complete:4', 'fail:5'], $repository->log);
        self::assertSame(3, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    /**
     * Items not read yet are not part of the batch: they are released by
     * `fail()`, not failed by `completeBatchExcept()`.
     */
    public function testCompleteBatchExceptSkipsItemsNotReadYet(): void
    {
        for ($id = 1; $id <= 3; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $subject = new DataSourceQueue($this->repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 3]);
        self::assertInstanceOf(\Generator::class, $records);
        $records->current();

        $subject->completeBatchExcept(2, [0, 1], new TaskResult());
        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::New));
    }

    /**
     * Records the IDs of the items passed to `complete()` and `fail()` and
     * delegates to the given repository.
     *
     * @return QueueRepositoryInterface&object{log: list<string>}
     */
    private static function recordingRepository(QueueRepositoryInterface $repository): QueueRepositoryInterface
    {
        return new class($repository) implements QueueRepositoryInterface {
            /**
             * @var list<string>
             */
            public array $log = [];

            public function __construct(private readonly QueueRepositoryInterface $repository)
            {
            }

            public function enqueue(string $queue, array $data, bool $requeue = false): bool
            {
                return $this->repository->enqueue($queue, $data, $requeue);
            }

            public function claim(string $queue, int $limit): array
            {
                return $this->repository->claim($queue, $limit);
            }

            public function complete(QueueItem $item): void
            {
                $this->log[] = 'complete:' . (string)$item->data['id'];
                $this->repository->complete($item);
            }

            public function fail(QueueItem $item): void
            {
                $this->log[] = 'fail:' . (string)$item->data['id'];
                $this->repository->fail($item);
            }

            public function release(string $queue): int
            {
                return $this->repository->release($queue);
            }

            public function count(string $queue, QueueItemStatus $status): int
            {
                return $this->repository->count($queue, $status);
            }
        };
    }

    /**
     * Records read in advance (`buildQueue()`) all count as read: they are
     * marked as failed if the task fails, not released.
     */
    public function testItemsReadInAdvanceAreFailedIfTaskFails(): void
    {
        for ($id = 1; $id <= 4; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news']);
        $task->setSource($source);
        $target = new DataTargetQueue($this->repository);
        $target->setConfiguration(['identifier' => 'other']);
        $task->setTarget($target);
        $task->setConverters([new ToObjectConverter()]);
        $processor = new DataTransferProcessor(1);
        $processor->withQueue(['drain' => iterator_to_array($source->getRecords(['identifier' => 'news']), false)]);

        try {
            $processor->process($task);
            self::fail('Expected exception');
        } catch (\UnexpectedValueException) {
        }

        self::assertSame(4, $this->repository->count('news', QueueItemStatus::Failed));
    }

    public function testSourceDoesNotFailItemsReclaimedByAnotherRun(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $subject = new DataSourceQueue($this->repository);
        iterator_to_array($subject->getRecords(['identifier' => 'news', 'limit' => 2]), false);
        $this->repository->release('news');
        $other = new DataSourceQueue($this->repository);
        iterator_to_array($other->getRecords(['identifier' => 'news', 'limit' => 1]), false);

        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Processing));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::New));
    }

    public function testSourceDoesNotCompleteItemsReclaimedByAnotherRun(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $subject = new DataSourceQueue($this->repository);
        iterator_to_array($subject->getRecords(['identifier' => 'news', 'limit' => 2]), false);
        $this->repository->release('news');
        $other = new DataSourceQueue($this->repository);
        iterator_to_array($other->getRecords(['identifier' => 'news', 'limit' => 1]), false);

        $subject->complete(new TaskResult());

        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Processing));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::New));

        $other->complete(new TaskResult());

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    public function testFailAfterPartialCompleteKeepsFinishedItems(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $this->repository->enqueue('news', ['id' => 3]);
        $repository = new class($this->repository) implements QueueRepositoryInterface {
            private int $completed = 0;

            public function __construct(private readonly InMemoryQueueRepository $inner)
            {
            }

            public function claim(string $queue, int $limit): array
            {
                return $this->inner->claim($queue, $limit);
            }

            public function complete(QueueItem $item): void
            {
                if (++$this->completed > 1) {
                    throw new \RuntimeException('Database gone');
                }
                $this->inner->complete($item);
            }

            public function fail(QueueItem $item): void
            {
                $this->inner->fail($item);
            }

            public function enqueue(string $queue, array $data, bool $requeue = false): bool
            {
                return $this->inner->enqueue($queue, $data, $requeue);
            }

            public function release(string $queue): int
            {
                return $this->inner->release($queue);
            }

            public function count(string $queue, QueueItemStatus $status): int
            {
                return $this->inner->count($queue, $status);
            }
        };
        $subject = new DataSourceQueue($repository);
        iterator_to_array($subject->getRecords(['identifier' => 'news']), false);

        try {
            $subject->complete(new TaskResult());
            self::fail('The complete error should be thrown.');
        } catch (\RuntimeException) {
        }
        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
    }

    public function testFailAfterPartialCompleteClaimedKeepsFinishedItems(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $this->repository->enqueue('news', ['id' => 3]);
        $repository = new class($this->repository) implements ClaimAwareQueueRepositoryInterface {
            private int $completed = 0;

            public function __construct(private readonly InMemoryQueueRepository $inner)
            {
            }

            public function claim(string $queue, int $limit): array
            {
                return $this->inner->claim($queue, $limit);
            }

            public function complete(QueueItem $item): void
            {
                throw new \LogicException('complete() must not be called');
            }

            public function completeClaimed(QueueItem $item): bool
            {
                if (++$this->completed > 1) {
                    throw new \RuntimeException('Database gone');
                }

                return $this->inner->completeClaimed($item);
            }

            public function fail(QueueItem $item): void
            {
                throw new \LogicException('fail() must not be called');
            }

            public function failClaimed(QueueItem $item): bool
            {
                return $this->inner->failClaimed($item);
            }

            public function enqueue(string $queue, array $data, bool $requeue = false): bool
            {
                return $this->inner->enqueue($queue, $data, $requeue);
            }

            public function release(string $queue): int
            {
                return $this->inner->release($queue);
            }

            public function count(string $queue, QueueItemStatus $status): int
            {
                return $this->inner->count($queue, $status);
            }
        };
        $subject = new DataSourceQueue($repository);
        iterator_to_array($subject->getRecords(['identifier' => 'news']), false);

        try {
            $subject->complete(new TaskResult());
            self::fail('The complete error should be thrown.');
        } catch (\RuntimeException) {
        }
        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
    }

    public function testItemsAreMarkedAsFailedIfTaskFails(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news']);
        $task->setSource($source);
        $target = new DataTargetQueue($this->repository);
        $target->setConfiguration(['identifier' => 'other']);
        $task->setTarget($target);
        $task->setConverters([new ToObjectConverter()]);

        try {
            (new DataTransferProcessor())->process($task);
            self::fail('Expected exception');
        } catch (\UnexpectedValueException) {
        }

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
    }

    /**
     * The items were completed before the finishers ran.
     */
    public function testItemsStayFinishedIfFinisherFails(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news']);
        $task->setSource($source);
        $task->setTarget(new InMemoryTarget());
        $task->setFinishers([new class implements FinisherInterface {
            public function finish(TaskContext $context): void
            {
                throw new \RuntimeException('Finisher broken', 1794800101);
            }
        }]);

        try {
            (new DataTransferProcessor())->process($task);
            self::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794800101, $exception->getCode());
        }

        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Failed));
    }

    /**
     * A batch aware target that does not write some records, reports itself
     * as disabled for others, and fails at a record or when flushing a batch.
     *
     * @param list<int> $notWritten
     * @param list<int> $disabled
     */
    private static function batchTarget(array $notWritten = [], array $disabled = [], int $failAtId = 0, int $failAtFlush = 0): DataTargetInterface&BatchAwareInterface
    {
        return new class($notWritten, $disabled, $failAtId, $failAtFlush) implements DataTargetInterface, BatchAwareInterface, DisableableInterface {
            private int $flushes = 0;

            /**
             * @param list<int> $notWritten
             * @param list<int> $disabled
             */
            public function __construct(
                private readonly array $notWritten,
                private readonly array $disabled,
                private readonly int $failAtId,
                private readonly int $failAtFlush,
            ) {
            }

            public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
            {
                return \in_array($record['id'] ?? null, $this->disabled, true);
            }

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                $id = \is_array($object) ? $object['id'] : null;
                if ($id === $this->failAtId) {
                    throw new \RuntimeException('Persisting failed', 1794500172);
                }

                return !\in_array($id, $this->notWritten, true);
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): bool
            {
                return true;
            }

            public function flushBatch(ResultInterface $result): void
            {
                if (++$this->flushes === $this->failAtFlush) {
                    throw new \RuntimeException('Flushing failed', 1794500173);
                }
            }
        };
    }

    /**
     * Runs a task reading the queue "news" with ids 1 to 6 (limit 6) in
     * batches of 2.
     */
    private function runBatchedTask(DataTargetInterface $target, ?RejectingFilter $filter = null): ?\Throwable
    {
        for ($id = 1; $id <= 6; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $task = new TransferTask();
        $task->setIdentifier('drain');
        $source = new DataSourceQueue($this->repository);
        $source->setConfiguration(['identifier' => 'news', 'limit' => 6]);
        $task->setSource($source);
        $task->setTarget($target);
        if ($filter !== null) {
            $task->setFilters([$filter]);
        }
        try {
            (new DataTransferProcessor(2))->process($task);
        } catch (\RuntimeException $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * Records skipped by a filter, by a disabled target or because persist()
     * returned false still belong to their batch.
     */
    public function testSkippedRecordsAtBatchBoundaryBelongToTheirBatch(): void
    {
        $filter = new RejectingFilter();
        $filter->rejectedIds = [2];
        $error = $this->runBatchedTask(self::batchTarget(notWritten: [3], disabled: [4], failAtId: 6), $filter);

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame(1794500172, $error->getCode());
        // batches [1, 2] and [3, 4] are finished, [5, 6] failed
        self::assertSame(4, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::New));
    }

    public function testFailureInFlushBatchFailsThatBatchAndReleasesUnreadItems(): void
    {
        $error = $this->runBatchedTask(self::batchTarget(failAtFlush: 2));

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame(1794500173, $error->getCode());
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Finished));
        self::assertSame(2, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::Processing));
        self::assertSame(
            [['id' => 5], ['id' => 6]],
            array_map(static fn (QueueItem $item): array => $item->data, $this->repository->claim('news', 10))
        );
    }

    /**
     * Subclasses that claim items in their own getRecords() as in 0.7 (push
     * into `$claimed`, yield) keep the 0.7 behaviour: all their items are
     * marked as failed, none is released.
     */
    public function testItemsClaimedBySubclassAreFailedNotReleased(): void
    {
        for ($id = 1; $id <= 3; ++$id) {
            $this->repository->enqueue('news', ['id' => $id]);
        }
        $subject = new class($this->repository) extends DataSourceQueue {
            public function getRecords(array $configuration): iterable
            {
                $items = $this->repository->claim('news', 3);
                array_push($this->claimed, ...$items);
                foreach ($items as $item) {
                    yield $item->data;
                }
            }
        };
        $records = $subject->getRecords([]);
        self::assertInstanceOf(\Generator::class, $records);
        self::assertSame(['id' => 1], $records->current());

        $subject->fail(new \RuntimeException('Task failed'));

        self::assertSame(3, $this->repository->count('news', QueueItemStatus::Failed));
        self::assertSame(0, $this->repository->count('news', QueueItemStatus::New));
    }

    public function testUnreadItemsAreReleasedEvenIfFailingThrows(): void
    {
        $this->repository->enqueue('news', ['id' => 1]);
        $this->repository->enqueue('news', ['id' => 2]);
        $repository = new class($this->repository) implements \CPSIT\ImportExportCore\Queue\ClaimReleasingQueueRepositoryInterface {
            public function __construct(private readonly InMemoryQueueRepository $inner)
            {
            }

            public function claim(string $queue, int $limit): array
            {
                return $this->inner->claim($queue, $limit);
            }

            public function complete(QueueItem $item): void
            {
                $this->inner->complete($item);
            }

            public function completeClaimed(QueueItem $item): bool
            {
                return $this->inner->completeClaimed($item);
            }

            public function fail(QueueItem $item): void
            {
                throw new \RuntimeException('Database gone');
            }

            public function failClaimed(QueueItem $item): bool
            {
                throw new \RuntimeException('Database gone');
            }

            public function releaseClaimed(QueueItem $item): bool
            {
                return $this->inner->releaseClaimed($item);
            }

            public function enqueue(string $queue, array $data, bool $requeue = false): bool
            {
                return $this->inner->enqueue($queue, $data, $requeue);
            }

            public function release(string $queue): int
            {
                return $this->inner->release($queue);
            }

            public function count(string $queue, QueueItemStatus $status): int
            {
                return $this->inner->count($queue, $status);
            }
        };
        $subject = new DataSourceQueue($repository);
        $records = $subject->getRecords(['identifier' => 'news', 'limit' => 2]);
        self::assertInstanceOf(\Generator::class, $records);
        $records->current();

        try {
            $subject->fail(new \RuntimeException('Task failed'));
            self::fail('The exception of failClaimed() should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Database gone', $exception->getMessage());
        }

        self::assertSame(1, $this->repository->count('news', QueueItemStatus::New));
        self::assertSame(1, $this->repository->count('news', QueueItemStatus::Processing));
    }
}
