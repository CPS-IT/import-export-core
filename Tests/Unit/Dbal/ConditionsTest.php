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

namespace CPSIT\ImportExportCore\Tests\Unit\Dbal;

use CPSIT\ImportExportCore\Dbal\Conditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConditionsTest extends TestCase
{
    use ConnectionFactoryTrait;

    public function testReadsTypesOfIntegerAndStringColumns(): void
    {
        $connection = self::createConnection();
        $connection->executeStatement(
            'CREATE TABLE items (uid INTEGER, big BIGINT, small SMALLINT, Import_Id VARCHAR(20), title TEXT, ratio REAL, active BOOLEAN, created DATETIME)'
        );

        self::assertSame(
            [
                'uid' => Conditions::COLUMN_INTEGER,
                'big' => Conditions::COLUMN_INTEGER,
                'small' => Conditions::COLUMN_INTEGER,
                'import_id' => Conditions::COLUMN_STRING,
                'title' => Conditions::COLUMN_STRING,
            ],
            Conditions::columnTypes($connection, 'items')
        );
    }

    public function testReturnsNoColumnTypesIfTableCannotBeIntrospected(): void
    {
        $connection = self::createConnection();
        // The schema manager cannot read a column without type
        $connection->executeStatement('CREATE TABLE untyped (uid INTEGER, code)');

        self::assertSame([], Conditions::columnTypes($connection, 'untyped'));
        self::assertSame([], Conditions::columnTypes($connection, 'missing'));
    }

    /**
     * @return iterable<string, array{mixed, ?string, mixed}>
     */
    public static function columnTypeProvider(): iterable
    {
        yield 'digits for integer column' => ['42', Conditions::COLUMN_INTEGER, 42];
        yield 'leading zero for integer column' => ['042', Conditions::COLUMN_INTEGER, '042'];
        yield 'negative number for integer column' => ['-5', Conditions::COLUMN_INTEGER, '-5'];
        yield 'beyond PHP_INT_MAX for integer column' => ['99999999999999999999', Conditions::COLUMN_INTEGER, '99999999999999999999'];
        yield 'integer for integer column' => [42, Conditions::COLUMN_INTEGER, 42];
        yield 'integer for string column' => [42, Conditions::COLUMN_STRING, '42'];
        yield 'digits for string column' => ['42', Conditions::COLUMN_STRING, '42'];
        yield 'list for integer column' => [['1', '01', 2], Conditions::COLUMN_INTEGER, [1, '01', 2]];
        yield 'list for string column' => [[1, '2'], Conditions::COLUMN_STRING, ['1', '2']];
        yield 'float for string column' => [1.5, Conditions::COLUMN_STRING, 1.5];
        yield 'boolean for integer column' => [true, Conditions::COLUMN_INTEGER, true];
        yield 'null for string column' => [null, Conditions::COLUMN_STRING, null];
        yield 'digits for unknown column' => ['42', null, '42'];
        yield 'integer for unknown column' => [42, null, 42];
    }

    #[DataProvider('columnTypeProvider')]
    public function testConvertsValueToTypeOfColumn(mixed $value, ?string $columnType, mixed $expected): void
    {
        self::assertSame($expected, Conditions::forColumnType($value, $columnType));
    }
}
