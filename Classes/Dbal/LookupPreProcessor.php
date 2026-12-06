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
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Looks up one row of a table for each record and copies selected columns
 * into the record, e.g. the metadata of a file. Requires the package
 * doctrine/dbal.
 *
 * Runs one query per record. The row is found by equality conditions on
 * values of the record (`match`) and on constants (`values`), combined with
 * AND. There are no implicit restrictions (e.g. on deleted or hidden rows);
 * state them as conditions. Without `orderBy`, the conditions should match at
 * most one row. If no row is found, or a field of `match` is empty in the
 * record, the record is kept unchanged (`onMissing: keep`) or an exception is
 * thrown (`onMissing: fail`).
 */
#[AsComponent('processor.lookup@1')]
final class LookupPreProcessor implements PreProcessorInterface, ConfigurableInterface, LoggingInterface
{
    use ConfigurableTrait;
    use LoggingTrait;

    public const string ON_MISSING_KEEP = 'keep';
    public const string ON_MISSING_FAIL = 'fail';

    /**
     * Message ID: the types of the columns of the table cannot be read (or it
     * has no integer or string columns), so values are passed by the rule for
     * columns of unknown type. Reported once per connection and table.
     */
    public const int NOTICE_COLUMN_TYPES_UNKNOWN = 1794700043;

    /**
     * @var array<string, array<string, Conditions::COLUMN_*>> types of the columns by connection and table
     */
    private array $columnTypes = [];

    public function __construct(private readonly ConnectionProviderInterface $connectionProvider)
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        if (!Identifier::isTable($configuration['table'] ?? null)) {
            return false;
        }
        $connection = $configuration['connection'] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        if (!\is_string($connection) || $connection === '') {
            return false;
        }
        $match = $configuration['match'] ?? null;
        if (!\is_array($match) || $match === [] || self::hasDuplicates(array_keys($match))) {
            return false;
        }
        foreach ($match as $column => $field) {
            if (!Identifier::isColumn($column) || !\is_string($field) || $field === '') {
                return false;
            }
        }
        $values = $configuration['values'] ?? [];
        if (!\is_array($values)) {
            return false;
        }
        foreach ($values as $column => $value) {
            if (!Identifier::isColumn($column) || !\is_scalar($value) || self::hasColumn($match, (string)$column)) {
                return false;
            }
        }

        return self::isValidColumnList($configuration['columns'] ?? null)
            && \is_string($configuration['prefix'] ?? '')
            && self::isValidOrderBy($configuration['orderBy'] ?? [])
            && \in_array($configuration['onMissing'] ?? self::ON_MISSING_KEEP, [self::ON_MISSING_KEEP, self::ON_MISSING_FAIL], true);
    }

    public function process(array $record): array
    {
        $conditions = $this->buildConditions($record);
        $row = $conditions === [] ? false : $this->fetchRow($conditions);
        if ($row === false) {
            return $record;
        }

        /** @var list<string> $columns */
        $columns = $this->configuration['columns'];
        $prefix = (string)($this->configuration['prefix'] ?? '');
        foreach ($columns as $index => $column) {
            $record[$prefix . $column] = $row[$index] ?? null;
        }

        return $record;
    }

    /**
     * The conditions of `match` with the values of the record, followed by
     * those of `values`; an empty array if a field of `match` is empty
     * (`onMissing: keep`)
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function buildConditions(array $record): array
    {
        /** @var array<string, string> $match */
        $match = $this->configuration['match'];
        $conditions = [];
        foreach ($match as $column => $field) {
            $value = $record[$field] ?? null;
            if (!\is_scalar($value) || $value === '') {
                $this->handleMissing(
                    \sprintf('Field "%s" of the record is empty, so no row of table "%s" can be looked up.', $field, $this->configuration['table']),
                    1794700041
                );

                return [];
            }
            $conditions[$column] = \is_string($value) ? Conditions::integerOrString($value) : $value;
        }
        /** @var array<string, int|float|string|bool> $values */
        $values = $this->configuration['values'] ?? [];

        return $conditions + $values;
    }

    /**
     * @param array<string, mixed> $conditions
     * @return list<mixed>|false
     */
    private function fetchRow(array $conditions): array|false
    {
        $configuration = $this->configuration;
        /** @var string $connectionName */
        $connectionName = $configuration['connection'] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        $connection = $this->connectionProvider->getConnection($connectionName);
        /** @var list<string> $columns */
        $columns = $configuration['columns'];
        $query = Queries::builder($connection)
            ->select(...array_map(static fn (string $column): string => Identifier::quote($connection, $column), $columns))
            ->from(Identifier::quote($connection, (string)$configuration['table']));
        Conditions::apply($query, $connection, $conditions, $this->columnTypes($connectionName, (string)$configuration['table']));
        /** @var array<string, string> $orderBy */
        $orderBy = $configuration['orderBy'] ?? [];
        foreach ($orderBy as $column => $direction) {
            $query->addOrderBy(Identifier::quote($connection, $column), strtoupper($direction));
        }
        $row = $query->setMaxResults(1)->executeQuery()->fetchNumeric();
        if ($row === false) {
            $this->handleMissing(
                \sprintf('No row of table "%s" matches the record.', $configuration['table']),
                1794700042
            );
        }

        return $row;
    }

    /**
     * Throws with `onMissing: fail`; with `keep` the record stays unchanged
     */
    private function handleMissing(string $description, int $code): void
    {
        if (($this->configuration['onMissing'] ?? self::ON_MISSING_KEEP) === self::ON_MISSING_FAIL) {
            throw new \UnexpectedValueException($description, $code);
        }
    }

    /**
     * @param array<mixed> $match
     */
    private static function hasColumn(array $match, string $column): bool
    {
        foreach (array_keys($match) as $key) {
            if (strcasecmp((string)$key, $column) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function isValidColumnList(mixed $columns): bool
    {
        if (!\is_array($columns) || $columns === [] || !array_is_list($columns)) {
            return false;
        }
        foreach ($columns as $column) {
            if (!Identifier::isColumn($column)) {
                return false;
            }
        }

        return !self::hasDuplicates($columns);
    }

    /**
     * Tells if names occur more than once, compared case-insensitively
     *
     * @param array<array-key> $names
     */
    private static function hasDuplicates(array $names): bool
    {
        $lowerCase = array_map(static fn (int|string $name): string => strtolower((string)$name), $names);

        return \count(array_unique($lowerCase)) !== \count($lowerCase);
    }

    private static function isValidOrderBy(mixed $orderBy): bool
    {
        if (!\is_array($orderBy)) {
            return false;
        }
        foreach ($orderBy as $column => $direction) {
            if (!Identifier::isColumn($column)
                || !\is_string($direction)
                || !\in_array(strtoupper($direction), ['ASC', 'DESC'], true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The types of the columns of the table, read once per connection and table
     *
     * @return array<string, Conditions::COLUMN_*>
     */
    private function columnTypes(string $connectionName, string $table): array
    {
        $key = $connectionName . "\0" . $table;
        if (!isset($this->columnTypes[$key])) {
            $this->columnTypes[$key] = Conditions::columnTypes($this->connectionProvider->getConnection($connectionName), $table);
            if ($this->columnTypes[$key] === []) {
                $this->logMessage(
                    'Column types unknown',
                    \sprintf(
                        'The types of the columns of table "%s" (connection "%s") cannot be read, or the table has no integer or string columns. Values are passed by the rule for columns of unknown type.',
                        $table,
                        $connectionName
                    ),
                    Message::SEVERITY_NOTICE,
                    self::NOTICE_COLUMN_TYPES_UNKNOWN
                );
            }
        }

        return $this->columnTypes[$key];
    }
}
