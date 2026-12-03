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
 * records written later: `idField` must not be empty. The target ID of a
 * record is taken from `targetIdField` if set, otherwise from `idField`.
 * Records without a target ID (empty, `0`, a number below 1, or not a
 * scalar) are not written. With `targetIdField`, the row with the target ID
 * in `idField` is updated; without it, the row is found by `key` (default:
 * `idField`). Only the fields of the record are written. A record whose row
 * does not exist is not inserted: it is not written, and the target reports
 * warning 1794700032 once per batch with the target IDs. Updates use the
 * transaction of the batch.
 *
 * In the processor, records that are not written in mode `update-only` are
 * skipped before `persist()` (`isDisabled()`), on the record after the
 * pre-processors: they are counted as skipped and get no ID mapping, so they
 * are processed again in the next run. Converters and post-processors should
 * not change the target ID or the key fields then.
 *
 * Configuration:
 *
 * - `table` (string, required): table name, optionally `schema.table`
 * - `connection` (string, default `default`): name of the connection in the
 *   connection provider
 * - `key` (list of strings): fields identifying an existing row, e.g.
 *   `['import_source', 'import_id']`. Without key, all records are inserted.
 * - `idField` (string, default `id`): primary key column. Its value is
 *   reported as target ID for the ID map: taken from the record, from the
 *   existing row on update, or from the generated ID after an insert. Set it
 *   to '' for tables without such a column; the target reports no IDs then.
 * - `mode` (string, default `upsert`): `upsert` updates existing rows and
 *   inserts the other records, as described above. `update-only` only
 *   updates existing rows, as described above.
 * - `targetIdField` (string): only in mode `update-only`. Field of the record
 *   holding the target ID, if it is not `idField`. It is not written.
 */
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
     * Target IDs listed at most in warning WARNING_ROWS_NOT_FOUND
     */
    public const int MAX_IDS_IN_WARNING = 20;

    /**
     * Records of the current batch with their IDs.
     *
     * @var list<array{array<mixed>, string}>
     */
    protected array $written = [];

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
     * were not written because their row does not exist, by table.
     *
     * @var array<string, list<string>>
     */
    private array $rowsNotFound = [];

    /**
     * Mode `update-only`: the row that `isDisabled()` found for the last
     * record, so that `persist()` does not look it up again: conditions,
     * connection name, table and ID of the row.
     *
     * @var array{array<string, mixed>, string, string, string}|null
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
        if ($mode !== self::MODE_UPDATE_ONLY || self::idFieldIn($configuration) === '') {
            return false;
        }
        $targetIdField = $configuration[self::KEY_TARGET_ID_FIELD] ?? null;

        return $targetIdField === null || (\is_string($targetIdField) && $targetIdField !== '');
    }

    /**
     * In mode `update-only`, a record is skipped if it has no target ID or if
     * its row does not exist. In mode `upsert`, no record is skipped.
     */
    public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
    {
        $this->checkedRow = null;
        if (!self::isUpdateOnly($configuration) || !$this->isConfigurationValid($configuration)) {
            return false;
        }
        $targetId = $record[self::targetIdFieldIn($configuration)] ?? null;
        if (!self::isValidTargetId($targetId)) {
            return true;
        }
        /** @var string $connectionName */
        $connectionName = $configuration[self::KEY_CONNECTION] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        /** @var string $table */
        $table = $configuration[self::KEY_TABLE];
        $conditions = $this->updateConditions($configuration, $record);
        $existingId = $conditions === []
            ? null
            : $this->findExisting($this->connectionProvider->getConnection($connectionName), $table, self::idFieldIn($configuration), $conditions);
        if ($existingId === null) {
            /** @var bool|float|int|string $targetId */
            $this->rowsNotFound[$table][] = (string)$targetId;

            return true;
        }
        $this->checkedRow = [$conditions, $connectionName, $table, $existingId];

        return false;
    }

    /**
     * @return bool true if the record was inserted, false if it updated a row
     *              or, in mode `update-only`, was not written
     */
    public function persist(array|object $object, ?array $configuration = null): bool
    {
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
            return $this->updateExisting($object, $configuration, $connectionName, $table);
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
                $this->written[] = [$object, $existingId];

                return false;
            }
        }

        Queries::insert($connection, $table, $object);
        $this->written[] = [$object, $this->insertedId($connection, $idField, $object)];

        return true;
    }

    /**
     * Commits the rows written since the last batch.
     */
    public function flushBatch(ResultInterface $result): void
    {
        $this->commit();
        $this->batchFlushed = true;
        $this->reportRowsNotFound();
    }

    public function persistAll(mixed $result = null, ?array $configuration = null): void
    {
        $this->commit();
        $this->reportRowsNotFound();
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
        $this->batchFlushed = false;
        $this->rowsNotFound = [];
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
     * Returns the ID of a record of the current batch.
     */
    public function getTargetId(array|object $record): string
    {
        foreach ($this->written as [$written, $id]) {
            if ($written !== $record) {
                continue;
            }
            if ($id === '') {
                throw new \LogicException('The target did not get an ID for the record.', 1794700028);
            }

            return $id;
        }

        throw new \LogicException('The record was not written in the current batch.', 1794700024);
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
     * the record. A record without target ID, or whose row does not exist,
     * is not written.
     *
     * @param array<mixed> $record
     * @param array<mixed> $configuration
     */
    private function updateExisting(array $record, array $configuration, string $connectionName, string $table): bool
    {
        $checkedRow = $this->checkedRow;
        $this->checkedRow = null;
        $idField = self::idFieldIn($configuration);
        $targetIdField = self::targetIdFieldIn($configuration);
        $targetId = $record[$targetIdField] ?? null;
        if (!self::isValidTargetId($targetId)) {
            return false;
        }
        $columns = $record;
        if ($targetIdField !== $idField) {
            unset($columns[$targetIdField]);
        }
        $this->assertValidRecord($columns);
        $conditions = $this->updateConditions($configuration, $record);

        $connection = $this->connectionProvider->getConnection($connectionName);
        $this->beginBatch($connectionName, $connection);

        if ($checkedRow !== null && [$checkedRow[0], $checkedRow[1], $checkedRow[2]] === [$conditions, $connectionName, $table]) {
            $existingId = $checkedRow[3];
        } else {
            $existingId = $conditions === [] ? null : $this->findExisting($connection, $table, $idField, $conditions);
        }
        if ($existingId === null) {
            /** @var bool|float|int|string $targetId */
            $this->rowsNotFound[$table][] = (string)$targetId;

            return false;
        }
        /** @var array<string, mixed> $columns checked by assertValidRecord() */
        Queries::update($connection, $table, $columns, $conditions);
        $this->written[] = [$record, $existingId];

        return false;
    }

    /**
     * Starts the batch on the first write, and its transaction on the first
     * write to the connection.
     */
    private function beginBatch(string $connectionName, Connection $connection): void
    {
        if ($this->batchFlushed) {
            $this->written = [];
            $this->batchFlushed = false;
        }
        if (!isset($this->transactions[$connectionName])) {
            $connection->beginTransaction();
            $this->transactions[$connectionName] = $connection;
        }
    }

    /**
     * Mode `update-only`: conditions finding the row of a record. With
     * `targetIdField`, the target ID in `idField`; otherwise the key fields
     * (default: `idField`). No conditions if the record has none of the key
     * fields.
     *
     * @param array<mixed> $configuration
     * @param array<mixed> $record
     * @return array<string, mixed>
     */
    private function updateConditions(array $configuration, array $record): array
    {
        $idField = self::idFieldIn($configuration);
        $targetIdField = self::targetIdFieldIn($configuration);
        if ($targetIdField !== $idField) {
            return [$idField => $record[$targetIdField] ?? null];
        }
        /** @var list<string> $key */
        $key = $configuration[self::KEY_KEY] ?? [];

        return $this->keyConditions($key === [] ? [$idField] : $key, $record);
    }

    /**
     * Logs one warning per table for the records of the batch that were not
     * written because their row does not exist.
     */
    private function reportRowsNotFound(): void
    {
        foreach ($this->rowsNotFound as $table => $targetIds) {
            $more = \count($targetIds) - self::MAX_IDS_IN_WARNING;
            $this->logMessage(
                'Rows to update not found',
                \sprintf(
                    '%d record(s) were not written: table "%s" has no row to update for the target ID(s) %s.',
                    \count($targetIds),
                    $table,
                    implode(', ', \array_slice($targetIds, 0, self::MAX_IDS_IN_WARNING)) . ($more > 0 ? \sprintf(' and %d more', $more) : '')
                ),
                Message::SEVERITY_WARNING,
                self::WARNING_ROWS_NOT_FOUND
            );
        }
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
     * A target ID is a positive number or a non-empty string that is not a
     * number below 1.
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
