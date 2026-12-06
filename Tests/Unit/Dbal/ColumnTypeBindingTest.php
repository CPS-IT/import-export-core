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
use CPSIT\ImportExportCore\Dbal\RelationListPreProcessor;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Tests\Unit\Dbal\Fixtures\RecordingConnection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;

/**
 * The processors bind each condition value with the type of its column.
 * SQLite converts values by type affinity, so the parameter types are
 * checked on the executed query.
 */
final class ColumnTypeBindingTest extends TestCase
{
    private RecordingConnection $connection;

    private ConnectionRegistry $connections;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => RecordingConnection::class]);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        $this->connection = $connection;
        $connection->executeStatement('CREATE TABLE items (import_id VARCHAR(20), uid INTEGER, title TEXT)');
        // The schema manager cannot read a column without type, so the types of this table are unknown
        $connection->executeStatement('CREATE TABLE untyped_items (import_id, title TEXT)');
        $connection->insert('untyped_items', ['import_id' => '42', 'title' => 'string 42'], [ParameterType::STRING, ParameterType::STRING]);
        $connection->insert('untyped_items', ['import_id' => 42, 'title' => 'integer 42'], [ParameterType::INTEGER, ParameterType::STRING]);
        $connection->executeStatement('CREATE TABLE item_mm (uid_local VARCHAR(20), uid_foreign INTEGER, code VARCHAR(20), sorting INTEGER)');
        $connection->executeStatement('CREATE TABLE int_mm (uid_local INTEGER, uid_foreign INTEGER, sorting INTEGER)');
        foreach ([['42', 1, 'string 42'], ['042', 2, 'string 042']] as [$importId, $uid, $title]) {
            $connection->insert('items', ['import_id' => $importId, 'uid' => $uid, 'title' => $title]);
            $connection->insert('item_mm', ['uid_local' => $importId, 'uid_foreign' => $uid, 'code' => (string)$uid, 'sorting' => $uid]);
            $connection->insert('int_mm', ['uid_local' => 42, 'uid_foreign' => $uid, 'sorting' => $uid]);
        }
        $this->connections = new ConnectionRegistry(['legacy' => $connection]);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createLookup(array $configuration): LookupPreProcessor
    {
        $subject = new LookupPreProcessor($this->connections);
        $subject->setConfiguration($configuration + ['connection' => 'legacy', 'table' => 'items', 'columns' => ['title']]);

        return $subject;
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createRelationList(array $configuration = []): RelationListPreProcessor
    {
        $subject = new RelationListPreProcessor($this->connections);
        $subject->setConfiguration($configuration + ['connection' => 'legacy', 'table' => 'item_mm', 'targetField' => 'related']);

        return $subject;
    }

    /**
     * @return iterable<string, array{0: string, 1: int|string, 2: int|string, 3: ParameterType, 4: string, 5?: string}>
     */
    public static function lookupProvider(): iterable
    {
        yield 'digits in string column' => ['import_id', '42', '42', ParameterType::STRING, 'string 42'];
        yield 'leading zero in string column' => ['import_id', '042', '042', ParameterType::STRING, 'string 042'];
        yield 'integer in string column' => ['import_id', 42, '42', ParameterType::STRING, 'string 42'];
        yield 'digits in integer column' => ['uid', '2', 2, ParameterType::INTEGER, 'string 042'];
        // The database converts the value, as it does for any string compared with an integer column
        yield 'leading zero in integer column' => ['uid', '01', '01', ParameterType::STRING, 'string 42'];
        yield 'table with unknown types' => ['import_id', '42', 42, ParameterType::INTEGER, 'integer 42', 'untyped_items'];
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    #[DataProvider('lookupProvider')]
    public function testLookupBindsValueWithTypeOfColumn(string $column, int|string $value, int|string $parameter, ParameterType $type, string $title, string $table = 'items'): void
    {
        $record = $this->createLookup(['table' => $table, 'match' => [$column => 'value']])->process(['value' => $value]);

        self::assertSame(['value' => $value, 'title' => $title], $record);
        self::assertSame([$parameter], $this->connection->lastParameters);
        self::assertSame([$type], $this->connection->lastTypes);
    }

    public function testLookupBindsConstantWithTypeOfColumn(): void
    {
        $record = $this->createLookup(['match' => ['uid' => 'uid'], 'values' => ['import_id' => 42]])->process(['uid' => '1']);

        self::assertSame(['uid' => '1', 'title' => 'string 42'], $record);
        self::assertSame([1, '42'], $this->connection->lastParameters);
        self::assertSame([ParameterType::INTEGER, ParameterType::STRING], $this->connection->lastTypes);
    }

    public function testLookupReadsColumnTypesOnce(): void
    {
        $subject = $this->createLookup(['match' => ['import_id' => 'value']]);
        $subject->process(['value' => '42']);
        $subject->process(['value' => '042']);

        self::assertSame(1, $this->connection->schemaManagers);
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    public function testLookupReportsUnknownColumnTypesOncePerTable(): void
    {
        $subject = $this->createLookup(['table' => 'untyped_items', 'match' => ['import_id' => 'value']]);
        $subject->process(['value' => '42']);
        $subject->process(['value' => '43']);

        $messages = $subject->getMessages();
        self::assertCount(1, $messages);
        self::assertSame(LookupPreProcessor::NOTICE_COLUMN_TYPES_UNKNOWN, $messages[0]->getId());
        self::assertSame(Message::SEVERITY_NOTICE, $messages[0]->getSeverity());
        self::assertStringContainsString('"untyped_items"', $messages[0]->getMessage());
    }

    public function testLookupBindsComparisonOfMatchWithTypeOfColumn(): void
    {
        $record = $this->createLookup(['match' => ['import_id' => ['field' => 'value', 'op' => '<>']]])->process(['value' => 42]);

        self::assertSame(['value' => 42, 'title' => 'string 042'], $record);
        self::assertSame(['42'], $this->connection->lastParameters);
        self::assertSame([ParameterType::STRING], $this->connection->lastTypes);
    }

    public function testLookupBindsPrefixedListWithTypeOfColumn(): void
    {
        $subject = $this->createLookup([
            'match' => ['uid' => ['field' => 'values', 'prefix' => '', 'op' => 'in', 'keepOrder' => true]],
            'multiple' => ['field' => 'rows'],
        ]);

        self::assertSame(['values' => ['2', '1'], 'rows' => [['title' => 'string 042'], ['title' => 'string 42']]], $subject->process(['values' => ['2', '1']]));
        self::assertSame([[2, 1], 2, 1], $this->connection->lastParameters);
        self::assertSame([ArrayParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER], $this->connection->lastTypes);
    }

    public function testLookupBindsFilterWithTypeOfColumn(): void
    {
        $record = $this->createLookup([
            'match' => ['uid' => 'uid'],
            'filter' => ['any' => [['field' => 'import_id', 'op' => '=', 'value' => 42], ['field' => 'import_id', 'op' => 'in', 'value' => [7, '8']]]],
        ])->process(['uid' => '1']);

        self::assertSame(['uid' => '1', 'title' => 'string 42'], $record);
        self::assertSame([1, '42', ['7', '8']], $this->connection->lastParameters);
        self::assertSame([ParameterType::INTEGER, ParameterType::STRING, ArrayParameterType::STRING], $this->connection->lastTypes);
    }

    public function testLookupBindsKeepOrderWithPrefixDuplicatesAndFilter(): void
    {
        $subject = $this->createLookup([
            'match' => ['import_id' => ['field' => 'ids', 'prefix' => '0', 'op' => 'in', 'keepOrder' => true]],
            'filter' => ['field' => 'uid', 'op' => '>=', 'value' => '2'],
        ]);

        self::assertSame(['ids' => ['42', 42], 'title' => 'string 042'], $subject->process(['ids' => ['42', 42]]));
        self::assertSame([['042', '042'], 2, '042', '042'], $this->connection->lastParameters);
        self::assertSame([ArrayParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING], $this->connection->lastTypes);
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    public function testLookupBindsMixedKeepOrderValuesAsStringsForUnknownColumnTypes(): void
    {
        $subject = $this->createLookup([
            'table' => 'untyped_items',
            'match' => ['import_id' => ['field' => 'ids', 'op' => 'in', 'keepOrder' => true]],
        ]);

        self::assertSame(['ids' => ['x7', '42'], 'title' => 'string 42'], $subject->process(['ids' => ['x7', '42']]));
        // The list is bound as ArrayParameterType::STRING, so the driver passes 42 as string
        self::assertSame([['x7', 42], 'x7', '42'], $this->connection->lastParameters);
        self::assertSame([ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING], $this->connection->lastTypes);
    }

    public function testLookupPassesLikePatternsWithoutConversion(): void
    {
        $subject = $this->createLookup([
            'match' => ['uid' => ['field' => 'value', 'op' => 'like']],
            'filter' => ['field' => 'uid', 'op' => 'notLike', 'value' => '2'],
        ]);

        self::assertSame(['value' => 1, 'title' => 'string 42'], $subject->process(['value' => 1]));
        self::assertSame(['1', '2'], $this->connection->lastParameters);
        self::assertSame([ParameterType::STRING, ParameterType::STRING], $this->connection->lastTypes);
    }

    public function testLookupDoesNotReportKnownColumnTypes(): void
    {
        $subject = $this->createLookup(['match' => ['import_id' => 'value']]);
        $subject->process(['value' => '42']);

        self::assertSame([], $subject->getMessages());
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    public function testRelationListReportsUnknownColumnTypesOncePerTable(): void
    {
        $this->connection->executeStatement('CREATE TABLE untyped_mm (uid_local, uid_foreign INTEGER, sorting INTEGER)');
        $subject = $this->createRelationList(['table' => 'untyped_mm']);
        $subject->process(['uid' => '42']);
        $subject->process(['uid' => '43']);

        $messages = $subject->getMessages();
        self::assertCount(1, $messages);
        self::assertSame(RelationListPreProcessor::NOTICE_COLUMN_TYPES_UNKNOWN, $messages[0]->getId());
        self::assertSame([], $this->createRelationList()->getMessages());
    }

    public function testRelationListBindsIdAsStringForStringColumn(): void
    {
        self::assertSame(['uid' => '42', 'related' => ['1']], $this->createRelationList()->process(['uid' => '42']));
        self::assertSame(['42'], $this->connection->lastParameters);
        self::assertSame([ParameterType::STRING], $this->connection->lastTypes);
    }

    public function testRelationListBindsIdAsIntegerForIntegerColumn(): void
    {
        self::assertSame(['uid' => '42', 'related' => ['1', '2']], $this->createRelationList(['table' => 'int_mm'])->process(['uid' => '42']));
        self::assertSame([42], $this->connection->lastParameters);
        self::assertSame([ParameterType::INTEGER], $this->connection->lastTypes);
    }

    public function testRelationListBindsConditionsWithTypeOfColumn(): void
    {
        $subject = $this->createRelationList(['where' => ['code' => [2, 3], 'sorting' => '2']]);

        self::assertSame(['uid' => 42, 'related' => []], $subject->process(['uid' => 42]));
        self::assertSame(['uid' => '042', 'related' => ['2']], $subject->process(['uid' => '042']));
        self::assertSame(['042', ['2', '3'], 2], $this->connection->lastParameters);
        self::assertSame([ParameterType::STRING, ArrayParameterType::STRING, ParameterType::INTEGER], $this->connection->lastTypes);
        self::assertSame(1, $this->connection->schemaManagers);
    }
}
