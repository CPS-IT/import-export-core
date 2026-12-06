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

namespace CPSIT\ImportExportCore\Service;

use CPSIT\ImportExportCore\Component\DisableableInterface;
use CPSIT\ImportExportCore\Condition\ConditionEvaluator;
use CPSIT\ImportExportCore\Condition\ConditionEvaluatorInterface;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\Domain\Model\Dto\DemandInterface;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTaskInterface;
use CPSIT\ImportExportCore\Event\BatchProcessed;
use CPSIT\ImportExportCore\Event\NullEventDispatcher;
use CPSIT\ImportExportCore\Event\TaskFailed;
use CPSIT\ImportExportCore\Event\TaskFinished;
use CPSIT\ImportExportCore\Event\TaskStarted;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\IdentifiableInterface;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\BatchCompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\CompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\EmptyRunAwareInterface;
use CPSIT\ImportExportCore\Persistence\FailureAwareInterface;
use CPSIT\ImportExportCore\Persistence\IdentifyingTargetInterface;
use CPSIT\ImportExportCore\Persistence\NonResumableSourceInterface;
use CPSIT\ImportExportCore\Persistence\PartialBatchCompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\ReportsRejectedRecordsInterface;
use CPSIT\ImportExportCore\Persistence\ResumableSourceInterface;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyAdapterInterface;
use CPSIT\ImportExportCore\Pipeline\ProcessedRecordFilterInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;
use CPSIT\ImportExportCore\State\Checkpoint;
use CPSIT\ImportExportCore\State\CheckpointStoreInterface;
use CPSIT\ImportExportCore\State\IdMapInterface;
use CPSIT\ImportExportCore\State\IdMapping;
use CPSIT\ImportExportCore\State\IdMapSettings;
use CPSIT\ImportExportCore\State\NullCheckpointStore;
use CPSIT\ImportExportCore\State\NullIdMap;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Processes transfer tasks: reads the records of the data source, runs them
 * through initializers, pre-processors, converters and post-processors,
 * persists them with the data target and runs the finishers.
 *
 * Records are read lazily and processed in batches of `$batchSize`. After each
 * batch, batch aware targets are flushed and `BatchProcessed` is dispatched.
 * `persistAll()` of the target is called once, after the last batch, if
 * records were read. If none were read, targets implementing
 * `EmptyRunAwareInterface` get `persistEmptyRun()` instead, unless the run
 * resumed from a checkpoint.
 *
 * Converted records that the target wrote are collected in the result unless
 * `$collectRecords` is false; the counters of the result are kept in any case. Memory usage is
 * bounded by the batch size only if records are not collected and the source
 * yields records lazily.
 *
 * Records can be read in advance for several tasks with buildQueue(), e.g. to
 * read all sources of a set before any task writes. Queued records are held in
 * memory.
 *
 * Initializers and finishers receive a `TaskContext` with the result, the ID
 * map and the checkpoint store. If the target is batch aware, a checkpoint is
 * saved after each batch and cleared when the task completed. A task with a
 * checkpoint continues after it: resumable sources continue from their
 * cursor, other sources are read from the beginning and the records already
 * processed are skipped. Without a checkpoint store, every run starts from the
 * beginning. Tasks whose source implements `NonResumableSourceInterface`, such
 * as `DataSourceQueue`, get no checkpoint: each run returns other records,
 * e.g. newly claimed items of a queue, so a checkpoint of an earlier run does
 * not apply.
 *
 * Filters run first, on the record as read from the source; records they do
 * not accept are skipped. Filters implementing `ProcessedRecordFilterInterface`
 * run after the pre-processors instead. A record is counted as persisted
 * only if the target wrote it: if `persist()` returns `false`, a
 * `DisableableInterface` target is disabled for the record, or a
 * `ReportsRejectedRecordsInterface` target rejects it, it is counted as
 * skipped, is not collected in the result and gets no ID mapping. Targets
 * implementing `ReportsRejectedRecordsInterface` are asked after
 * `flushBatch()` if they are batch aware, right after `persist()` otherwise;
 * the records of a batch that such a batch aware target accepted are counted
 * and collected only after `flushBatch()`; if `flushBatch()` throws, they
 * are counted neither as persisted nor as skipped.
 *
 * If the task has ID map settings, the target must implement
 * `IdentifyingTargetInterface`: after the records were written (after
 * `flushBatch()` for batch aware targets, after `persist()` for others), the
 * mapping from source ID to target ID is recorded with the checksum of the
 * pre-processed record (`IdMapping::recordChecksum()`, without
 * `sourceIdField` and `targetIdField`).
 *
 * `getTargetId()` and `isRejected()` get the position of the record's
 * `persist()` call: counted from 0 for every call of `persist()`, also those
 * that returned `false`, since the last `flushBatch()` for batch aware
 * targets and since the start of the task for other targets (see
 * `IdentifyingTargetInterface`). The positions are kept per processor
 * instance; a listener that runs another task on the same instance does not
 * change them, but that task must not use the target instance of the outer
 * task.
 *
 * After each batch, sources implementing `BatchCompletableSourceInterface`
 * get `completeBatch()` with the number of records of the batch, if the
 * target is batch aware, the records were read from the source in this run
 * (not passed with `withQueue()` or read in advance with `buildQueue()`) and
 * no records are skipped for a checkpoint. Sources implementing
 * `PartialBatchCompletableSourceInterface` get `completeBatchExcept()`
 * instead if the target rejected records of the batch
 * (`ReportsRejectedRecordsInterface`), with the positions of these records
 * in the batch. The positions are collected by `processBatch()` and
 * `countAcceptedRecords()`: a subclass that reimplements one of them without
 * calling the parent collects none, and its sources get `completeBatch()`.
 * They are kept per processor instance for the current batch: a listener of
 * `BatchProcessed` that runs another task on the same instance overwrites
 * them.
 *
 * If an exception ends a task, the target and then the source get `fail()` if
 * they implement `FailureAwareInterface` and did not commit yet, before the
 * exception is passed on. The target committed once `persistAll()` (or
 * `persistEmptyRun()`) returned, the source once `complete()` returned: if
 * `complete()` throws, only the source gets `fail()`; if a finisher throws,
 * neither does. If a finisher throws, the checkpoint is cleared, since all
 * records were written; `TaskFinished` is not dispatched then. An exception
 * thrown while clearing it is added to the result as error message, and the
 * exception of the finisher is passed on.
 *
 * Every exception that ends a task, also one of a finisher or of the
 * validation before the task starts, dispatches `TaskFailed` before it is
 * passed on, after `fail()` and the checkpoint were handled. An exception
 * thrown while dispatching it is added to the result as error message, and
 * the exception that ended the task is passed on. An exception of a listener
 * of `TaskFinished` also ends the task, so `TaskFailed` follows
 * `TaskFinished` then. Exceptions of buildQueue() dispatch no `TaskFailed`.
 */
class DataTransferProcessor implements TransferProcessorInterface
{
    public const int DEFAULT_BATCH_SIZE = 100;

    /**
     * Message ID: `fail()` of a source or target threw an exception.
     */
    public const int ERROR_FAIL_THREW = 1794800001;

    /**
     * Message ID: clearing the checkpoint after a finisher failed threw an
     * exception.
     */
    public const int ERROR_CHECKPOINT_CLEAR_THREW = 1794800002;

    /**
     * Message ID: dispatching `TaskFailed` threw an exception, e.g. in a
     * listener.
     */
    public const int ERROR_TASK_FAILED_DISPATCH_THREW = 1794800003;

    /**
     * Records read in advance, by task key
     *
     * @var array<string, iterable<mixed>>
     */
    protected array $queue = [];

    /**
     * Positions in the current batch of the records the target rejected
     * (`ReportsRejectedRecordsInterface`)
     *
     * @var list<int<0, max>>
     */
    private array $rejectedPositions = [];

    /**
     * Position of the next `persist()` call: since the last `flushBatch()`
     * for batch aware targets, since the start of the transfer for others
     * (see `IdentifyingTargetInterface`)
     *
     * @var int<0, max>
     */
    private int $persistPosition = 0;

    public function __construct(
        protected readonly int $batchSize = self::DEFAULT_BATCH_SIZE,
        protected readonly bool $collectRecords = true,
        protected readonly EventDispatcherInterface $eventDispatcher = new NullEventDispatcher(),
        protected readonly IdMapInterface $idMap = new NullIdMap(),
        protected readonly CheckpointStoreInterface $checkpointStore = new NullCheckpointStore(),
        protected readonly ConditionEvaluatorInterface $conditionEvaluator = new ConditionEvaluator(),
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The batch size must be at least 1.', 1794400001);
        }
    }

    /**
     * @param array<string, iterable<mixed>> $queue
     */
    public function withQueue(array $queue): self
    {
        $this->queue = $queue;

        return $this;
    }

    /**
     * @return array<string, iterable<mixed>>
     */
    public function getQueue(): array
    {
        return $this->queue;
    }

    /**
     * Reads the records of all tasks of the demand in advance.
     *
     * @throws InvalidConfigurationException if a task has no data source
     */
    public function buildQueue(DemandInterface $demand): void
    {
        foreach ($demand->getTasks() as $task) {
            $this->queue[$this->getTaskKey($task)] = $this->toArray($this->readRecords($task));
        }
    }

    public function process(TransferTaskInterface $task, ?ResultInterface $result = null): ResultInterface
    {
        $result ??= new TaskResult();
        try {
            $target = $this->getTarget($task);
            $idMapSettings = $task->getIdMapSettings();
            if ($idMapSettings->isEnabled() && !$target instanceof IdentifyingTargetInterface) {
                throw new InvalidConfigurationException(
                    \sprintf(
                        'Task "%s" has ID map settings, but its target does not implement %s.',
                        $this->getTaskKey($task),
                        IdentifyingTargetInterface::class
                    ),
                    1794600031
                );
            }

            return $this->run($task, $target, $result);
        } catch (\Throwable $error) {
            $this->dispatchTaskFailed($task, $error, $result);

            throw $error;
        }
    }

    /**
     * Dispatches `TaskFailed`. An exception thrown while dispatching, e.g. by
     * a listener, is added to the result as error message, so that it does
     * not replace the exception that ended the task.
     */
    protected function dispatchTaskFailed(TransferTaskInterface $task, \Throwable $error, ResultInterface $result): void
    {
        try {
            $this->eventDispatcher->dispatch(new TaskFailed($task, $this->getTaskKey($task), $result, $error));
        } catch (\Throwable $dispatchError) {
            $result->addMessages([new Message(
                \sprintf(
                    'Dispatching %s threw %s: %s',
                    TaskFailed::class,
                    $dispatchError::class,
                    $dispatchError->getMessage()
                ),
                'Failure handling',
                Message::SEVERITY_ERROR,
                self::ERROR_TASK_FAILED_DISPATCH_THREW
            )]);
        }
    }

    /**
     * Tells the target and then the source of a failed task, in the same order
     * as `persistAll()` before `complete()`: the target can roll back its
     * transaction before the source updates its own state, which may use the
     * same connection. An exception thrown by `fail()` is added to the result
     * as error message, so that it does not replace the exception that ended
     * the task, and the other component is still told. A target or source
     * that already committed is not told.
     */
    protected function notifyFailure(
        TransferTaskInterface $task,
        \Throwable $error,
        ResultInterface $result,
        bool $targetCommitted = false,
        bool $sourceCommitted = false
    ): void {
        $components = [];
        if (!$targetCommitted) {
            $components[] = $task->getTarget();
        }
        if (!$sourceCommitted) {
            $components[] = $task->getSource();
        }
        foreach ($components as $component) {
            if (!$component instanceof FailureAwareInterface) {
                continue;
            }
            try {
                $component->fail($error);
            } catch (\Throwable $failError) {
                $result->addMessages([new Message(
                    \sprintf(
                        '%s::fail() threw %s: %s',
                        $component::class,
                        $failError::class,
                        $failError->getMessage()
                    ),
                    'Failure handling',
                    Message::SEVERITY_ERROR,
                    self::ERROR_FAIL_THREW
                )]);
            }
            $this->gatherMessages($component, $result);
        }
    }

    protected function run(TransferTaskInterface $task, DataTargetInterface $target, ResultInterface $result): ResultInterface
    {
        $targetCommitted = false;
        $sourceCommitted = false;
        // Positions start at 0 for each transfer. A listener that runs another
        // task on this instance, e.g. of `BatchProcessed`, does not change the
        // positions of this transfer.
        $outerPersistPosition = $this->persistPosition;
        $this->persistPosition = 0;
        try {
            [$key, $context, $recordCount] = $this->transfer($task, $target, $result, $targetCommitted, $sourceCommitted);
        } catch (\Throwable $error) {
            $this->notifyFailure($task, $error, $result, $targetCommitted, $sourceCommitted);

            throw $error;
        } finally {
            $this->persistPosition = $outerPersistPosition;
        }

        try {
            $this->processFinishers($task, $context);
        } catch (\Throwable $error) {
            // Target and source committed and are not told. All records were
            // written: a resumed run would skip them.
            $this->clearCheckpointAfterFinisherFailure($key, $result);

            throw $error;
        }
        $this->checkpointStore->clear($key);
        $this->eventDispatcher->dispatch(new TaskFinished($task, $key, $recordCount, $result));

        return $result;
    }

    /**
     * Reads, processes and writes the records of a task, up to `persistAll()`
     * of the target and `complete()` of the source. `$targetCommitted` and
     * `$sourceCommitted` are set once these returned.
     *
     * @return array{string, TaskContext, int} task key, context and number of records read
     */
    protected function transfer(
        TransferTaskInterface $task,
        DataTargetInterface $target,
        ResultInterface $result,
        bool &$targetCommitted,
        bool &$sourceCommitted
    ): array {
        $key = $this->getTaskKey($task);
        $source = $task->getSource();
        $useCheckpoint = $this->usesCheckpoint($source);
        $checkpoint = $useCheckpoint ? $this->checkpointStore->get($key) : new Checkpoint($key);
        $resumableSource = null;
        $skip = $checkpoint->recordsProcessed;
        $readInAdvance = \array_key_exists($key, $this->queue);
        if ($readInAdvance) {
            $records = $this->queue[$key];
            unset($this->queue[$key]);
        } else {
            if ($source instanceof ResumableSourceInterface) {
                $resumableSource = $source;
                if ($checkpoint->cursor !== '') {
                    $source->resumeFrom($checkpoint->cursor);
                    $skip = 0;
                }
            }
            $records = $this->readRecords($task);
        }
        $batchCompletableSource = !$readInAdvance && $skip === 0 && $target instanceof BatchAwareInterface
            && $source instanceof BatchCompletableSourceInterface ? $source : null;

        $context = new TaskContext($key, $task, $result, $this->idMap, $this->checkpointStore, $checkpoint);
        $this->eventDispatcher->dispatch(new TaskStarted($task, $key));
        $this->processInitializers($task, $context);

        $recordCount = 0;
        $batchNumber = $checkpoint->batchNumber;
        $batch = [];
        foreach ($records as $record) {
            if ($skip > 0) {
                --$skip;
                continue;
            }
            $batch[] = $record;
            if (\count($batch) >= $this->batchSize) {
                $this->rejectedPositions = [];
                $this->processBatch($batch, ++$batchNumber, $task, $key, $target, $result);
                $this->completeSourceBatch($batchCompletableSource, \count($batch), $result);
                $recordCount += \count($batch);
                $batch = [];
                if ($useCheckpoint) {
                    $this->saveCheckpoint($key, $batchNumber, $checkpoint->recordsProcessed + $recordCount, $target, $resumableSource);
                }
            }
        }
        if ($batch !== []) {
            $this->rejectedPositions = [];
            $this->processBatch($batch, ++$batchNumber, $task, $key, $target, $result);
            $this->completeSourceBatch($batchCompletableSource, \count($batch), $result);
            $recordCount += \count($batch);
            if ($useCheckpoint) {
                $this->saveCheckpoint($key, $batchNumber, $checkpoint->recordsProcessed + $recordCount, $target, $resumableSource);
            }
        }

        if ($recordCount > 0) {
            $target->persistAll($result, $this->getTargetConfiguration($target));
        } elseif ($target instanceof EmptyRunAwareInterface && !$context->isResumed()) {
            $target->persistEmptyRun($result, $this->getTargetConfiguration($target));
        }
        $targetCommitted = true;
        $this->gatherSourceAndTargetMessages($task, $result);

        if ($source instanceof CompletableSourceInterface) {
            $source->complete($result);
        }
        $sourceCommitted = true;

        return [$key, $context, $recordCount];
    }

    /**
     * Tells the source that a batch was written: `completeBatchExcept()` with
     * the positions of the records the target rejected, if there are any and
     * the source implements `PartialBatchCompletableSourceInterface`,
     * `completeBatch()` otherwise.
     */
    protected function completeSourceBatch(
        ?BatchCompletableSourceInterface $source,
        int $recordCount,
        ResultInterface $result
    ): void {
        if ($source instanceof PartialBatchCompletableSourceInterface && $this->rejectedPositions !== []) {
            $source->completeBatchExcept($recordCount, $this->rejectedPositions, $result);

            return;
        }
        $source?->completeBatch($recordCount, $result);
    }

    /**
     * Clears the checkpoint after a finisher threw. An exception of the
     * checkpoint store is added to the result as error message, so that it
     * does not replace the exception of the finisher.
     */
    protected function clearCheckpointAfterFinisherFailure(string $key, ResultInterface $result): void
    {
        try {
            $this->checkpointStore->clear($key);
        } catch (\Throwable $clearError) {
            $result->addMessages([new Message(
                \sprintf(
                    '%s::clear() threw %s: %s',
                    $this->checkpointStore::class,
                    $clearError::class,
                    $clearError->getMessage()
                ),
                'Failure handling',
                Message::SEVERITY_ERROR,
                self::ERROR_CHECKPOINT_CLEAR_THREW
            )]);
        }
    }

    /**
     * @param list<mixed> $batch
     */
    protected function processBatch(
        array $batch,
        int $batchNumber,
        TransferTaskInterface $task,
        string $key,
        DataTargetInterface $target,
        ResultInterface $result
    ): void {
        $statistics = $result->getStatistics();
        $targetConfiguration = $this->getTargetConfiguration($target);
        $idMapSettings = $task->getIdMapSettings();
        $needsArray = $task->getFilters() !== [] || $idMapSettings->isEnabled() || $task->getPreProcessors() !== []
            || $task->getConverters() !== [] || $task->getPostProcessors() !== [];

        $recordsToMap = $idMapSettings->isEnabled() && $target instanceof IdentifyingTargetInterface;
        $batchAware = $target instanceof BatchAwareInterface;
        $reportsRejected = $target instanceof ReportsRejectedRecordsInterface ? $target : null;
        /** @var list<array{array<mixed>, array<mixed>, array<mixed>|object, int<0, max>}> $written source, pre-processed and persisted record, position of the `persist()` call */
        $written = [];
        /** @var array<int<0, max>, array{mixed, mixed, array<mixed>|object, int<0, max>}> $accepted source, pre-processed and persisted record, position of the `persist()` call, by position in the batch */
        $accepted = [];
        if ($batchAware) {
            // The previous batch ended with `flushBatch()`.
            $this->persistPosition = 0;
        }

        foreach ($batch as $position => $record) {
            $statistics->countRead();
            $sourceRecord = $record;
            if (\is_array($record)) {
                if (!$this->accepts($record, $task, $result)) {
                    $statistics->countSkipped();
                    continue;
                }
                $record = $this->preProcessSingle($record, $task, $result);
                if (!$this->acceptsProcessed($record, $sourceRecord, $task, $result)) {
                    $statistics->countSkipped();
                    continue;
                }
                $convertedRecord = $this->convertSingle($record, $task, $result);
                $convertedRecord = $this->postProcessSingle($convertedRecord, $record, $task, $result);
            } elseif ($needsArray) {
                throw new \UnexpectedValueException(
                    \sprintf('Task "%s": records must be arrays to be processed, got %s.', $key, get_debug_type($record)),
                    1794260001
                );
            } else {
                $convertedRecord = $record;
            }

            if (
                $target instanceof DisableableInterface
                && $target->isDisabled($targetConfiguration ?? [], \is_array($record) ? $record : [], $result)
            ) {
                $statistics->countSkipped();
                continue;
            }

            // Every call counts for the positions, also one that returns `false`.
            $persistPosition = $this->persistPosition++;
            // Only `false` means that the target did not write the record, e.g.
            // a duplicate in a queue. Other values, including `null` of targets
            // that return nothing, mean that it was written.
            if ($target->persist($convertedRecord, $targetConfiguration) === false) {
                $statistics->countSkipped();
                continue;
            }
            $processedRecord = \is_array($record) ? $record : $sourceRecord;
            if ($reportsRejected !== null) {
                if ($batchAware) {
                    // Counted, mapped and collected after `flushBatch()`,
                    // when the target knows whether it wrote the record.
                    $accepted[$position] = [$sourceRecord, $processedRecord, $convertedRecord, $persistPosition];
                    continue;
                }
                if ($reportsRejected->isRejected($convertedRecord, $persistPosition)) {
                    $statistics->countSkipped();
                    $this->rejectedPositions[] = $position;
                    continue;
                }
            }
            $statistics->countPersisted();
            if ($recordsToMap && $this->canBeMapped($sourceRecord, $processedRecord, $convertedRecord)) {
                if ($batchAware) {
                    $written[] = [$sourceRecord, $processedRecord, $convertedRecord, $persistPosition];
                } else {
                    $this->recordMapping($sourceRecord, $processedRecord, $convertedRecord, $target, $idMapSettings, $key, $persistPosition);
                }
            }
            if ($this->collectRecords) {
                $result->add($convertedRecord);
            }
        }

        if ($target instanceof BatchAwareInterface) {
            $target->flushBatch($result);
            if ($reportsRejected !== null) {
                $written = $this->countAcceptedRecords($accepted, $reportsRejected, $recordsToMap, $result);
            }
            if ($target instanceof IdentifyingTargetInterface) {
                foreach ($written as [$sourceRecord, $processedRecord, $persistedRecord, $persistPosition]) {
                    $this->recordMapping($sourceRecord, $processedRecord, $persistedRecord, $target, $idMapSettings, $key, $persistPosition);
                }
            }
        }
        $statistics->countBatch();
        $this->gatherSourceAndTargetMessages($task, $result);
        $this->eventDispatcher->dispatch(new BatchProcessed($task, $key, $batchNumber, \count($batch), $result));
    }

    /**
     * Counts the records of a batch that a batch aware target accepted in
     * `persist()`, after `flushBatch()`: records the target rejected are
     * counted as skipped, the others as persisted and collected in the result.
     * The positions of the rejected records are passed to the source in
     * `completeSourceBatch()`.
     *
     * @param array<int<0, max>, array{mixed, mixed, array<mixed>|object, int<0, max>}> $accepted source, pre-processed and persisted record, position of the `persist()` call, by position in the batch
     * @return list<array{array<mixed>, array<mixed>, array<mixed>|object, int<0, max>}> the written records to map
     */
    protected function countAcceptedRecords(
        array $accepted,
        ReportsRejectedRecordsInterface $target,
        bool $recordsToMap,
        ResultInterface $result
    ): array {
        $statistics = $result->getStatistics();
        $written = [];
        foreach ($accepted as $position => [$sourceRecord, $processedRecord, $persistedRecord, $persistPosition]) {
            if ($target->isRejected($persistedRecord, $persistPosition)) {
                $statistics->countSkipped();
                $this->rejectedPositions[] = $position;
                continue;
            }
            $statistics->countPersisted();
            if ($recordsToMap && $this->canBeMapped($sourceRecord, $processedRecord, $persistedRecord)) {
                $written[] = [$sourceRecord, $processedRecord, $persistedRecord, $persistPosition];
            }
            if ($this->collectRecords) {
                $result->add($persistedRecord);
            }
        }

        return $written;
    }

    /**
     * Whether a written record can get an ID mapping: the source record and
     * the pre-processed record are arrays.
     *
     * @phpstan-assert-if-true array<mixed> $sourceRecord
     * @phpstan-assert-if-true array<mixed> $processedRecord
     * @phpstan-assert-if-true array<mixed>|object $persistedRecord
     */
    protected function canBeMapped(mixed $sourceRecord, mixed $processedRecord, mixed $persistedRecord): bool
    {
        return \is_array($sourceRecord) && \is_array($processedRecord)
            && (\is_array($persistedRecord) || \is_object($persistedRecord));
    }

    /**
     * Whether a task with this source resumes from a checkpoint and saves
     * one. Sources implementing `NonResumableSourceInterface`, such as
     * `DataSourceQueue`, return new records in each run: skipping records of
     * an earlier run would skip records that were never processed, and a
     * queue would mark them as finished.
     */
    protected function usesCheckpoint(?DataSourceInterface $source): bool
    {
        return !$source instanceof NonResumableSourceInterface;
    }

    /**
     * Saves a checkpoint after a batch. Only batch aware targets are known to
     * have written the batch at this point; for other targets, records may be
     * held until `persistAll()`.
     */
    protected function saveCheckpoint(
        string $key,
        int $batchNumber,
        int $recordsProcessed,
        DataTargetInterface $target,
        ?ResumableSourceInterface $source
    ): void {
        if (!$target instanceof BatchAwareInterface) {
            return;
        }
        $cursor = $source instanceof ResumableSourceInterface ? $source->getCursor() : '';
        $this->checkpointStore->save(new Checkpoint($key, $batchNumber, $recordsProcessed, $cursor));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getTargetConfiguration(DataTargetInterface $target): ?array
    {
        return $target instanceof ConfigurableInterface ? $target->getConfiguration() : null;
    }

    /**
     * @return iterable<mixed>
     */
    protected function readRecords(TransferTaskInterface $task): iterable
    {
        $source = $task->getSource();
        if (!$source instanceof DataSourceInterface) {
            throw new InvalidConfigurationException(
                \sprintf('Task "%s" has no data source.', $this->getTaskKey($task)),
                1794160001
            );
        }

        $configuration = $source instanceof ConfigurableInterface ? $source->getConfiguration() : [];

        return $source->getRecords($configuration);
    }

    protected function getTarget(TransferTaskInterface $task): DataTargetInterface
    {
        $target = $task->getTarget();
        if (!$target instanceof DataTargetInterface) {
            throw new InvalidConfigurationException(
                \sprintf('Task "%s" has no data target.', $this->getTaskKey($task)),
                1794160002
            );
        }

        return $target;
    }

    /**
     * Tasks are identified by their identifier. Tasks without identifier are
     * identified by object.
     */
    protected function getTaskKey(TransferTaskInterface $task): string
    {
        if ($task instanceof IdentifiableInterface && $task->getIdentifier() !== null) {
            return $task->getIdentifier();
        }

        return 'object:' . spl_object_id($task);
    }

    /**
     * @param iterable<mixed> $records
     * @return array<mixed>
     */
    protected function toArray(iterable $records): array
    {
        return \is_array($records) ? $records : iterator_to_array($records, false);
    }

    protected function processInitializers(TransferTaskInterface $task, TaskContext $context): void
    {
        foreach ($task->getInitializers() as $initializer) {
            if (!$this->isDisabled($initializer, [], $context->result)) {
                $initializer->initialize($context);
            }
            $this->gatherMessages($initializer, $context->result);
        }
    }

    /**
     * Whether all filters accept the record.
     *
     * @param array<mixed> $record
     */
    protected function accepts(array $record, TransferTaskInterface $task, ResultInterface $result): bool
    {
        foreach ($task->getFilters() as $filter) {
            if ($filter instanceof ProcessedRecordFilterInterface || $this->isDisabled($filter, $record, $result)) {
                continue;
            }
            $accepted = $filter->accepts($record);
            $this->gatherMessages($filter, $result);
            if (!$accepted) {
                return false;
            }
        }

        return true;
    }

    /**
     * Filters that run after the pre-processors (`ProcessedRecordFilterInterface`).
     *
     * @param array<mixed> $record the record after the pre-processors
     * @param array<mixed> $sourceRecord the record as read from the source
     */
    protected function acceptsProcessed(array $record, array $sourceRecord, TransferTaskInterface $task, ResultInterface $result): bool
    {
        foreach ($task->getFilters() as $filter) {
            if (!$filter instanceof ProcessedRecordFilterInterface || $this->isDisabled($filter, $record, $result)) {
                continue;
            }
            $accepted = $filter->acceptsProcessed($record, $sourceRecord);
            $this->gatherMessages($filter, $result);
            if (!$accepted) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $sourceRecord
     * @param array<mixed> $processedRecord the record after the pre-processors
     * @param array<mixed>|object $persistedRecord
     * @param int<0, max> $persistPosition position of the `persist()` call (see `IdentifyingTargetInterface`)
     */
    protected function recordMapping(
        array $sourceRecord,
        array $processedRecord,
        array|object $persistedRecord,
        IdentifyingTargetInterface $target,
        IdMapSettings $settings,
        string $key,
        int $persistPosition
    ): void {
        if (!$settings->isEnabled()) {
            return;
        }
        $sourceId = $sourceRecord[$settings->sourceIdField] ?? null;
        if (!\is_scalar($sourceId) || (string)$sourceId === '') {
            throw new \UnexpectedValueException(
                \sprintf('Task "%s": the source record has no ID in field "%s".', $key, $settings->sourceIdField),
                1794600032
            );
        }

        $this->idMap->set(new IdMapping(
            $settings->namespace,
            (string)$sourceId,
            $target->getTargetId($persistedRecord, $persistPosition),
            IdMapping::recordChecksum($processedRecord, $settings->sourceIdField, ...$settings->excludedFields())
        ));
    }

    /**
     * @param array<mixed> $record
     * @return array<mixed>
     */
    protected function preProcessSingle(array $record, TransferTaskInterface $task, ResultInterface $result): array
    {
        foreach ($task->getPreProcessors() as $preProcessor) {
            if (!$this->isDisabled($preProcessor, $record, $result)) {
                $record = $preProcessor->process($record);
            }
            $this->gatherMessages($preProcessor, $result);
        }

        return $record;
    }

    /**
     * Each converter receives the output of the previous one.
     *
     * @param array<mixed> $record
     */
    protected function convertSingle(array $record, TransferTaskInterface $task, ResultInterface $result): mixed
    {
        $convertedRecord = $record;
        foreach ($task->getConverters() as $converter) {
            if (!$this->isDisabled($converter, $record, $result)) {
                if (!\is_array($convertedRecord)) {
                    throw new \UnexpectedValueException(
                        \sprintf('Converters can only be chained while their output is an array, got %s.', get_debug_type($convertedRecord)),
                        1794260002
                    );
                }
                $convertedRecord = $converter->convert($convertedRecord);
            }
            $this->gatherMessages($converter, $result);
        }

        return $convertedRecord;
    }

    /**
     * @param array<mixed> $record
     */
    protected function postProcessSingle(
        mixed $convertedRecord,
        array $record,
        TransferTaskInterface $task,
        ResultInterface $result
    ): mixed {
        foreach ($task->getPostProcessors() as $postProcessor) {
            if (!$this->isDisabled($postProcessor, $record, $result)) {
                $convertedRecord = $postProcessor->process($convertedRecord, $record);
            }
            $this->gatherMessages($postProcessor, $result);
        }

        return $convertedRecord;
    }

    /**
     * Messages of a finisher are gathered also if it throws, e.g. the reason
     * why a legacy finisher returned `false`.
     */
    protected function processFinishers(TransferTaskInterface $task, TaskContext $context): void
    {
        foreach ($task->getFinishers() as $finisher) {
            try {
                if (!$this->isDisabled($finisher, [], $context->result)) {
                    $finisher->finish($context);
                }
            } finally {
                $this->gatherMessages($finisher, $context->result);
            }
        }
    }

    /**
     * Components implementing `DisableableInterface` decide themselves, e.g.
     * the adapters of deprecated components. For other configurable components
     * the option `disable` of their configuration is evaluated with the
     * condition evaluator.
     *
     * @param array<mixed> $record
     */
    protected function isDisabled(object $component, array $record, ResultInterface $result): bool
    {
        $configuration = $component instanceof ConfigurableInterface ? $component->getConfiguration() : [];
        if ($component instanceof DisableableInterface) {
            return $component->isDisabled($configuration, $record, $result);
        }
        if (!isset($configuration['disable'])) {
            return false;
        }

        return $this->conditionEvaluator->isMet($configuration['disable'], $record, $result);
    }

    /**
     * Sources and targets may log messages while reading and writing, e.g.
     * about a record that cannot be read.
     */
    protected function gatherSourceAndTargetMessages(TransferTaskInterface $task, ResultInterface $result): void
    {
        foreach ([$task->getSource(), $task->getTarget()] as $component) {
            if (\is_object($component)) {
                $this->gatherMessages($component, $result);
            }
        }
    }

    protected function gatherMessages(object $component, ResultInterface $result): void
    {
        if ($component instanceof LegacyAdapterInterface) {
            $component = $component->getComponent();
        }
        if ($component instanceof LoggingInterface) {
            $result->addMessages($component->getAndPurgeMessages());
        }
    }
}
