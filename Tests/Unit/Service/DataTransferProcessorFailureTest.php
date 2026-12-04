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
use CPSIT\ImportExportCore\Event\TaskFailed;
use CPSIT\ImportExportCore\Event\TaskFinished;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Exception\LegacyFinisherFailedException;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\CompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\EmptyRunAwareInterface;
use CPSIT\ImportExportCore\Persistence\FailureAwareInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\Checkpoint;
use CPSIT\ImportExportCore\State\CheckpointStoreInterface;
use CPSIT\ImportExportCore\State\InMemoryCheckpointStore;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\FalseReturningFinisher;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RecordingEventDispatcher;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\RecordingFinisher;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Sources and targets are told when a task fails.
 */
class DataTransferProcessorFailureTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $log = [];

    private function createSource(?\Throwable $failError = null): DataSourceInterface&FailureAwareInterface&CompletableSourceInterface
    {
        return new class($this->log, $failError) implements DataSourceInterface, FailureAwareInterface, CompletableSourceInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly ?\Throwable $failError)
            {
            }

            public function getRecords(array $configuration): iterable
            {
                yield ['id' => 1];
                yield ['id' => 2];
            }

            public function complete(ResultInterface $result): void
            {
                $this->log[] = 'source complete';
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'source fail: ' . $error->getMessage();
                if ($this->failError !== null) {
                    throw $this->failError;
                }
            }
        };
    }

    private function createTarget(?\Throwable $failError = null): DataTargetInterface&FailureAwareInterface
    {
        return new class($this->log, $failError) implements DataTargetInterface, FailureAwareInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly ?\Throwable $failError)
            {
            }

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                return true;
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): void
            {
                $this->log[] = 'target persistAll';
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'target fail: ' . $error->getMessage();
                if ($this->failError !== null) {
                    throw $this->failError;
                }
            }
        };
    }

    private function createTask(DataSourceInterface $source, DataTargetInterface $target): TransferTask
    {
        $task = new TransferTask();
        $task->setIdentifier('task');
        $task->setSource($source);
        $task->setTarget($target);

        return $task;
    }

    private function failingPreProcessor(\Throwable $error): PreProcessorInterface
    {
        return new class($error) implements PreProcessorInterface {
            public function __construct(private readonly \Throwable $error)
            {
            }

            public function process(array $record): array
            {
                throw $this->error;
            }
        };
    }

    /**
     * The target is told first, so that it can roll back its transaction
     * before the source updates its own state, e.g. on the same connection.
     */
    public function testNotifiesTargetThenSourceAndRethrowsOriginalException(): void
    {
        $error = new \RuntimeException('Record broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setPreProcessors([$this->failingPreProcessor($error)]);

        try {
            (new DataTransferProcessor())->process($task);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Record broken', 'source fail: Record broken'], $this->log);
    }

    public function testNotifiesSourceIfFailOfTargetThrows(): void
    {
        $error = new \RuntimeException('Record broken');
        $task = $this->createTask($this->createSource(), $this->createTarget(new \LogicException('Rollback failed')));
        $task->setPreProcessors([$this->failingPreProcessor($error)]);
        $result = new TaskResult();

        try {
            (new DataTransferProcessor())->process($task, $result);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Record broken', 'source fail: Record broken'], $this->log);
        self::assertTrue($result->hasMessageWithId(DataTransferProcessor::ERROR_FAIL_THREW));
    }

    private function failingFinisher(\Throwable $error): FinisherInterface
    {
        return new class($error) implements FinisherInterface {
            public function __construct(private readonly \Throwable $error)
            {
            }

            public function finish(TaskContext $context): void
            {
                throw $this->error;
            }
        };
    }

    /**
     * Target and source committed before the finishers ran and are not told.
     * The checkpoint is cleared, since all records were written, and
     * `TaskFinished` is not dispatched.
     */
    public function testDoesNotNotifyCommittedSourceAndTargetAndClearsCheckpointIfFinisherFails(): void
    {
        $error = new \RuntimeException('Finisher broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setFinishers([$this->failingFinisher($error)]);
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('task', 1, 0));
        $dispatcher = new class implements EventDispatcherInterface {
            /**
             * @var list<object>
             */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher, checkpointStore: $checkpoints))->process($task);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target persistAll', 'source complete'], $this->log);
        self::assertTrue($checkpoints->get('task')->isInitial());
        self::assertSame([], array_filter($dispatcher->events, static fn (object $event): bool => $event instanceof TaskFinished));
    }

    /**
     * The target committed, but the source did not complete: only the source
     * is told.
     */
    public function testNotifiesOnlySourceIfCompleteFails(): void
    {
        $error = new \RuntimeException('Complete broken');
        $source = new class($this->log, $error) implements DataSourceInterface, FailureAwareInterface, CompletableSourceInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly \Throwable $error)
            {
            }

            public function getRecords(array $configuration): iterable
            {
                yield ['id' => 1];
            }

            public function complete(ResultInterface $result): void
            {
                throw $this->error;
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'source fail: ' . $error->getMessage();
            }
        };
        $task = $this->createTask($source, $this->createTarget());
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('task', 1, 0));

        try {
            (new DataTransferProcessor(checkpointStore: $checkpoints))->process($task);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target persistAll', 'source fail: Complete broken'], $this->log);
        // The source did not complete: the checkpoint is kept.
        self::assertFalse($checkpoints->get('task')->isInitial());
    }

    public function testExceptionOfCheckpointStoreDoesNotHideFinisherException(): void
    {
        $error = new \RuntimeException('Finisher broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setFinishers([$this->failingFinisher($error)]);
        $checkpoints = new class implements CheckpointStoreInterface {
            public function get(string $taskKey): Checkpoint
            {
                return new Checkpoint($taskKey);
            }

            public function save(Checkpoint $checkpoint): void
            {
            }

            public function clear(string $taskKey): void
            {
                throw new \LogicException('Store unavailable');
            }
        };
        $result = new TaskResult();

        try {
            (new DataTransferProcessor(checkpointStore: $checkpoints))->process($task, $result);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target persistAll', 'source complete'], $this->log);
        self::assertTrue($result->hasMessageWithId(DataTransferProcessor::ERROR_CHECKPOINT_CLEAR_THREW));
        $messages = array_map(static fn ($message): string => $message->getMessage(), $result->getMessages());
        self::assertStringContainsString('LogicException: Store unavailable', implode("\n", $messages));
    }

    /**
     * `persistAll()` did not return: the target did not commit, and both are
     * told.
     */
    public function testNotifiesSourceAndTargetIfPersistAllFails(): void
    {
        $error = new \RuntimeException('Commit broken');
        $target = new class($this->log, $error) implements DataTargetInterface, FailureAwareInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly \Throwable $error)
            {
            }

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                return true;
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): void
            {
                throw $this->error;
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'target fail: ' . $error->getMessage();
            }
        };

        try {
            (new DataTransferProcessor())->process($this->createTask($this->createSource(), $target));
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Commit broken', 'source fail: Commit broken'], $this->log);
    }

    public function testNotifiesSourceAndTargetOnError(): void
    {
        $error = new \TypeError('Wrong type');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setPreProcessors([$this->failingPreProcessor($error)]);

        try {
            (new DataTransferProcessor())->process($task);
            self::fail('The error should be passed on.');
        } catch (\TypeError $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Wrong type', 'source fail: Wrong type'], $this->log);
    }

    public function testExceptionOfFailDoesNotHideOriginalException(): void
    {
        $error = new \RuntimeException('Record broken');
        $task = $this->createTask(
            $this->createSource(new \LogicException('Source cleanup failed')),
            $this->createTarget(new \LogicException('Target cleanup failed'))
        );
        $task->setPreProcessors([$this->failingPreProcessor($error)]);
        $result = new TaskResult();

        try {
            (new DataTransferProcessor())->process($task, $result);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Record broken', 'source fail: Record broken'], $this->log);
        self::assertTrue($result->hasMessageWithId(DataTransferProcessor::ERROR_FAIL_THREW));
        $messages = array_map(static fn ($message): string => $message->getMessage(), $result->getMessages());
        self::assertCount(2, $messages);
        self::assertStringContainsString('LogicException: Target cleanup failed', $messages[0]);
        self::assertStringContainsString('LogicException: Source cleanup failed', $messages[1]);
    }

    public function testDoesNotNotifyOnSuccess(): void
    {
        (new DataTransferProcessor())->process($this->createTask($this->createSource(), $this->createTarget()));

        self::assertSame(['target persistAll', 'source complete'], $this->log);
    }

    /**
     * A source without `complete()` counts as committed together with the
     * target: it is not told if a finisher fails.
     */
    public function testDoesNotNotifyNonCompletableSourceIfFinisherFails(): void
    {
        $error = new \RuntimeException('Finisher broken');
        $source = new class($this->log) implements DataSourceInterface, FailureAwareInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log)
            {
            }

            public function getRecords(array $configuration): iterable
            {
                yield ['id' => 1];
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'source fail: ' . $error->getMessage();
            }
        };
        $task = $this->createTask($source, $this->createTarget());
        $task->setFinishers([$this->failingFinisher($error)]);

        try {
            (new DataTransferProcessor())->process($task);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target persistAll'], $this->log);
    }

    /**
     * `persistEmptyRun()` did not return: the target did not commit, and both
     * are told.
     */
    public function testNotifiesSourceAndTargetIfPersistEmptyRunFails(): void
    {
        $error = new \RuntimeException('Empty run broken');
        $source = new class($this->log) implements DataSourceInterface, FailureAwareInterface, CompletableSourceInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log)
            {
            }

            public function getRecords(array $configuration): iterable
            {
                return [];
            }

            public function complete(ResultInterface $result): void
            {
                $this->log[] = 'source complete';
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'source fail: ' . $error->getMessage();
            }
        };
        $target = new class($this->log, $error) implements DataTargetInterface, EmptyRunAwareInterface, FailureAwareInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly \Throwable $error)
            {
            }

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                return true;
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): void
            {
                $this->log[] = 'target persistAll';
            }

            public function persistEmptyRun(ResultInterface $result, ?array $configuration = null): void
            {
                throw $this->error;
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'target fail: ' . $error->getMessage();
            }
        };

        try {
            (new DataTransferProcessor())->process($this->createTask($source, $target));
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Empty run broken', 'source fail: Empty run broken'], $this->log);
    }

    /**
     * `flushBatch()` threw: nothing committed in this batch, both are told.
     */
    public function testNotifiesSourceAndTargetIfFlushBatchFails(): void
    {
        $error = new \RuntimeException('Flush broken');
        $target = new class($this->log, $error) implements DataTargetInterface, BatchAwareInterface, FailureAwareInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly \Throwable $error)
            {
            }

            public function persist(array|object $object, ?array $configuration = null): bool
            {
                return true;
            }

            public function flushBatch(ResultInterface $result): void
            {
                throw $this->error;
            }

            public function persistAll(mixed $result = null, ?array $configuration = null): void
            {
                $this->log[] = 'target persistAll';
            }

            public function fail(\Throwable $error): void
            {
                $this->log[] = 'target fail: ' . $error->getMessage();
            }
        };

        try {
            (new DataTransferProcessor())->process($this->createTask($this->createSource(), $target));
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['target fail: Flush broken', 'source fail: Flush broken'], $this->log);
    }

    public function testDispatchesTaskFailedAfterFailAndBeforeExceptionIsPassedOn(): void
    {
        $error = new \RuntimeException('Record broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setPreProcessors([$this->failingPreProcessor($error)]);
        $dispatcher = new RecordingEventDispatcher($this->log);
        $result = new TaskResult();

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher))->process($task, $result);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(
            ['event:TaskStarted', 'target fail: Record broken', 'source fail: Record broken', 'event:TaskFailed'],
            $this->log
        );
        $event = $dispatcher->events[1];
        self::assertInstanceOf(TaskFailed::class, $event);
        self::assertSame($task, $event->task);
        self::assertSame('task', $event->taskKey);
        self::assertSame($result, $event->result);
        self::assertSame($error, $event->exception);
    }

    /**
     * `TaskFailed` is dispatched after the checkpoint was cleared, and
     * `TaskFinished` is not dispatched.
     */
    public function testDispatchesTaskFailedIfFinisherFails(): void
    {
        $error = new \RuntimeException('Finisher broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setFinishers([$this->failingFinisher($error)]);
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('task', 1, 0));
        $checkpointCleared = null;
        $dispatcher = new class($checkpoints, $checkpointCleared) implements EventDispatcherInterface {
            /**
             * @var list<string>
             */
            public array $events = [];

            public function __construct(private readonly InMemoryCheckpointStore $checkpoints, private ?bool &$checkpointCleared)
            {
            }

            public function dispatch(object $event): object
            {
                $this->events[] = (new \ReflectionClass($event))->getShortName();
                if ($event instanceof TaskFailed) {
                    $this->checkpointCleared = $this->checkpoints->get('task')->isInitial();
                }

                return $event;
            }
        };

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher, checkpointStore: $checkpoints))->process($task);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(['TaskStarted', 'BatchProcessed', 'TaskFailed'], $dispatcher->events);
        self::assertTrue($checkpointCleared);
    }

    /**
     * A task that fails before it started dispatches `TaskFailed`, but no
     * `TaskStarted`.
     */
    public function testDispatchesTaskFailedIfTaskHasNoTarget(): void
    {
        $task = new TransferTask();
        $task->setIdentifier('task');
        $task->setSource($this->createSource());
        $dispatcher = new RecordingEventDispatcher();

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher))->process($task);
            self::fail('The exception should be passed on.');
        } catch (InvalidConfigurationException $exception) {
            self::assertSame(1794160002, $exception->getCode());
        }

        self::assertSame(['event:TaskFailed'], $dispatcher->log);
        self::assertSame([], $this->log);
    }

    public function testExceptionOfTaskFailedListenerDoesNotHideOriginalException(): void
    {
        $error = new \RuntimeException('Record broken');
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $task->setPreProcessors([$this->failingPreProcessor($error)]);
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof TaskFailed) {
                    throw new \LogicException('Listener broken');
                }

                return $event;
            }
        };
        $result = new TaskResult();

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher))->process($task, $result);
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertTrue($result->hasMessageWithId(DataTransferProcessor::ERROR_TASK_FAILED_DISPATCH_THREW));
        $messages = array_map(static fn ($message): string => $message->getMessage(), $result->getMessages());
        self::assertStringContainsString('LogicException: Listener broken', implode("\n", $messages));
    }

    public function testDoesNotDispatchTaskFailedOnSuccess(): void
    {
        $dispatcher = new RecordingEventDispatcher();

        (new DataTransferProcessor(eventDispatcher: $dispatcher))->process($this->createTask($this->createSource(), $this->createTarget()));

        self::assertSame(['event:TaskStarted', 'event:BatchProcessed', 'event:TaskFinished'], $dispatcher->log);
    }

    /**
     * An exception of a `TaskFinished` listener ends the task: `TaskFailed`
     * follows `TaskFinished`. Target and source committed and are not told.
     */
    public function testDispatchesTaskFailedAfterTaskFinishedIfItsListenerThrows(): void
    {
        $error = new \RuntimeException('Listener broken');
        $dispatcher = new class($this->log, $error) implements EventDispatcherInterface {
            /**
             * @param list<string> $log
             */
            public function __construct(private array &$log, private readonly \Throwable $error)
            {
            }

            public function dispatch(object $event): object
            {
                $this->log[] = 'event:' . (new \ReflectionClass($event))->getShortName();
                if ($event instanceof TaskFinished) {
                    throw $this->error;
                }

                return $event;
            }
        };

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher))->process($this->createTask($this->createSource(), $this->createTarget()));
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(
            ['event:TaskStarted', 'event:BatchProcessed', 'target persistAll', 'source complete', 'event:TaskFinished', 'event:TaskFailed'],
            $this->log
        );
    }

    /**
     * Clearing the checkpoint of a successful task throws: `TaskFinished` is
     * not dispatched, `TaskFailed` is.
     */
    public function testDispatchesOnlyTaskFailedIfClearingCheckpointFailsAfterSuccess(): void
    {
        $error = new \RuntimeException('Store unavailable');
        $checkpoints = new class($error) implements CheckpointStoreInterface {
            public function __construct(private readonly \Throwable $error)
            {
            }

            public function get(string $taskKey): Checkpoint
            {
                return new Checkpoint($taskKey);
            }

            public function save(Checkpoint $checkpoint): void
            {
            }

            public function clear(string $taskKey): void
            {
                throw $this->error;
            }
        };
        $dispatcher = new RecordingEventDispatcher($this->log);

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher, checkpointStore: $checkpoints))
                ->process($this->createTask($this->createSource(), $this->createTarget()));
            self::fail('The exception should be passed on.');
        } catch (\RuntimeException $exception) {
            self::assertSame($error, $exception);
        }

        self::assertSame(
            ['event:TaskStarted', 'event:BatchProcessed', 'target persistAll', 'source complete', 'event:TaskFailed'],
            $this->log
        );
    }

    /**
     * A legacy finisher returning `false` fails the task like a finisher that
     * throws: the finishers after it do not run, the checkpoint is cleared,
     * `TaskFailed` is dispatched and its messages are kept.
     */
    public function testLegacyFinisherReturningFalseFailsTask(): void
    {
        $task = $this->createTask($this->createSource(), $this->createTarget());
        $nextFinisher = new RecordingFinisher($this->log);
        $task->setFinishers([new FalseReturningFinisher($this->log), $nextFinisher]);
        $checkpoints = new InMemoryCheckpointStore();
        $checkpoints->save(new Checkpoint('task', 1, 0));
        $dispatcher = new RecordingEventDispatcher();
        $result = new TaskResult();

        try {
            (new DataTransferProcessor(eventDispatcher: $dispatcher, checkpointStore: $checkpoints))->process($task, $result);
            self::fail('The task should fail.');
        } catch (LegacyFinisherFailedException $exception) {
            self::assertSame(LegacyFinisherFailedException::CODE, $exception->getCode());
        }

        self::assertSame(['target persistAll', 'source complete', 'false finisher'], $this->log);
        self::assertSame(0, $nextFinisher->calls);
        self::assertTrue($checkpoints->get('task')->isInitial());
        self::assertSame(['event:TaskStarted', 'event:BatchProcessed', 'event:TaskFailed'], $dispatcher->log);
        self::assertTrue($result->hasMessageWithId(1794800901));
    }
}
