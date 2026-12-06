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

namespace CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures;

use CPSIT\ImportExportCore\Component\Converter\ConverterInterface;
use CPSIT\ImportExportCore\Component\DisableableInterface;
use CPSIT\ImportExportCore\Component\Finisher\FinisherInterface;
use CPSIT\ImportExportCore\Component\Initializer\InitializerInterface;
use CPSIT\ImportExportCore\Component\PostProcessor\PostProcessorInterface;
use CPSIT\ImportExportCore\Component\PreProcessor\PreProcessorInterface;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\BatchCompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\FailureAwareInterface;
use CPSIT\ImportExportCore\Persistence\IdentifyingTargetInterface;
use CPSIT\ImportExportCore\Persistence\NonResumableSourceInterface;
use CPSIT\ImportExportCore\Persistence\PartialBatchCompletableSourceInterface;
use CPSIT\ImportExportCore\Persistence\ReportsRejectedRecordsInterface;
use CPSIT\ImportExportCore\Persistence\ResumableSourceInterface;
use CPSIT\ImportExportCore\Pipeline;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Small component implementations for processor tests. Each one records how
 * it was called, and some write to a shared call log to check the order.
 */
abstract class AbstractTestComponent implements ConfigurableInterface
{
    use ConfigurableTrait;

    public bool $disabled = false;
    public int $calls = 0;

    /**
     * @param list<string> $log
     */
    public function __construct(public array &$log = [])
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        return true;
    }

    public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
    {
        return $this->disabled;
    }
}

final class ArraySource implements DataSourceInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public int $reads = 0;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $lastConfiguration = null;

    /**
     * @param iterable<mixed> $records
     */
    public function __construct(private readonly iterable $records)
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        return true;
    }

    public function getRecords(array $configuration): iterable
    {
        ++$this->reads;
        $this->lastConfiguration = $configuration;

        return $this->records;
    }
}

final class InMemoryTarget implements DataTargetInterface, ConfigurableInterface, DisableableInterface
{
    use ConfigurableTrait;

    /**
     * @var array<mixed>
     */
    public array $persisted = [];

    /**
     * Records for which the target reports itself as disabled, by field "id"
     *
     * @var list<mixed>
     */
    public array $disabledForIds = [];

    /**
     * @var list<array{result: mixed, configuration: array<string, mixed>|null}>
     */
    public array $persistAllCalls = [];

    public function isConfigurationValid(array $configuration): bool
    {
        return true;
    }

    public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
    {
        return \in_array($record['id'] ?? null, $this->disabledForIds, true);
    }

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $this->persisted[] = $object;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        $this->persistAllCalls[] = ['result' => $result, 'configuration' => $configuration];

        return true;
    }
}

/**
 * Appends one record with the configured id.
 */
final class AppendingInitializer extends AbstractTestComponent implements InitializerInterface
{
    public function process(array $configuration, array &$records): bool
    {
        ++$this->calls;
        $this->log[] = 'initializer';
        $records[] = ['id' => $configuration['id'] ?? 'appended'];

        return true;
    }
}

/**
 * Sets the configured field to the configured value.
 */
final class SetFieldPreProcessor extends AbstractTestComponent implements PreProcessorInterface
{
    public function process(array $configuration, array &$record): bool
    {
        ++$this->calls;
        $this->log[] = 'preProcessor:' . $record['id'];
        $record[(string)$configuration['field']] = $configuration['value'];

        return true;
    }
}

/**
 * Converts the record array into an object.
 */
final class ObjectConverter extends AbstractTestComponent implements ConverterInterface
{
    public function convert(array &$record, array $configuration): object
    {
        ++$this->calls;
        $this->log[] = 'converter:' . $record['id'];

        return (object)$record;
    }
}

/**
 * Marks the converted object and the original record.
 */
final class MarkingPostProcessor extends AbstractTestComponent implements PostProcessorInterface
{
    public function process(array $configuration, mixed &$convertedRecord, array &$record): bool
    {
        ++$this->calls;
        $this->log[] = 'postProcessor:' . $record['id'];
        if (\is_object($convertedRecord)) {
            $convertedRecord->postProcessed = true;
        }
        $record['postProcessed'] = true;

        return true;
    }
}

final class RecordingFinisher extends AbstractTestComponent implements FinisherInterface
{
    /**
     * @var array<mixed>|null
     */
    public ?array $records = null;

    public mixed $result = null;

    public function process(array $configuration, array &$records, array|object &$result): bool
    {
        ++$this->calls;
        $this->log[] = 'finisher';
        $this->records = $records;
        $this->result = $result;

        return true;
    }
}

/**
 * Logs an error and returns false.
 */
final class FalseReturningFinisher extends AbstractTestComponent implements FinisherInterface, LoggingInterface
{
    use LoggingTrait;

    public function process(array $configuration, array &$records, array|object &$result): bool
    {
        ++$this->calls;
        $this->log[] = 'false finisher';
        $this->logMessage('Report', 'Report could not be sent', Message::SEVERITY_ERROR, 1794800901);

        return false;
    }
}

/**
 * Tries to replace the result with an array.
 */
final class ReplacingFinisher extends AbstractTestComponent implements FinisherInterface
{
    public function process(array $configuration, array &$records, array|object &$result): bool
    {
        $result = ['replaced'];

        return true;
    }
}

/**
 * Reports one notice per processed record.
 */
final class LoggingPreProcessor extends AbstractTestComponent implements PreProcessorInterface, LoggingInterface
{
    use LoggingTrait;

    public function process(array $configuration, array &$record): bool
    {
        $this->logMessage('Processed', 'Record ' . $record['id'], Message::SEVERITY_NOTICE);

        return true;
    }
}

/**
 * Components implementing the pipeline contracts. They write to a shared
 * call log to check the order.
 */
abstract class AbstractPipelineComponent
{
    public int $calls = 0;

    /**
     * @param list<string> $log
     */
    public function __construct(public array &$log = [])
    {
    }
}

final class LogInitializer extends AbstractPipelineComponent implements Pipeline\InitializerInterface
{
    public ?Pipeline\TaskContext $context = null;

    public function initialize(Pipeline\TaskContext $context): void
    {
        ++$this->calls;
        $this->context = $context;
        $this->log[] = 'initializer';
    }
}

/**
 * Sets the configured field to the configured value.
 */
final class FieldPreProcessor extends AbstractPipelineComponent implements Pipeline\PreProcessorInterface, ConfigurableInterface
{
    use ConfigurableTrait;

    public function isConfigurationValid(array $configuration): bool
    {
        return isset($configuration['field']);
    }

    public function process(array $record): array
    {
        ++$this->calls;
        $this->log[] = 'preProcessor:' . ($record['id'] ?? '');
        $record[(string)$this->configuration['field']] = $this->configuration['value'] ?? null;

        return $record;
    }
}

final class ToObjectConverter extends AbstractPipelineComponent implements Pipeline\ConverterInterface
{
    public function convert(array $record): object
    {
        ++$this->calls;
        $this->log[] = 'converter:' . $record['id'];

        return (object)$record;
    }
}

final class MarkPostProcessor extends AbstractPipelineComponent implements Pipeline\PostProcessorInterface
{
    public function process(mixed $convertedRecord, array $record): mixed
    {
        ++$this->calls;
        $this->log[] = 'postProcessor:' . $record['id'];
        if (\is_object($convertedRecord)) {
            $convertedRecord = clone $convertedRecord;
            $convertedRecord->postProcessed = true;
        }

        return $convertedRecord;
    }
}

final class ResultFinisher extends AbstractPipelineComponent implements Pipeline\FinisherInterface
{
    public ?ResultInterface $result = null;

    public ?Pipeline\TaskContext $context = null;

    public function finish(Pipeline\TaskContext $context): void
    {
        ++$this->calls;
        $this->log[] = 'finisher';
        $this->result = $context->result;
        $this->context = $context;
    }
}

/**
 * Target that records the number of persisted records at each batch flush.
 */
final class BatchAwareTarget implements DataTargetInterface, BatchAwareInterface
{
    public int $persisted = 0;

    /**
     * @var list<int>
     */
    public array $flushedAt = [];

    /**
     * @param list<string> $log
     */
    public function __construct(public array &$log = [])
    {
    }

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        ++$this->persisted;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        $this->log[] = 'persistAll';

        return true;
    }

    public function flushBatch(ResultInterface $result): void
    {
        $this->flushedAt[] = $this->persisted;
        $this->log[] = 'flush:' . $this->persisted;
    }
}

final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var list<object>
     */
    public array $events = [];

    /**
     * @param list<string> $log
     */
    public function __construct(public array &$log = [])
    {
    }

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        $this->log[] = 'event:' . (new \ReflectionClass($event))->getShortName();

        return $event;
    }
}

/**
 * Source of records with field "id" that can resume after an ID.
 */
final class CursorSource implements DataSourceInterface, ResumableSourceInterface
{
    public string $resumedFrom = '';

    private string $cursor = '';

    /**
     * @param list<array{id: int}> $records
     */
    public function __construct(private readonly array $records)
    {
    }

    public function getRecords(array $configuration): iterable
    {
        $started = $this->resumedFrom === '';
        foreach ($this->records as $record) {
            if (!$started) {
                $started = (string)$record['id'] === $this->resumedFrom;
                continue;
            }
            $this->cursor = (string)$record['id'];
            yield $record;
        }
    }

    public function getCursor(): string
    {
        return $this->cursor;
    }

    public function resumeFrom(string $cursor): void
    {
        $this->resumedFrom = $cursor;
    }
}

/**
 * Source that returns other records in each run, like a queue that claims new
 * items, and opts out of checkpoints. It implements `ResumableSourceInterface`
 * as well, to check that the opt-out takes precedence.
 */
final class ClaimingSource implements DataSourceInterface, ResumableSourceInterface, NonResumableSourceInterface
{
    public ?string $resumedFrom = null;

    public int $cursorRequests = 0;

    /**
     * @param list<array{id: int}> $records
     */
    public function __construct(private readonly array $records)
    {
    }

    public function getRecords(array $configuration): iterable
    {
        yield from $this->records;
    }

    public function getCursor(): string
    {
        ++$this->cursorRequests;

        return '';
    }

    public function resumeFrom(string $cursor): void
    {
        $this->resumedFrom = $cursor;
    }
}

/**
 * Batch aware target that records the IDs of persisted records and fails when
 * persisting the record with the given ID.
 */
final class FailingBatchTarget implements DataTargetInterface, BatchAwareInterface
{
    /**
     * @var list<int>
     */
    public array $ids = [];

    public function __construct(public int $failAtId = 0)
    {
    }

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $id = \is_array($object) ? (int)$object['id'] : 0;
        if ($id === $this->failAtId) {
            throw new \RuntimeException('Persisting failed', 1794500100);
        }
        $this->ids[] = $id;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        return true;
    }

    public function flushBatch(ResultInterface $result): void
    {
    }
}

/**
 * Target that assigns IDs starting at 100 and keeps the written records.
 * Records whose field "uid" is in `$skippedIds` are not written. Identifies
 * records by the position of their `persist()` call since the start of the
 * transfer (it is not batch aware) and checks that the record at the
 * position is the one asked for.
 */
final class IdentifyingTarget implements DataTargetInterface, IdentifyingTargetInterface
{
    /**
     * @var array<string, array<mixed>|object> target ID => record
     */
    public array $records = [];

    /**
     * @var list<mixed>
     */
    public array $skippedIds = [];

    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @var array<int, string> position of the `persist()` call => target ID
     */
    private array $idsByPosition = [];

    private int $position = 0;

    private int $lastId = 99;

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $position = $this->position++;
        if (\is_array($object) && \in_array($object['uid'] ?? null, $this->skippedIds, true)) {
            return false;
        }
        $id = (string)++$this->lastId;
        $this->records[$id] = $object;
        $this->idsByPosition[$position] = $id;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        $this->position = 0;
        $this->idsByPosition = [];

        return true;
    }

    public function getTargetId(array|object $record, int $position): string
    {
        $this->log[] = 'getTargetId:' . (string)uidOf($record) . '@' . $position;

        return idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600101);
    }
}

/**
 * Batch aware target that assigns IDs (starting at 100) only when the batch is
 * flushed, like an ORM that writes on flush. Records whose field "uid" is in
 * `$skippedIds` are not written. Identifies records by the position of their
 * `persist()` call since the last `flushBatch()`.
 */
final class FlushingIdentifyingTarget implements DataTargetInterface, BatchAwareInterface, IdentifyingTargetInterface
{
    /**
     * @var array<int, array<mixed>|object> position => record
     */
    private array $pending = [];

    /**
     * @var array<string, array<mixed>|object> target ID => record
     */
    public array $records = [];

    /**
     * @var list<mixed>
     */
    public array $skippedIds = [];

    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @var array<int, string> position in the flushed batch => target ID
     */
    private array $idsByPosition = [];

    private int $position = 0;

    private int $lastId = 99;

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $position = $this->position++;
        if (\is_array($object) && \in_array($object['uid'] ?? null, $this->skippedIds, true)) {
            return false;
        }
        $this->pending[$position] = $object;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        return true;
    }

    public function flushBatch(ResultInterface $result): void
    {
        $this->idsByPosition = [];
        foreach ($this->pending as $position => $record) {
            $id = (string)++$this->lastId;
            $this->records[$id] = $record;
            $this->idsByPosition[$position] = $id;
        }
        $this->pending = [];
        $this->position = 0;
    }

    public function getTargetId(array|object $record, int $position): string
    {
        $this->log[] = 'getTargetId:' . (string)uidOf($record) . '@' . $position;

        return idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600102);
    }
}

/**
 * Returns the field "uid" of an array or object record.
 *
 * @param array<mixed>|object $record
 */
function uidOf(array|object $record): mixed
{
    return \is_array($record) ? $record['uid'] ?? null : $record->uid ?? null;
}

/**
 * Returns the target ID written at the position, and checks that the record
 * written there is the one asked for.
 *
 * @param array<int, string> $idsByPosition
 * @param array<string, array<mixed>|object> $records target ID => record
 * @param array<mixed>|object $record
 */
function idAtPosition(array $idsByPosition, array $records, array|object $record, int $position, int $code): string
{
    $id = $idsByPosition[$position] ?? null;
    if ($id === null) {
        throw new \OutOfBoundsException(\sprintf('No record was written at position %d', $position), $code);
    }
    if ($records[$id] !== $record) {
        throw new \LogicException(\sprintf('Another record was written at position %d', $position), 1794600108);
    }

    return $id;
}

/**
 * Batch aware target that assigns IDs (starting at 100) when the batch is
 * flushed. Records whose field "uid" is in `$skippedIds` are not accepted
 * (`persist()` returns `false`); records whose "uid" is in `$rejectedIds` are
 * accepted, but not written on flush and reported as rejected, as are the
 * records of the `persist()` calls at `$rejectedPositions` of each batch.
 * Identifies records by the position of their `persist()` call since the
 * last `flushBatch()`.
 */
final class RejectingFlushingTarget implements DataTargetInterface, BatchAwareInterface, IdentifyingTargetInterface, ReportsRejectedRecordsInterface, FailureAwareInterface
{
    /**
     * @var array<int, array<mixed>|object> position => record
     */
    private array $pending = [];

    /**
     * @var array<string, array<mixed>|object> target ID => record
     */
    public array $records = [];

    /**
     * @var list<array<mixed>|object>
     */
    public array $rejected = [];

    /**
     * @var list<mixed>
     */
    public array $rejectedIds = [];

    /**
     * @var list<int> positions of `persist()` calls in each batch
     */
    public array $rejectedPositions = [];

    /**
     * @var list<mixed>
     */
    public array $skippedIds = [];

    public bool $failOnFlush = false;

    public bool $failOnPersistAll = false;

    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @var array<int, string> position in the flushed batch => target ID
     */
    private array $idsByPosition = [];

    /**
     * @var array<int, array<mixed>|object> position in the flushed batch => rejected record
     */
    private array $rejectedByPosition = [];

    private int $position = 0;

    private int $lastId = 99;

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $position = $this->position++;
        if (\in_array(uidOf($object), $this->skippedIds, true)) {
            return false;
        }
        $this->pending[$position] = $object;

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        if ($this->failOnPersistAll) {
            throw new \RuntimeException('persistAll failed', 1794600106);
        }

        return true;
    }

    public function flushBatch(ResultInterface $result): void
    {
        $this->log[] = 'flush';
        if ($this->failOnFlush) {
            throw new \RuntimeException('flush failed', 1794600107);
        }
        $this->idsByPosition = [];
        $this->rejectedByPosition = [];
        foreach ($this->pending as $position => $record) {
            if (\in_array(uidOf($record), $this->rejectedIds, true) || \in_array($position, $this->rejectedPositions, true)) {
                $this->rejected[] = $record;
                $this->rejectedByPosition[$position] = $record;
                continue;
            }
            $id = (string)++$this->lastId;
            $this->records[$id] = $record;
            $this->idsByPosition[$position] = $id;
        }
        $this->pending = [];
        $this->position = 0;
    }

    public function isRejected(array|object $record, int $position): bool
    {
        $this->log[] = 'isRejected:' . (string)uidOf($record);
        if ($this->pending !== []) {
            throw new \LogicException('Asked before the batch was flushed', 1794600103);
        }
        if (isset($this->rejectedByPosition[$position])) {
            if ($this->rejectedByPosition[$position] !== $record) {
                throw new \LogicException(\sprintf('Another record was rejected at position %d', $position), 1794600109);
            }

            return true;
        }
        idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600110);

        return false;
    }

    public function getTargetId(array|object $record, int $position): string
    {
        return idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600104);
    }

    public function fail(\Throwable $error): void
    {
        $this->log[] = 'fail';
        $this->pending = [];
        $this->position = 0;
    }
}

/**
 * Target that is not batch aware and writes records at once. Records whose
 * field "uid" is in `$skippedIds` are not accepted (`persist()` returns
 * `false`); records whose "uid" is in `$rejectedIds` are accepted in
 * `persist()`, but not written and reported as rejected, as are the records
 * of the `persist()` calls at `$rejectedPositions`. A record whose "uid" is
 * `$failOnId` makes `persist()` throw. Identifies records by the position of
 * their `persist()` call since the start of the transfer; starts counting
 * again after `persistAll()` and `fail()`.
 */
final class RejectingIdentifyingTarget implements DataTargetInterface, IdentifyingTargetInterface, ReportsRejectedRecordsInterface, FailureAwareInterface
{
    public mixed $failOnId = null;

    /**
     * @var array<string, array<mixed>|object> target ID => record
     */
    public array $records = [];

    /**
     * @var list<mixed>
     */
    public array $rejectedIds = [];

    /**
     * @var list<int> positions of `persist()` calls since the start of the transfer
     */
    public array $rejectedPositions = [];

    /**
     * @var list<mixed>
     */
    public array $skippedIds = [];

    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @var array<int, string> position => target ID
     */
    private array $idsByPosition = [];

    /**
     * @var array<int, array<mixed>|object> position => rejected record
     */
    private array $rejectedByPosition = [];

    private int $position = 0;

    private int $lastId = 99;

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $position = $this->position++;
        if (\in_array(uidOf($object), $this->skippedIds, true)) {
            return false;
        }
        if ($this->failOnId !== null && uidOf($object) === $this->failOnId) {
            throw new \RuntimeException('persist failed', 1794600111);
        }
        if (\in_array(uidOf($object), $this->rejectedIds, true) || \in_array($position, $this->rejectedPositions, true)) {
            $this->rejectedByPosition[$position] = $object;
        } else {
            $id = (string)++$this->lastId;
            $this->records[$id] = $object;
            $this->idsByPosition[$position] = $id;
        }

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): bool
    {
        $this->position = 0;
        $this->idsByPosition = [];
        $this->rejectedByPosition = [];

        return true;
    }

    public function isRejected(array|object $record, int $position): bool
    {
        $this->log[] = 'isRejected:' . (string)uidOf($record) . '@' . $position;
        if (isset($this->rejectedByPosition[$position])) {
            if ($this->rejectedByPosition[$position] !== $record) {
                throw new \LogicException(\sprintf('Another record was rejected at position %d', $position), 1794600109);
            }

            return true;
        }
        idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600110);

        return false;
    }

    public function getTargetId(array|object $record, int $position): string
    {
        return idAtPosition($this->idsByPosition, $this->records, $record, $position, 1794600105);
    }

    public function fail(\Throwable $error): void
    {
        $this->log[] = 'fail';
        $this->position = 0;
        $this->idsByPosition = [];
        $this->rejectedByPosition = [];
    }
}

/**
 * Accepts records whose field "id" is not in the list of rejected IDs.
 */
final class RejectingFilter extends AbstractPipelineComponent implements Pipeline\FilterInterface, DisableableInterface, LoggingInterface
{
    use LoggingTrait;

    /**
     * @var list<mixed>
     */
    public array $rejectedIds = [];

    public bool $disabled = false;

    public function accepts(array $record): bool
    {
        ++$this->calls;
        $this->log[] = 'filter:' . $record['id'];
        $this->logMessage('Filter', 'checked ' . $record['id']);

        return !\in_array($record['id'], $this->rejectedIds, true);
    }

    public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
    {
        return $this->disabled;
    }
}

/**
 * Accepts all records and remembers the pre-processed and the source record.
 */
final class ProcessedRecordFilter extends AbstractPipelineComponent implements Pipeline\ProcessedRecordFilterInterface
{
    /**
     * @var list<array{array<mixed>, array<mixed>}>
     */
    public array $received = [];

    public function accepts(array $record): bool
    {
        throw new \LogicException('The processor calls acceptsProcessed().', 1794700101);
    }

    public function acceptsProcessed(array $record, array $sourceRecord): bool
    {
        ++$this->calls;
        $this->log[] = 'processedFilter:' . $sourceRecord['id'];
        $this->received[] = [$record, $sourceRecord];

        return true;
    }
}

/**
 * Target that records calls of persistAll() and persistEmptyRun()
 */
final class EmptyRunTarget implements DataTargetInterface, ConfigurableInterface, \CPSIT\ImportExportCore\Persistence\EmptyRunAwareInterface
{
    use ConfigurableTrait;

    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $emptyRunConfiguration = null;

    public ?\CPSIT\ImportExportCore\Domain\Model\ResultInterface $emptyRunResult = null;

    public function isConfigurationValid(array $configuration): bool
    {
        return true;
    }

    public function persist(array|object $object, ?array $configuration = null): bool
    {
        $this->calls[] = 'persist';

        return true;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
        $this->calls[] = 'persistAll';
    }

    public function persistEmptyRun(\CPSIT\ImportExportCore\Domain\Model\ResultInterface $result, ?array $configuration = null): void
    {
        $this->calls[] = 'persistEmptyRun';
        $this->emptyRunResult = $result;
        $this->emptyRunConfiguration = $configuration;
    }
}

/**
 * Target whose `persist()` returns the given value, e.g. `null` like targets
 * that return nothing.
 */
final class ReturningTarget implements DataTargetInterface
{
    /**
     * @var list<array<mixed>|object>
     */
    public array $persisted = [];

    public function __construct(private readonly mixed $returnValue)
    {
    }

    public function persist(array|object $object, ?array $configuration = null): mixed
    {
        $this->persisted[] = $object;

        return $this->returnValue;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
    }
}

/**
 * Target whose `persist()` has no return value.
 */
final class VoidTarget implements DataTargetInterface
{
    /**
     * @var list<array<mixed>|object>
     */
    public array $persisted = [];

    public function persist(array|object $object, ?array $configuration = null): void
    {
        $this->persisted[] = $object;
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
    }
}

/**
 * Source that returns the given records and records the calls of
 * `completeBatch()`.
 */
class BatchCompletingSource implements DataSourceInterface, BatchCompletableSourceInterface
{
    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @param list<array<mixed>> $records
     */
    public function __construct(private readonly array $records)
    {
    }

    public function getRecords(array $configuration): iterable
    {
        yield from $this->records;
    }

    public function completeBatch(int $recordCount, ResultInterface $result): void
    {
        $this->log[] = 'completeBatch:' . $recordCount;
    }
}

/**
 * Source that returns the given records and records the calls of
 * `completeBatch()` and `completeBatchExcept()`.
 */
final class PartialBatchCompletingSource extends BatchCompletingSource implements PartialBatchCompletableSourceInterface
{
    public function completeBatchExcept(int $recordCount, array $rejectedPositions, ResultInterface $result): void
    {
        $this->log[] = 'completeBatchExcept:' . $recordCount . ':' . implode(',', $rejectedPositions);
    }
}
