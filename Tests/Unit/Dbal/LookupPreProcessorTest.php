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

use CPSIT\ImportExportCore\Dbal\ConnectionRegistry;
use CPSIT\ImportExportCore\Dbal\LookupPreProcessor;
use CPSIT\ImportExportCore\Dbal\Queries;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\ArraySource;
use CPSIT\ImportExportCore\Tests\Unit\Service\Fixtures\InMemoryTarget;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;

class LookupPreProcessorTest extends TestCase
{
    use ConnectionFactoryTrait;

    private ConnectionRegistry $connections;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::createConnection();
        $this->connection = $connection;
        // "order" and "group" are reserved words and need quoting
        $connection->executeStatement(
            'CREATE TABLE file_metadata (uid INTEGER, file INTEGER, sys_language_uid INTEGER, title TEXT, alternative TEXT, "order" INTEGER, "group" TEXT)'
        );
        foreach ([
            [1, 10, 0, 'Title', 'Alternative', 1, 'a'],
            [2, 10, 1, 'Titel', 'Alternative DE', 2, 'b'],
            [3, 11, 0, 'Old', null, 1, 'c'],
            [4, 11, 0, 'New', 'Newer', 2, 'd'],
        ] as [$uid, $file, $language, $title, $alternative, $order, $group]) {
            Queries::insert($connection, 'file_metadata', [
                'uid' => $uid,
                'file' => $file,
                'sys_language_uid' => $language,
                'title' => $title,
                'alternative' => $alternative,
                'order' => $order,
                'group' => $group,
            ]);
        }
        $connection->executeStatement('CREATE TABLE codes (code VARCHAR(10), big BIGINT, ratio REAL, active BOOLEAN, title TEXT)');
        foreach ([['007', 1, 0.5, true, 'zeros'], ['7', \PHP_INT_MAX, 1.5, false, 'seven']] as [$code, $big, $ratio, $active, $title]) {
            Queries::insert($connection, 'codes', ['code' => $code, 'big' => $big, 'ratio' => $ratio, 'active' => $active, 'title' => $title]);
        }
        $this->connections = new ConnectionRegistry(['legacy' => $connection]);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createSubject(array $configuration = []): LookupPreProcessor
    {
        $subject = new LookupPreProcessor($this->connections);
        $subject->setConfiguration($configuration + [
            'connection' => 'legacy',
            'table' => 'file_metadata',
            'match' => ['file' => 'uid'],
            'values' => ['sys_language_uid' => 0],
            'columns' => ['title', 'alternative'],
        ]);

        return $subject;
    }

    public function testCopiesColumnsOfTheMatchingRow(): void
    {
        self::assertSame(
            ['uid' => 10, 'name' => 'a.jpg', 'title' => 'Title', 'alternative' => 'Alternative'],
            $this->createSubject()->process(['uid' => 10, 'name' => 'a.jpg'])
        );
    }

    public function testAppliesConstantConditions(): void
    {
        $subject = $this->createSubject(['values' => ['sys_language_uid' => 1]]);

        self::assertSame(['uid' => '10', 'title' => 'Titel', 'alternative' => 'Alternative DE'], $subject->process(['uid' => '10']));
    }

    public function testCombinesSeveralMatchFields(): void
    {
        $subject = $this->createSubject(['match' => ['file' => 'uid', 'sys_language_uid' => 'language'], 'values' => []]);

        self::assertSame(
            ['uid' => 10, 'language' => 1, 'title' => 'Titel', 'alternative' => 'Alternative DE'],
            $subject->process(['uid' => 10, 'language' => 1])
        );
        self::assertSame(
            ['uid' => 10, 'language' => '0', 'title' => 'Title', 'alternative' => 'Alternative'],
            $subject->process(['uid' => 10, 'language' => '0'])
        );
    }

    public function testMatchesIntegerZero(): void
    {
        $subject = $this->createSubject(['match' => ['file' => 'uid', 'sys_language_uid' => 'language'], 'values' => []]);

        self::assertSame(
            ['uid' => 10, 'language' => 0, 'title' => 'Title', 'alternative' => 'Alternative'],
            $subject->process(['uid' => 10, 'language' => 0])
        );
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function matchValueProvider(): iterable
    {
        yield 'string with leading zeros' => ['code', '007', 'zeros'];
        yield 'string without leading zeros' => ['code', '7', 'seven'];
        yield 'float' => ['ratio', 1.5, 'seven'];
        yield 'false' => ['active', false, 'seven'];
        yield 'true' => ['active', true, 'zeros'];
    }

    #[DataProvider('matchValueProvider')]
    public function testMatchesValueOfType(string $column, mixed $value, string $title): void
    {
        $subject = $this->createSubject(['table' => 'codes', 'match' => [$column => 'value'], 'values' => [], 'columns' => ['title']]);

        self::assertSame(['value' => $value, 'title' => $title], $subject->process(['value' => $value]));
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    public function testMatchesNegativeIntegerStringAsString(): void
    {
        // A column without type affinity compares a string and an integer as different values
        $this->connection->executeStatement('CREATE TABLE signed (code, title TEXT)');
        $this->connection->insert('signed', ['code' => '-5', 'title' => 'string'], [ParameterType::STRING, ParameterType::STRING]);
        $this->connection->insert('signed', ['code' => -5, 'title' => 'integer'], [ParameterType::INTEGER, ParameterType::STRING]);
        $subject = $this->createSubject(['table' => 'signed', 'match' => ['code' => 'value'], 'values' => [], 'columns' => ['title']]);

        self::assertSame(['value' => '-5', 'title' => 'string'], $subject->process(['value' => '-5']));
    }

    public function testDoesNotMatchIntegerOutOfRange(): void
    {
        $subject = $this->createSubject(['table' => 'codes', 'match' => ['big' => 'value'], 'values' => [], 'columns' => ['title']]);

        self::assertSame(['value' => '99999999999999999999'], $subject->process(['value' => '99999999999999999999']));
    }

    public function testAppliesBooleanInValues(): void
    {
        $subject = $this->createSubject(['table' => 'codes', 'match' => ['code' => 'value'], 'values' => ['active' => false], 'columns' => ['title']]);

        self::assertSame(['value' => '7', 'title' => 'seven'], $subject->process(['value' => '7']));
        self::assertSame(['value' => '007'], $subject->process(['value' => '007']));
    }

    public function testUsesDefaultConnection(): void
    {
        $subject = new LookupPreProcessor(new ConnectionRegistry(['default' => $this->connection]));
        $subject->setConfiguration(['table' => 'file_metadata', 'match' => ['file' => 'uid'], 'columns' => ['title'], 'orderBy' => ['uid' => 'asc']]);

        self::assertSame(['uid' => 10, 'title' => 'Title'], $subject->process(['uid' => 10]));
    }

    public function testIsSkippedForRecordsMatchingDisable(): void
    {
        $subject = $this->createSubject(['columns' => ['title'], 'disable' => ['expression' => "record['uid'] == 11"]]);
        $task = new TransferTask();
        $task->setIdentifier('files');
        $task->setSource(new ArraySource([['uid' => 10], ['uid' => 11]]));
        $task->setTarget(new InMemoryTarget());
        $task->setPreProcessors([$subject]);

        $result = (new DataTransferProcessor())->process($task);

        self::assertSame([['uid' => 10, 'title' => 'Title'], ['uid' => 11]], $result->toArray());
    }

    public function testWritesColumnsWithPrefixAndReplacesExistingValues(): void
    {
        $subject = $this->createSubject(['prefix' => 'metadata_']);

        self::assertSame(
            ['uid' => 10, 'title' => 'File', 'metadata_title' => 'Title', 'metadata_alternative' => 'Alternative'],
            $subject->process(['uid' => 10, 'title' => 'File', 'metadata_title' => 'x'])
        );
    }

    public function testUsesFirstRowInOrder(): void
    {
        self::assertSame(
            ['uid' => 11, 'title' => 'New', 'alternative' => 'Newer'],
            $this->createSubject(['orderBy' => ['uid' => 'desc']])->process(['uid' => 11])
        );
        self::assertSame(
            ['uid' => 11, 'title' => 'Old', 'alternative' => null],
            $this->createSubject(['orderBy' => ['title' => 'DESC', 'uid' => 'asc']])->process(['uid' => 11])
        );
    }

    public function testQuotesTableAndColumnNames(): void
    {
        $subject = $this->createSubject([
            'match' => ['order' => 'position'],
            'values' => ['group' => 'b'],
            'columns' => ['group', 'title'],
            'orderBy' => ['order' => 'asc'],
        ]);

        self::assertSame(['position' => 2, 'group' => 'b', 'title' => 'Titel'], $subject->process(['position' => 2]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function recordWithoutMatchProvider(): iterable
    {
        yield 'no row' => [['uid' => 99]];
        yield 'missing field' => [['name' => 'a.jpg']];
        yield 'null' => [['uid' => null]];
        yield 'empty string' => [['uid' => '']];
        yield 'not scalar' => [['uid' => [10]]];
    }

    /**
     * @param array<string, mixed> $record
     */
    #[DataProvider('recordWithoutMatchProvider')]
    public function testKeepsRecordWithoutMatchingRow(array $record): void
    {
        self::assertSame($record, $this->createSubject()->process($record));
    }

    public function testFailsIfNoRowMatches(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794700042);

        $this->createSubject(['onMissing' => 'fail'])->process(['uid' => 99]);
    }

    public function testFailsIfMatchFieldIsEmpty(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794700041);

        $this->createSubject(['onMissing' => 'fail'])->process(['uid' => '']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        $valid = ['table' => 'file_metadata', 'match' => ['file' => 'uid'], 'columns' => ['title']];

        yield 'missing table' => [['table' => null] + $valid];
        yield 'invalid table' => [['table' => 'a;b'] + $valid];
        yield 'empty connection' => [['connection' => ''] + $valid];
        yield 'missing match' => [['match' => null] + $valid];
        yield 'empty match' => [['match' => []] + $valid];
        yield 'match as list' => [['match' => ['uid']] + $valid];
        yield 'column twice in match' => [['match' => ['file' => 'uid', 'FILE' => 'id']] + $valid];
        yield 'invalid column in match' => [['match' => ['a b' => 'uid']] + $valid];
        yield 'empty field in match' => [['match' => ['file' => '']] + $valid];
        yield 'values not a map' => [['values' => 'a'] + $valid];
        yield 'invalid column in values' => [['values' => ['a b' => 1]] + $valid];
        yield 'null in values' => [['values' => ['deleted' => null]] + $valid];
        yield 'list in values' => [['values' => ['deleted' => [0, 1]]] + $valid];
        yield 'column in match and values' => [['values' => ['FILE' => 1]] + $valid];
        yield 'missing columns' => [['columns' => null] + $valid];
        yield 'empty columns' => [['columns' => []] + $valid];
        yield 'columns as map' => [['columns' => ['a' => 'title']] + $valid];
        yield 'invalid column' => [['columns' => ['title', 'x;']] + $valid];
        yield 'duplicate column' => [['columns' => ['title', 'title']] + $valid];
        yield 'duplicate column in other letter case' => [['columns' => ['title', 'Title']] + $valid];
        yield 'prefix not a string' => [['prefix' => 1] + $valid];
        yield 'invalid order column' => [['orderBy' => ['a b' => 'asc']] + $valid];
        yield 'invalid order direction' => [['orderBy' => ['uid' => 'up']] + $valid];
        yield 'unknown onMissing' => [['onMissing' => 'empty'] + $valid];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidConfigurationProvider')]
    public function testRejectsInvalidConfiguration(array $configuration): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new LookupPreProcessor($this->connections))->setConfiguration($configuration);
    }
}
