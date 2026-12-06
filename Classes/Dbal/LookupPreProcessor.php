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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Looks up rows of a table for each record and copies selected columns into
 * the record, e.g. the metadata of a file. Requires the package
 * doctrine/dbal.
 *
 * Runs one query per record. The rows are found by conditions on values of
 * the record (`match`), equality conditions on constants (`values`) and a
 * structured `filter` (comparisons, NULL checks, AND/OR/NOT groups, dates
 * relative to the current time), combined with AND. There are no implicit
 * restrictions (e.g. on deleted or hidden rows); state them as conditions.
 * Without `multiple`, the first row is copied into the record; without
 * `orderBy`, the conditions should match at most one row then. With
 * `multiple`, the rows are written as a list into one field. If no row is
 * found, or a field of `match` is empty in the record, the record is kept
 * unchanged (`onMissing: keep`), the target fields are removed
 * (`onMissing: remove`) or an exception is thrown (`onMissing: fail`).
 */
#[AsComponent('processor.lookup@1')]
final class LookupPreProcessor implements PreProcessorInterface, ConfigurableInterface, LoggingInterface
{
    use ConfigurableTrait;
    use LoggingTrait;

    public const string ON_MISSING_KEEP = 'keep';
    public const string ON_MISSING_FAIL = 'fail';
    public const string ON_MISSING_REMOVE = 'remove';

    /**
     * Message ID: the types of the columns of the table cannot be read (or it
     * has no integer or string columns), so values are passed by the rule for
     * columns of unknown type. Reported once per connection and table.
     */
    public const int NOTICE_COLUMN_TYPES_UNKNOWN = 1794700043;

    /**
     * Operators of `match` entries given as map
     */
    private const array MATCH_OPERATORS = ['=', '<>', '<', '<=', '>', '>=', 'like', 'notLike', 'in', 'notIn'];

    private const array MATCH_KEYS = ['field', 'prefix', 'op', 'keepOrder'];

    private const array MULTIPLE_KEYS = ['field', 'limit'];

    /**
     * @var array<string, array<string, Conditions::COLUMN_*>> types of the columns by connection and table
     */
    private array $columnTypes = [];

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock current time, for the relative dates of `filter`; default: the system clock
     */
    public function __construct(
        private readonly ConnectionProviderInterface $connectionProvider,
        private readonly ?\Closure $clock = null,
    ) {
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
        if (!\is_array($match) || $match === [] || self::hasDuplicates(array_keys($match)) || !self::isValidMatch($match)) {
            return false;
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
        if (isset($configuration['filter']) && !Filter::isValid($configuration['filter'])) {
            return false;
        }
        if (isset($configuration['timezone']) && !self::isTimezone($configuration['timezone'])) {
            return false;
        }

        $prefix = $configuration['prefix'] ?? '';

        return \is_string($prefix)
            && self::isValidColumnList($configuration['columns'] ?? null, $prefix)
            && self::isValidOrderBy($configuration['orderBy'] ?? [])
            && self::isValidMultiple($configuration['multiple'] ?? null)
            && \in_array(
                $configuration['onMissing'] ?? self::ON_MISSING_KEEP,
                [self::ON_MISSING_KEEP, self::ON_MISSING_FAIL, self::ON_MISSING_REMOVE],
                true
            );
    }

    public function process(array $record): array
    {
        $conditions = $this->buildConditions($record);
        if ($conditions === null) {
            return $record;
        }
        $rows = $this->fetchRows(...$conditions);
        if ($rows === []) {
            return $this->handleMissing(
                $record,
                \sprintf('No row of table "%s" matches the record.', $this->configuration['table']),
                1794700042
            );
        }
        $multiple = $this->configuration['multiple'] ?? null;
        if (\is_array($multiple)) {
            $record[(string)$multiple['field']] = array_map(fn (array $row): array => $this->mapRow($row, []), $rows);

            return $record;
        }

        return $this->mapRow($rows[0], $record);
    }

    /**
     * The conditions of `match` with the values of the record and those of
     * `values`: equality and IN conditions by column, further comparisons in
     * the form of `filter`, and the column and values of the `match` entry
     * with `keepOrder`; null if a field of `match` is empty (after
     * `handleMissing()`)
     *
     * @param array<string, mixed> $record
     * @return array{array<string, mixed>, list<array<string, mixed>>, array{string, list<int|string>}|null}|null
     */
    private function buildConditions(array &$record): ?array
    {
        /** @var array<string, string|array<string, mixed>> $match */
        $match = $this->configuration['match'];
        $equal = [];
        $comparisons = [];
        $order = null;
        foreach ($match as $column => $entry) {
            $field = \is_string($entry) ? $entry : (string)$entry['field'];
            $prefix = \is_array($entry) ? (string)($entry['prefix'] ?? '') : '';
            $operator = \is_array($entry) ? (string)($entry['op'] ?? '=') : '=';
            $isList = $operator === 'in' || $operator === 'notIn';
            $value = $isList
                ? self::listValue($record[$field] ?? null, $prefix)
                : self::singleValue($record[$field] ?? null, $prefix);
            if ($value === null) {
                $record = $this->handleMissing(
                    $record,
                    \sprintf('Field "%s" of the record is empty, so no row of table "%s" can be looked up.', $field, $this->configuration['table']),
                    1794700041
                );

                return null;
            }
            if ($operator === '=' || $operator === 'in') {
                $equal[$column] = $value;
            } else {
                $comparisons[] = ['field' => $column, 'op' => $operator, 'value' => \in_array($operator, ['like', 'notLike'], true) ? (string)$value : $value];
            }
            if (\is_array($entry) && ($entry['keepOrder'] ?? false) === true && \is_array($value)) {
                $order = [$column, $value];
            }
        }
        /** @var array<string, int|float|string|bool> $values */
        $values = $this->configuration['values'] ?? [];

        return [$equal + $values, $comparisons, $order];
    }

    /**
     * The value of a field for a comparison with a single value: prefix +
     * value, a string of digits as integer as in
     * `Conditions::integerOrString()`; null if it is missing, empty or not
     * scalar
     */
    private static function singleValue(mixed $value, string $prefix): int|float|string|bool|null
    {
        if (!\is_scalar($value) || $value === '') {
            return null;
        }
        if ($prefix !== '') {
            $value = $prefix . (\is_bool($value) ? (int)$value : $value);
        }

        return \is_string($value) ? Conditions::integerOrString($value) : $value;
    }

    /**
     * The value of a field for `in` and `notIn`: the items of an array, or a
     * scalar as the only item, each as prefix + item, strings of digits as
     * integers; `null` and `''` items are left out. Null if no item is left
     * or an item is not an integer or string.
     *
     * @return non-empty-list<int|string>|null
     */
    private static function listValue(mixed $value, string $prefix): ?array
    {
        $items = [];
        foreach (\is_array($value) ? $value : [$value] as $item) {
            if ($item === null || $item === '') {
                continue;
            }
            if (!\is_int($item) && !\is_string($item)) {
                return null;
            }
            $item = $prefix . $item;
            $items[] = Conditions::integerOrString($item);
        }

        return $items === [] ? null : $items;
    }

    /**
     * @param array<string, mixed> $equal
     * @param list<array<string, mixed>> $comparisons
     * @param array{string, list<int|string>}|null $order
     * @return list<list<mixed>>
     */
    private function fetchRows(array $equal, array $comparisons, ?array $order): array
    {
        $configuration = $this->configuration;
        /** @var string $connectionName */
        $connectionName = $configuration['connection'] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        $connection = $this->connectionProvider->getConnection($connectionName);
        $table = (string)$configuration['table'];
        $columnTypes = $this->columnTypes($connectionName, $table);
        $query = Queries::builder($connection)
            ->select(...array_map(static fn (array $target): string => Identifier::quote($connection, $target[0]), $this->targets()))
            ->from(Identifier::quote($connection, $table));
        Conditions::apply($query, $connection, $equal, $columnTypes);
        $filter = $configuration['filter'] ?? null;
        if (\is_array($filter)) {
            $comparisons[] = $filter;
        }
        if ($comparisons !== []) {
            Filter::apply($query, $connection, $table, ['all' => $comparisons], $this->now(), $columnTypes);
        }
        if ($order !== null) {
            self::orderByValues($query, $connection, $order[0], Conditions::forColumnType($order[1], $columnTypes[strtolower($order[0])] ?? null));
        }
        /** @var array<string, string> $orderBy */
        $orderBy = $configuration['orderBy'] ?? [];
        foreach ($orderBy as $column => $direction) {
            $query->addOrderBy(Identifier::quote($connection, $column), strtoupper($direction));
        }
        $multiple = $configuration['multiple'] ?? null;
        $limit = \is_array($multiple) ? ($multiple['limit'] ?? null) : 1;
        if (\is_int($limit)) {
            $query->setMaxResults($limit);
        }

        return $query->executeQuery()->fetchAllNumeric();
    }

    /**
     * Sorts the rows by the position of the value of the column in `$values`:
     * `ORDER BY CASE column WHEN :v1 THEN 0 WHEN :v2 THEN 1 ... END`. As for
     * the IN list (see `Conditions::apply()`), the values are passed as
     * integers if all of them are integers, otherwise all as strings.
     *
     * @param array<mixed> $values
     */
    private static function orderByValues(QueryBuilder $query, Connection $connection, string $column, array $values): void
    {
        $integers = array_filter($values, \is_int(...)) === $values;
        $cases = [];
        foreach (array_values($values) as $position => $value) {
            $value = $integers || !\is_scalar($value) ? $value : (string)$value;
            $cases[] = 'WHEN ' . $query->createNamedParameter($value, $integers ? ParameterType::INTEGER : ParameterType::STRING) . ' THEN ' . $position;
        }
        $query->addOrderBy('CASE ' . Identifier::quote($connection, $column) . ' ' . implode(' ', $cases) . ' ELSE ' . \count($cases) . ' END');
    }

    /**
     * Writes the columns of the row into the fields of `columns`
     *
     * @param list<mixed> $row
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function mapRow(array $row, array $record): array
    {
        foreach ($this->targets() as $index => [, $field]) {
            $record[$field] = $row[$index] ?? null;
        }

        return $record;
    }

    /**
     * The column and field of each item of `columns`, in this order: prefix +
     * column name for a column given as string, `field` for a column given as
     * map. A column given as map may occur more than once.
     *
     * @return list<array{string, string}>
     */
    private function targets(): array
    {
        /** @var list<string|array{column: string, field: string}> $columns */
        $columns = $this->configuration['columns'];
        $prefix = (string)($this->configuration['prefix'] ?? '');

        return array_map(
            static fn (string|array $column): array => \is_string($column) ? [$column, $prefix . $column] : [$column['column'], $column['field']],
            $columns
        );
    }

    /**
     * With `onMissing: fail` throws, with `remove` removes the target fields
     * from the record (the fields of `columns`, or the field of `multiple`),
     * with `keep` returns the record unchanged
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function handleMissing(array $record, string $description, int $code): array
    {
        $onMissing = $this->configuration['onMissing'] ?? self::ON_MISSING_KEEP;
        if ($onMissing === self::ON_MISSING_FAIL) {
            throw new \UnexpectedValueException($description, $code);
        }
        if ($onMissing === self::ON_MISSING_REMOVE) {
            $multiple = $this->configuration['multiple'] ?? null;
            $fields = \is_array($multiple) ? [(string)$multiple['field']] : array_column($this->targets(), 1);
            foreach ($fields as $field) {
                unset($record[$field]);
            }
        }

        return $record;
    }

    /**
     * The current time, in the time zone `timezone`
     */
    private function now(): \DateTimeImmutable
    {
        $timezone = $this->configuration['timezone'] ?? null;
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();

        return $now->setTimezone(new \DateTimeZone(\is_string($timezone) ? $timezone : date_default_timezone_get()));
    }

    /**
     * @param array<mixed> $match
     */
    private static function isValidMatch(array $match): bool
    {
        $keepOrder = 0;
        foreach ($match as $column => $entry) {
            if (!Identifier::isColumn($column)) {
                return false;
            }
            if (\is_string($entry)) {
                if ($entry === '') {
                    return false;
                }
                continue;
            }
            if (!\is_array($entry)
                || array_diff(array_keys($entry), self::MATCH_KEYS) !== []
                || !\is_string($entry['field'] ?? null)
                || $entry['field'] === ''
                || !\is_string($entry['prefix'] ?? '')
                || !\in_array($entry['op'] ?? '=', self::MATCH_OPERATORS, true)
                || !\is_bool($entry['keepOrder'] ?? false)
            ) {
                return false;
            }
            if (($entry['keepOrder'] ?? false) === true) {
                if (($entry['op'] ?? '=') !== 'in') {
                    return false;
                }
                ++$keepOrder;
            }
        }

        return $keepOrder <= 1;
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

    /**
     * A non-empty list of column names or maps `{column, field}`; no column
     * name twice (in any letter case), while a column given as map may occur
     * more than once; no field twice (prefix + column name for a column name)
     */
    private static function isValidColumnList(mixed $columns, string $prefix): bool
    {
        if (!\is_array($columns) || $columns === [] || !array_is_list($columns)) {
            return false;
        }
        $names = [];
        $fields = [];
        foreach ($columns as $column) {
            if (\is_array($column)) {
                $keys = array_keys($column);
                sort($keys);
                if ($keys !== ['column', 'field'] || !\is_string($column['field']) || $column['field'] === '') {
                    return false;
                }
                $fields[] = $column['field'];
                if (!Identifier::isColumn($column['column'])) {
                    return false;
                }
                continue;
            }
            if (!Identifier::isColumn($column)) {
                return false;
            }
            $fields[] = $prefix . $column;
            $names[] = $column;
        }

        return !self::hasDuplicates($names) && \count(array_unique($fields)) === \count($fields);
    }

    private static function isValidMultiple(mixed $multiple): bool
    {
        if ($multiple === null) {
            return true;
        }
        if (!\is_array($multiple) || array_diff(array_keys($multiple), self::MULTIPLE_KEYS) !== []) {
            return false;
        }

        return \is_string($multiple['field'] ?? null)
            && $multiple['field'] !== ''
            && (!\array_key_exists('limit', $multiple) || (\is_int($multiple['limit']) && $multiple['limit'] >= 1));
    }

    private static function isTimezone(mixed $timezone): bool
    {
        return \is_string($timezone) && \in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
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
