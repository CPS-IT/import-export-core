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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BlobType;
use Doctrine\DBAL\Types\EnumType;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;

/**
 * Builds equality conditions from a map of column names to values:
 *
 * * scalar: `column = value`
 * * null: `column IS NULL`
 * * non-empty list of integers or strings: `column IN (...)`
 *
 * All values are passed as parameters. With the types of the columns (see
 * `columnTypes()`), values are converted to the type of their column first
 * (see `forColumnType()`).
 *
 * @internal
 */
final class Conditions
{
    public const string COLUMN_INTEGER = 'integer';
    public const string COLUMN_STRING = 'string';

    /**
     * @param array<mixed> $conditions
     */
    public static function isValid(array $conditions): bool
    {
        foreach ($conditions as $column => $value) {
            if (!Identifier::isColumn($column) || !self::isValidValue($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds the conditions to the query, combined with AND.
     *
     * @param array<string, mixed> $conditions as validated by `isValid()`
     * @param array<string, self::COLUMN_*> $columnTypes by lower-case column name, as returned by `columnTypes()`
     */
    public static function apply(QueryBuilder $query, Connection $connection, array $conditions, array $columnTypes = []): void
    {
        foreach ($conditions as $column => $value) {
            $value = self::forColumnType($value, $columnTypes[strtolower($column)] ?? null);
            $quoted = Identifier::quote($connection, $column);
            if ($value === null) {
                $query->andWhere($query->expr()->isNull($quoted));
                continue;
            }
            if (\is_array($value)) {
                $type = array_filter($value, \is_int(...)) === $value
                    ? ArrayParameterType::INTEGER
                    : ArrayParameterType::STRING;
                $query->andWhere($query->expr()->in($quoted, $query->createNamedParameter($value, $type)));
                continue;
            }
            $query->andWhere($query->expr()->eq($quoted, $query->createNamedParameter($value, self::type($value))));
        }
    }

    /**
     * The value as integer if it consists of digits without leading zeros and
     * is within the integer range, otherwise the value unchanged, e.g. `'42'`
     * becomes `42`, while `'007'`, `'-5'` and `'99999999999999999999'` stay strings
     */
    public static function integerOrString(string $value): int|string
    {
        return ctype_digit($value) && (string)(int)$value === $value ? (int)$value : $value;
    }

    /**
     * The types of the columns of a table by lower-case column name:
     * `integer` for integer columns; `string` for string, text, enum, binary
     * and blob columns. Other columns are left out. Empty if the columns
     * cannot be read, e.g. for a missing table, missing privileges or a column
     * the schema manager cannot read.
     *
     * @return array<string, self::COLUMN_*>
     */
    public static function columnTypes(Connection $connection, string $table): array
    {
        // A warning or notice of the schema manager, e.g. for a column it cannot
        // read, means the columns cannot be read. Deprecations and suppressed
        // errors are passed on to the previous handler.
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
            if (($severity & (\E_DEPRECATED | \E_USER_DEPRECATED)) !== 0 || (error_reporting() & $severity) === 0) {
                return \is_callable($previous) && $previous($severity, $message, $file, $line) !== false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            // One query for the columns only; introspectTableColumns*() requires doctrine/dbal 4.4
            $columns = $connection->createSchemaManager()->listTableColumns($table);
        } catch (\Throwable) {
            return [];
        } finally {
            restore_error_handler();
        }
        $types = [];
        foreach ($columns as $column) {
            $type = $column->getType();
            $name = strtolower($column->getObjectName()->getIdentifier()->getValue());
            if ($type instanceof PhpIntegerMappingType) {
                $types[$name] = self::COLUMN_INTEGER;
            } elseif ($type instanceof StringType
                || $type instanceof TextType
                || $type instanceof EnumType
                || $type instanceof BinaryType
                || $type instanceof BlobType
            ) {
                $types[$name] = self::COLUMN_STRING;
            }
        }

        return $types;
    }

    /**
     * The value converted to the type of its column: for an integer column, a
     * string becomes an integer as in `integerOrString()`, other strings (e.g.
     * `'042'`) stay strings; for a string column, an integer becomes a string.
     * Lists are converted item by item. Other values, and values of other or
     * unknown columns (`null`), stay unchanged.
     *
     * @param self::COLUMN_*|null $columnType
     */
    public static function forColumnType(mixed $value, ?string $columnType): mixed
    {
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::forColumnType($item, $columnType), $value);
        }

        return match (true) {
            $columnType === self::COLUMN_INTEGER && \is_string($value) => self::integerOrString($value),
            $columnType === self::COLUMN_STRING && \is_int($value) => (string)$value,
            default => $value,
        };
    }

    public static function type(mixed $value): ParameterType
    {
        return match (true) {
            $value === null => ParameterType::NULL,
            \is_int($value) => ParameterType::INTEGER,
            \is_bool($value) => ParameterType::BOOLEAN,
            default => ParameterType::STRING,
        };
    }

    private static function isValidValue(mixed $value): bool
    {
        if ($value === null || \is_scalar($value)) {
            return true;
        }
        if (!\is_array($value) || $value === [] || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!\is_int($item) && !\is_string($item)) {
                return false;
            }
        }

        return true;
    }
}
