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

namespace CPSIT\ImportExportCore\Dbal;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Component\DisableableInterface;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Persistence\BatchAwareInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Persistence\FailureAwareInterface;
use CPSIT\ImportExportCore\Persistence\IdentifyingTargetInterface;
use Doctrine\DBAL\Connection;

/**
 * Writes records into a database table via Doctrine DBAL. Requires the package
 * doctrine/dbal.
 *
 * Records must be arrays of column => scalar or null. With `key`, a record
 * updates the existing row with the same values in the key fields, if there
 * is one; otherwise it is inserted. A record without any of the key fields
 * is inserted, e.g. a new record after `TargetIdPreProcessor`.
 *
 * Each batch is written in one transaction, committed in `flushBatch()`. If a
 * task fails, the transaction of the current batch is rolled back in
 * `fail()`, and a resumed run continues after the last committed batch.
 *
 * Mode `update-only`, e.g. for a second task that sets fields referring to
 * records written later, only updates rows that exist and never inserts:
 *
 * * The target ID of a record is taken from `targetIdField` if set,
 *   otherwise from `idField`. Records without a target ID (missing, empty,
 *   `0`, a number below 1, or not a string or number) are not written; the
 *   target reports notice 1794700033 once per batch with their number.
 * * The row whose `idField` holds the target ID is updated, with the fields
 *   of the record except `idField` and `targetIdField`. Exactly one row is
 *   touched, and the target ID reported for the ID map is the ID of that row.
 * * A record whose row does not exist is not written; the target reports
 *   warning 1794700032 once per batch with the target IDs.
 * * Lookups and updates use the transaction of the batch.
 *
 * In the processor, these records are skipped before `persist()`
 * (`isDisabled()`), on the record after the pre-processors: they are counted
 * as skipped and get no ID mapping, so they are processed again in the next
 * run. If a converter or post-processor changes the target ID, `persist()`
 * looks up the row again; a record whose row does not exist then is not
 * written either: `persist()` returns `false`, and the record is counted as
 * skipped and gets no ID mapping as well.
 *
 * `getTargetId()` returns the ID of the record written by the `persist()`
 * call at the given position of the current batch (see
 * `IdentifyingTargetInterface`): equal records of one batch, e.g. two new
 * records without ID, get the IDs of their own rows.
 */
#[AsComponent('target.database@1')]
class DataTargetDBAL implements DataTargetInterface, ConfigurableInterface, BatchAwareInterface, IdentifyingTargetInterface, FailureAwareInterface, DisableableInterface, LoggingInterface
{
    use ConfigurableTrait;
    use LoggingTrait;

    public const string KEY_CONNECTION = 'connection';
    public const string KEY_TABLE = 'table';
    public const string KEY_KEY = 'key';
    public const string KEY_ID_FIELD = 'idField';
    public const string DEFAULT_ID_FIELD = 'id';
    public const string KEY_MODE = 'mode';
    public const string KEY_TARGET_ID_FIELD = 'targetIdField';
    public const string MODE_UPSERT = 'upsert';
    public const string MODE_UPDATE_ONLY = 'update-only';

    /**
     * Message ID: in mode `update-only`, records were not written because
     * their row does not exist.
     */
    public const int WARNING_ROWS_NOT_FOUND = 1794700032;

    /**
     * Message ID: in mode `update-only`, records were not written because
     * they have no target ID.
     */
    public const int NOTICE_NO_TARGET_ID = 1794700033;

    /**
     * Target IDs listed at most in warning WARNING_ROWS_NOT_FOUND
     */
    public const int MAX_IDS_IN_WARNING = 20;

    /**
     * IDs of the records written in the current batch, by position of the
     * `persist()` call
     *
     * @var array<int<0, max>, string>
     */
    protected array $written = [];

    /**
     * Position of the next `persist()` call in the current batch
     *
     * @var int<0, max>
     */
    protected int $position = 0;

    /**
     * Whether the next `persist()` starts a new batch.
     */
    protected bool $batchFlushed = false;

    /**
     * Connections with an open transaction for the current batch.
     *
     * @var array<string, Connection>
     */
    protected array $transactions = [];

    /**
     * Mode `update-only`: target IDs of the records of the current batch that
     * were not written because their row does not exist, by table and ID
     * field.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $rowsNotFound = [];

    /**
     * Mode `update-only`: number of records of the current batch that were
     * not written because they have no target ID, by table and target ID
     * field.
     *
     * @var array<string, array<string, int>>
     */
    private array $withoutTargetId = [];

    /**
     * Mode `update-only`: the row that `isDisabled()` found for the last
     * record, so that `persist()` does not look it up again: connection name,
     * table, target ID and ID of the row.
     *
     * @var array{string, string, string, string}|null
     */
    private ?array $checkedRow = null;

    public function __construct(protected readonly ConnectionProviderInterface $connectionProvider)
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        if (!Identifier::isTable($configuration[self::KEY_TABLE] ?? null)) {
            return false;
        }
        if (isset($configuration[self::KEY_CONNECTION])
            && (!\is_string($configuration[self::KEY_CONNECTION]) || $configuration[self::KEY_CONNECTION] === '')
        ) {
            return false;
        }
        if (isset($configuration[self::KEY_ID_FIELD])
            && $configuration[self::KEY_ID_FIELD] !== ''
            && !Identifier::isColumn($configuration[self::KEY_ID_FIELD])
        ) {
            return false;
        }
        $key = $configuration[self::KEY_KEY] ?? [];
        if (!\is_array($key) || !array_is_list($key) || array_filter($key, Identifier::isColumn(...)) !== $key) {
            return false;
        }
        $mode = $configuration[self::KEY_MODE] ?? self::MODE_UPSERT;
        if ($mode === self::MODE_UPSERT) {
            return !isset($configuration[self::KEY_TARGET_ID_FIELD]);
        }
        $idField = self::idFieldIn($configuration);
        if ($mode !== self::MODE_UPDATE_ONLY || $idField === '') {
            return false;
        }
        $targetIdField = $configuration[self::KEY_TARGET_ID_FIELD] ?? null;
        if ($targetIdField === null) {
            return $key === [] || $key === [$idField];
        }

        return \is_string($targetIdField) && $targetIdField !== '' && $targetIdField !== $idField && $key === [];
    }

    /**
     * In mode `update-only`, a record is skipped if it has no target ID or if
     * its row does not exist. In mode `upsert`, no record is skipped.
     *
     * The lookup starts the batch, so that it is part of the transaction of
     * the batch.
     */
    public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
    {
        $this->checkedRow = null;
        if (!self::isUpdateOnly($configuration) || !$this->isConfigurationValid($configuration)) {
            return false;
        }
        /** @var string $connectionName */
        $connectionName = $configuration[self::KEY_CONNECTION] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        /** @var string $table */
        $table = $configuration[self::KEY_TABLE];
        $idField = self::idFieldIn($configuration);
        $targetIdField = self::targetIdFieldIn($configuration);
        $targetId = $record[$targetIdField] ?? null;
        if (!self::isValidTargetId($targetId)) {
            $this->withoutTargetId[$table][$targetIdField] = ($this->withoutTargetId[$table][$targetIdField] ?? 0) + 1;

            return true;
        }
        $existingId = $this->findTargetRow($connectionName, $table, $idField, $targetId);
        if ($existingId === null) {
            $this->rowsNotFound[$table][$idField][] = (string)$targetId;

            return true;
        }
        $this->checkedRow = [$connectionName, $table, (string)$targetId, $existingId];

        return false;
    }

    /**
     * @return bool true if the record was inserted or updated a row, false if
     *              it was not written (mode `update-only`: no target ID, or
     *              no row with the target ID)
     */
    public function persist(array|object $object, ?array $configuration = null): bool
    {
        // Every call counts for the positions, also one that throws.
        $this->startBatchIfFlushed();
        $position = $this->position++;
        if (!\is_array($object)) {
            throw new \UnexpectedValueException(
                \sprintf('Only arrays can be written into a database table, got %s.', get_debug_type($object)),
                1794700021
            );
        }
        $configuration ??= $this->configuration;
        if (!$this->isConfigurationValid($configuration)) {
            throw new \UnexpectedValueException('Invalid configuration for the DBAL data target.', 1794700022);
        }
        /** @var string $connectionName */
        $connectionName = $configuration[self::KEY_CONNECTION] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        /** @var string $table */
        $table = $configuration[self::KEY_TABLE];
        if (self::isUpdateOnly($configuration)) {
            return $this->updateExisting($object, $configuration, $connectionName, $table, $position);
        }
        $this->checkedRow = null;
        $this->assertValidRecord($object);

        $connection = $this->connectionProvider->getConnection($connectionName);
        /** @var string $idField */
        $idField = $configuration[self::KEY_ID_FIELD] ?? self::DEFAULT_ID_FIELD;
        /** @var list<string> $key */
        $key = $configuration[self::KEY_KEY] ?? [];

        $this->beginBatch($connectionName, $connection);

        $conditions = $this->keyConditions($key, $object);
        if ($conditions !== []) {
            $existingId = $this->findExisting($connection, $table, $idField, $conditions);
            if ($existingId !== null) {
                Queries::update($connection, $table, $object, $conditions);
                $this->written[$position] = $existingId;

                return true;
            }
        }

        Queries::insert($connection, $table, $object);
        $this->written[$position] = $this->insertedId($connection, $idField, $object);

        return true;
    }

    /**
     * Commits the rows written since the last batch.
     */
    public function flushBatch(ResultInterface $result): void
    {
        $this->commit();
        $this->batchFlushed = true;
        $this->reportSkipped();
    }

    /**
     * Commits the rows written since the last batch. The next `persist()`
     * call starts a new batch at position 0.
     */
    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
        $this->commit();
        $this->batchFlushed = true;
        $this->reportSkipped();
    }

    /**
     * Rolls back the rows written since the last batch. All open transactions
     * are rolled back, also if one rollback throws; the first exception is
     * thrown afterwards.
     */
    public function fail(\Throwable $error): void
    {
        $transactions = $this->transactions;
        $this->transactions = [];
        $this->written = [];
        $this->position = 0;
        $this->batchFlushed = false;
        $this->rowsNotFound = [];
        $this->withoutTargetId = [];
        $this->checkedRow = null;
        $rollbackError = null;
        foreach ($transactions as $connection) {
            try {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            } catch (\Throwable $exception) {
                $rollbackError ??= $exception;
            }
        }
        if ($rollbackError !== null) {
            throw $rollbackError;
        }
    }

    /**
     * Returns the ID of the record written by the `persist()` call at
     * `$position` of the current batch. The record itself is not compared.
     */
    public function getTargetId(array|object $record, int $position): string
    {
        $id = $this->written[$position] ?? null;
        if ($id === null) {
            throw new \LogicException(
                \sprintf('The record at position %d was not written in the current batch.', $position),
                1794700024
            );
        }
        if ($id === '') {
            throw new \LogicException('The target did not get an ID for the record.', 1794700028);
        }

        return $id;
    }

    /**
     * Each connection is forgotten before its commit: after a failed commit,
     * DBAL has closed the transaction of the batch, and a later `fail()` must
     * not roll back an outer transaction of the connection.
     */
    protected function commit(): void
    {
        foreach ($this->transactions as $name => $connection) {
            unset($this->transactions[$name]);
            $connection->commit();
        }
    }

    /**
     * Requires a generated ID column. For tables without one, set `idField`
     * to '': depending on the platform, the result is '', the ID of an earlier
     * insert, or an error (PostgreSQL).
     */
    protected function lastInsertId(Connection $connection): string
    {
        try {
            return (string)$connection->lastInsertId();
        } catch (\Doctrine\DBAL\Exception) {
            return '';
        }
    }

    /**
     * Returns no conditions if the record has none of the key fields: it is
     * inserted then.
     *
     * @param list<string> $key
     * @param array<mixed> $record
     * @return array<string, mixed>
     */
    protected function keyConditions(array $key, array $record): array
    {
        $present = array_filter($key, static fn (string $field): bool => \array_key_exists($field, $record));
        if ($present === []) {
            return [];
        }
        $conditions = [];
        foreach ($key as $field) {
            if (!\array_key_exists($field, $record)) {
                throw new \UnexpectedValueException(
                    \sprintf('Key field "%s" is missing in the record.', $field),
                    1794700025
                );
            }
            $conditions[$field] = $record[$field];
        }

        return $conditions;
    }

    /**
     * Returns the ID of the row matching the conditions, '' if the target
     * reports no IDs, or null if there is no such row.
     *
     * @param array<string, mixed> $conditions
     */
    protected function findExisting(Connection $connection, string $table, string $idField, array $conditions): ?string
    {
        $query = Queries::builder($connection)
            ->select($idField === '' ? '1' : Identifier::quote($connection, $idField))
            ->from(Identifier::quote($connection, $table))
            ->setMaxResults(1);
        Conditions::apply($query, $connection, $conditions);
        $id = $query->executeQuery()->fetchOne();
        if ($id === false) {
            return null;
        }

        return $idField === '' || !\is_scalar($id) ? '' : (string)$id;
    }

    /**
     * @param array<mixed> $record
     */
    protected function insertedId(Connection $connection, string $idField, array $record): string
    {
        if ($idField === '') {
            return '';
        }
        $id = $record[$idField] ?? null;
        if (\is_scalar($id) && $id !== '') {
            return (string)$id;
        }

        return $this->lastInsertId($connection);
    }

    /**
     * @param array<mixed> $record
     */
    protected function assertValidRecord(array $record): void
    {
        if ($record === []) {
            throw new \UnexpectedValueException('Cannot write an empty record.', 1794700026);
        }
        foreach ($record as $column => $value) {
            if (!Identifier::isColumn($column)) {
                throw new \UnexpectedValueException(
                    \sprintf('Invalid column name "%s".', $column),
                    1794700023
                );
            }
            if ($value !== null && !\is_scalar($value)) {
                throw new \UnexpectedValueException(
                    \sprintf('Value of column "%s" must be a scalar or null, got %s.', $column, get_debug_type($value)),
                    1794700027
                );
            }
        }
    }

    /**
     * Mode `update-only`: updates the row of the record with the fields of
     * the record, except `idField` and `targetIdField`. A record without
     * target ID, or whose row does not exist, is not written.
     *
     * @param array<mixed> $record
     * @param array<mixed> $configuration
     * @param int<0, max> $position position of the `persist()` call
     */
    private function updateExisting(array $record, array $configuration, string $connectionName, string $table, int $position): bool
    {
        $checkedRow = $this->checkedRow;
        $this->checkedRow = null;
        $idField = self::idFieldIn($configuration);
        $targetIdField = self::targetIdFieldIn($configuration);
        $targetId = $record[$targetIdField] ?? null;
        if (!self::isValidTargetId($targetId)) {
            $this->withoutTargetId[$table][$targetIdField] = ($this->withoutTargetId[$table][$targetIdField] ?? 0) + 1;

            return false;
        }
        $columns = $record;
        unset($columns[$idField], $columns[$targetIdField]);
        if ($columns !== []) {
            $this->assertValidRecord($columns);
        }

        if ($checkedRow !== null && [$checkedRow[0], $checkedRow[1], $checkedRow[2]] === [$connectionName, $table, (string)$targetId]) {
            $existingId = $checkedRow[3];
        } else {
            $existingId = $this->findTargetRow($connectionName, $table, $idField, $targetId);
        }
        if ($existingId === null) {
            $this->rowsNotFound[$table][$idField][] = (string)$targetId;

            return false;
        }
        $connection = $this->connectionProvider->getConnection($connectionName);
        $this->beginBatch($connectionName, $connection);
        if ($columns !== []) {
            /** @var array<string, mixed> $columns checked by assertValidRecord() */
            Queries::update($connection, $table, $columns, [$idField => $existingId]);
        }
        $this->written[$position] = $existingId;

        return true;
    }

    /**
     * Mode `update-only`: returns the ID of the row with the target ID in
     * `idField`, or null if there is none. Starts the batch first, so that the
     * lookup is part of its transaction. The target ID is a string or number
     * (`isValidTargetId()`), so the condition is a plain comparison.
     */
    private function findTargetRow(string $connectionName, string $table, string $idField, int|float|string $targetId): ?string
    {
        $connection = $this->connectionProvider->getConnection($connectionName);
        $this->beginBatch($connectionName, $connection);

        return $this->findExisting($connection, $table, $idField, [$idField => $targetId]);
    }

    /**
     * Starts the batch on the first write, and its transaction on the first
     * write to the connection.
     */
    private function beginBatch(string $connectionName, Connection $connection): void
    {
        $this->startBatchIfFlushed();
        if (!isset($this->transactions[$connectionName])) {
            $connection->beginTransaction();
            $this->transactions[$connectionName] = $connection;
        }
    }

    /**
     * Forgets the IDs of the previous batch and starts counting positions at
     * 0, on the first lookup or `persist()` call after `flushBatch()`. Until
     * then, `getTargetId()` returns the IDs of the flushed batch.
     */
    private function startBatchIfFlushed(): void
    {
        if ($this->batchFlushed) {
            $this->written = [];
            $this->position = 0;
            $this->batchFlushed = false;
        }
    }

    /**
     * Logs one message per table and field for the records of the batch that
     * were not written in mode `update-only`.
     */
    private function reportSkipped(): void
    {
        foreach ($this->withoutTargetId as $table => $fields) {
            foreach ($fields as $field => $count) {
                $this->logMessage(
                    'Records without target ID',
                    \sprintf('%d record(s) without target ID in field "%s" were not written to table "%s".', $count, $field, $table),
                    Message::SEVERITY_NOTICE,
                    self::NOTICE_NO_TARGET_ID
                );
            }
        }
        foreach ($this->rowsNotFound as $table => $fields) {
            foreach ($fields as $field => $targetIds) {
                $more = \count($targetIds) - self::MAX_IDS_IN_WARNING;
                $this->logMessage(
                    'Rows to update not found',
                    \sprintf(
                        '%d record(s) were not written: table "%s" has no row with "%s" = %s.',
                        \count($targetIds),
                        $table,
                        $field,
                        implode(', ', \array_slice($targetIds, 0, self::MAX_IDS_IN_WARNING)) . ($more > 0 ? \sprintf(' and %d more', $more) : '')
                    ),
                    Message::SEVERITY_WARNING,
                    self::WARNING_ROWS_NOT_FOUND
                );
            }
        }
        $this->withoutTargetId = [];
        $this->rowsNotFound = [];
    }

    /**
     * @param array<mixed> $configuration
     */
    private static function isUpdateOnly(array $configuration): bool
    {
        return ($configuration[self::KEY_MODE] ?? null) === self::MODE_UPDATE_ONLY;
    }

    /**
     * @param array<mixed> $configuration
     */
    private static function idFieldIn(array $configuration): string
    {
        $idField = $configuration[self::KEY_ID_FIELD] ?? self::DEFAULT_ID_FIELD;

        return \is_string($idField) ? $idField : self::DEFAULT_ID_FIELD;
    }

    /**
     * Field of the record holding the target ID in mode `update-only`
     *
     * @param array<mixed> $configuration
     */
    private static function targetIdFieldIn(array $configuration): string
    {
        $targetIdField = $configuration[self::KEY_TARGET_ID_FIELD] ?? null;

        return \is_string($targetIdField) && $targetIdField !== '' ? $targetIdField : self::idFieldIn($configuration);
    }

    /**
     * A target ID is a number of at least 1, or a non-empty string that is
     * not a number below 1.
     *
     * @phpstan-assert-if-true int|float|string $targetId
     */
    private static function isValidTargetId(mixed $targetId): bool
    {
        if (\is_int($targetId) || \is_float($targetId)) {
            return $targetId >= 1;
        }
        if (!\is_string($targetId)) {
            return false;
        }
        $targetId = trim($targetId);

        return $targetId !== '' && (!is_numeric($targetId) || (float)$targetId >= 1);
    }
}
