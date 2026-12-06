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
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;
use CPSIT\ImportExportCore\Domain\Model\ResultInterface;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Messaging\Message;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DataTargetDBALTest extends TestCase
{
    use ConnectionFactoryTrait;

    private Connection $connection;

    private DataTargetDBAL $subject;

    protected function setUp(): void
    {
        $this->connection = self::createConnection();
        $this->connection->executeStatement(
            'CREATE TABLE pages (uid INTEGER PRIMARY KEY AUTOINCREMENT, import_source TEXT, import_id TEXT, title TEXT, hidden INTEGER)'
        );
        $this->connection->executeStatement('CREATE TABLE pages_mm (uid_local INTEGER, uid_foreign INTEGER)');
        $this->subject = new DataTargetDBAL(new ConnectionRegistry(['default' => $this->connection]));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function configurationProvider(): array
    {
        return [
            'table only' => [['table' => 'pages'], true],
            'all options' => [['table' => 'main.pages', 'connection' => 'target', 'key' => ['import_source', 'import_id'], 'idField' => 'uid'], true],
            'no id field' => [['table' => 'pages_mm', 'idField' => ''], true],
            'missing table' => [[], false],
            'invalid table' => [['table' => 'pages p'], false],
            'connection not a string' => [['table' => 'pages', 'connection' => 1], false],
            'invalid id field' => [['table' => 'pages', 'idField' => 'u-id'], false],
            'key not a list' => [['table' => 'pages', 'key' => 'import_id'], false],
            'invalid key field' => [['table' => 'pages', 'key' => ['import id']], false],
            'mode upsert' => [['table' => 'pages', 'mode' => 'upsert'], true],
            'mode update-only' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid'], true],
            'mode update-only with default id field' => [['table' => 'pages', 'mode' => 'update-only'], true],
            'target id field' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'targetIdField' => 'target_uid'], true],
            'unknown mode' => [['table' => 'pages', 'mode' => 'insert'], false],
            'mode not a string' => [['table' => 'pages', 'mode' => 1], false],
            'target id field in mode upsert' => [['table' => 'pages', 'targetIdField' => 'target_uid'], false],
            'mode update-only without id field' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => ''], false],
            'empty target id field' => [['table' => 'pages', 'mode' => 'update-only', 'targetIdField' => ''], false],
            'target id field not a string' => [['table' => 'pages', 'mode' => 'update-only', 'targetIdField' => 1], false],
            'mode update-only with key id field' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'key' => ['uid']], true],
            'mode update-only with other key' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'key' => ['import_source', 'import_id']], false],
            'mode update-only with key including id field' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'key' => ['uid', 'import_id']], false],
            'target id field with key' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'targetIdField' => 'target_uid', 'key' => ['uid']], false],
            'target id field equal to id field' => [['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'targetIdField' => 'uid'], false],
        ];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('configurationProvider')]
    public function testValidatesConfiguration(array $configuration, bool $expected): void
    {
        self::assertSame($expected, $this->subject->isConfigurationValid($configuration));
    }

    public function testInsertsRecordsAndReportsGeneratedIds(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $home = ['title' => 'Home', 'hidden' => false];
        $news = ['title' => 'News', 'hidden' => true];

        self::assertTrue($this->subject->persist($home));
        self::assertTrue($this->subject->persist($news));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId($home, 0));
        self::assertSame('2', $this->subject->getTargetId($news, 1));
        self::assertSame(
            [['uid' => 1, 'title' => 'Home', 'hidden' => 0], ['uid' => 2, 'title' => 'News', 'hidden' => 1]],
            $this->connection->fetchAllAssociative('SELECT uid, title, hidden FROM pages ORDER BY uid')
        );
    }

    public function testReportsIdGivenInRecord(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $record = ['uid' => 10, 'title' => 'Home'];

        $this->subject->persist($record);

        self::assertSame('10', $this->subject->getTargetId($record, 0));
    }

    public function testUpdatesExistingRowByKey(): void
    {
        $this->connection->insert('pages', ['import_source' => 'legacy', 'import_id' => '7', 'title' => 'Old']);
        $this->connection->insert('pages', ['import_source' => 'other', 'import_id' => '7', 'title' => 'Other']);
        $this->subject->setConfiguration(['table' => 'pages', 'key' => ['import_source', 'import_id'], 'idField' => 'uid']);
        $updated = ['import_source' => 'legacy', 'import_id' => '7', 'title' => 'New'];
        $inserted = ['import_source' => 'legacy', 'import_id' => '8', 'title' => 'Added'];

        self::assertTrue($this->subject->persist($updated));
        self::assertTrue($this->subject->persist($inserted));
        $this->subject->persistAll();

        self::assertSame('1', $this->subject->getTargetId($updated, 0));
        self::assertSame('3', $this->subject->getTargetId($inserted, 1));
        self::assertSame(
            ['New', 'Other', 'Added'],
            $this->connection->fetchFirstColumn('SELECT title FROM pages ORDER BY uid')
        );
    }

    public function testInsertsRecordsWithoutKeyFields(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'pages', 'key' => ['uid'], 'idField' => 'uid']);
        $updated = ['uid' => '1', 'title' => 'Start'];
        $inserted = ['title' => 'News'];

        self::assertTrue($this->subject->persist($updated));
        self::assertTrue($this->subject->persist($inserted));
        $this->subject->persistAll();

        self::assertSame('1', $this->subject->getTargetId($updated, 0));
        self::assertSame('2', $this->subject->getTargetId($inserted, 1));
        self::assertSame(['Start', 'News'], $this->connection->fetchFirstColumn('SELECT title FROM pages ORDER BY uid'));
    }

    public function testMatchesNullKeyValues(): void
    {
        $this->connection->insert('pages', ['import_source' => null, 'import_id' => '7', 'title' => 'Old']);
        $this->subject->setConfiguration(['table' => 'pages', 'key' => ['import_source', 'import_id']]);

        self::assertTrue($this->subject->persist(['import_source' => null, 'import_id' => '7', 'title' => 'New']));
        self::assertSame(['New'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testUpdatesByKeyWithoutIdField(): void
    {
        $this->connection->insert('pages_mm', ['uid_local' => 1, 'uid_foreign' => 2]);
        $this->subject->setConfiguration(['table' => 'pages_mm', 'key' => ['uid_local'], 'idField' => '']);
        $record = ['uid_local' => 1, 'uid_foreign' => 3];

        self::assertTrue($this->subject->persist($record));
        self::assertTrue($this->subject->persist(['uid_local' => 2, 'uid_foreign' => 3]));
        $this->subject->persistAll();

        self::assertSame(
            [['uid_local' => 1, 'uid_foreign' => 3], ['uid_local' => 2, 'uid_foreign' => 3]],
            $this->connection->fetchAllAssociative('SELECT * FROM pages_mm ORDER BY uid_local')
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionCode(1794700028);

        $this->subject->getTargetId($record, 0);
    }

    public function testCommitsEachBatch(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);

        $this->subject->persist(['title' => 'Home']);
        self::assertTrue($this->connection->isTransactionActive());

        $this->subject->flushBatch(new TaskResult());
        self::assertFalse($this->connection->isTransactionActive());

        $this->subject->persist(['title' => 'News']);
        $this->connection->rollBack();

        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testFailRollsBackCurrentBatch(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->flushBatch(new TaskResult());
        $news = ['title' => 'News'];
        $this->subject->persist($news);

        $this->subject->fail(new \RuntimeException('Task failed'));

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionCode(1794700024);
        $this->subject->getTargetId($news, 0);
    }

    public function testFailWithoutOpenTransactionDoesNothing(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->persistAll();

        $this->subject->fail(new \RuntimeException('Task failed'));
        $this->subject->fail(new \RuntimeException('Task failed'));

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testNextPersistAfterFailStartsNewTransaction(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->fail(new \RuntimeException('Task failed'));

        $this->subject->persist(['title' => 'News']);
        self::assertTrue($this->connection->isTransactionActive());
        $this->subject->persistAll();

        self::assertSame(['News'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testFailRollsBackAllConnectionsAndThrowsFirstError(): void
    {
        $rollbackError = new \RuntimeException('Rollback failed');
        $broken = $this->createMock(Connection::class);
        $broken->method('isTransactionActive')->willReturn(true);
        $broken->method('getDatabasePlatform')->willReturn($this->connection->getDatabasePlatform());
        $broken->expects(self::once())->method('beginTransaction');
        $broken->expects(self::once())->method('rollBack')->willThrowException($rollbackError);
        $subject = new DataTargetDBAL(new ConnectionRegistry(['broken' => $broken, 'default' => $this->connection]));
        $subject->persist(['title' => 'Lost'], ['table' => 'pages', 'connection' => 'broken', 'idField' => '']);
        $subject->persist(['title' => 'News'], ['table' => 'pages', 'idField' => 'uid']);

        try {
            $subject->fail(new \RuntimeException('Task failed'));
            self::fail('The rollback error should be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame($rollbackError, $exception);
        }

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testFailAfterFailedCommitKeepsOuterTransaction(): void
    {
        $commitError = new \RuntimeException('Commit failed');
        $broken = $this->createMock(Connection::class);
        $broken->method('isTransactionActive')->willReturn(true);
        $broken->method('getDatabasePlatform')->willReturn($this->connection->getDatabasePlatform());
        $broken->expects(self::once())->method('commit')->willThrowException($commitError);
        $broken->expects(self::never())->method('rollBack');
        $subject = new DataTargetDBAL(new ConnectionRegistry(['default' => $this->connection, 'broken' => $broken]));
        $this->connection->beginTransaction();
        $subject->persist(['title' => 'Home'], ['table' => 'pages', 'idField' => 'uid']);
        $subject->persist(['title' => 'Lost'], ['table' => 'pages', 'connection' => 'broken', 'idField' => '']);

        try {
            $subject->flushBatch(new TaskResult());
            self::fail('The commit error should be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame($commitError, $exception);
        }
        $subject->fail($commitError);

        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
        $this->connection->rollBack();
    }

    public function testForgetsIdsOfPreviousBatch(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $home = ['title' => 'Home'];
        $this->subject->persist(['title' => 'Start']);
        $this->subject->persist($home);
        $this->subject->flushBatch(new TaskResult());
        $news = ['title' => 'News'];
        $this->subject->persist($news);

        self::assertSame('3', $this->subject->getTargetId($news, 0));

        $this->expectException(\LogicException::class);
        $this->expectExceptionCode(1794700024);

        $this->subject->getTargetId($home, 1);
    }

    public function testKeepsIdsOfFlushedBatchUntilTheNextPersist(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $home = ['title' => 'Home'];
        $this->subject->persist($home);
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId($home, 0));
    }

    /**
     * Regression test for issue #232: equal records of one batch, e.g. new
     * records without ID, get the IDs of their own rows.
     */
    public function testReportsIdsOfEqualRecordsByPosition(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $event = ['title' => 'Weekly meeting'];

        self::assertTrue($this->subject->persist($event));
        self::assertTrue($this->subject->persist($event));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId($event, 0));
        self::assertSame('2', $this->subject->getTargetId($event, 1));
        self::assertSame([1, 2], $this->connection->fetchFirstColumn('SELECT uid FROM pages ORDER BY uid'));
    }

    public function testPositionsStartAtZeroInEachBatch(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->persist(['title' => 'News']);
        $this->subject->flushBatch(new TaskResult());
        $this->subject->persist(['title' => 'Events']);
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('3', $this->subject->getTargetId(['title' => 'Events'], 0));
    }

    public function testCountsPositionsOfCallsThatThrow(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        try {
            $this->subject->persist(new \stdClass());
            self::fail('Expected exception');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame(1794700021, $exception->getCode());
        }
        $this->subject->persist(['title' => 'Home']);
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId(['title' => 'Home'], 1));
    }

    public function testPositionsStartAtZeroAfterPersistAll(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->persistAll();
        $this->subject->persist(['title' => 'News']);
        $this->subject->persistAll();

        self::assertSame('2', $this->subject->getTargetId(['title' => 'News'], 0));
    }

    public function testPositionsStartAtZeroAfterFail(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid']);
        $this->subject->persist(['title' => 'Home']);
        $this->subject->fail(new \RuntimeException('Task failed'));
        $this->subject->persist(['title' => 'News']);
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId(['title' => 'News'], 0));
    }

    public function testUsesConfigurationPassedToPersist(): void
    {
        $other = self::createConnection();
        $other->executeStatement('CREATE TABLE news (id INTEGER PRIMARY KEY, title TEXT)');
        $subject = new DataTargetDBAL(new ConnectionRegistry(['default' => $this->connection, 'target' => $other]));

        $subject->persist(['title' => 'News'], ['table' => 'news', 'connection' => 'target']);
        $subject->persistAll();

        self::assertSame([['id' => 1, 'title' => 'News']], $other->fetchAllAssociative('SELECT * FROM news'));
    }

    public function testUpdateOnlyUpdatesOnlyTheFieldsOfTheRecord(): void
    {
        $this->connection->insert('pages', ['title' => 'Home', 'hidden' => 1]);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only']);
        $record = ['uid' => '1', 'title' => 'Start'];

        self::assertFalse($this->subject->isDisabled($this->subject->getConfiguration(), $record));
        self::assertTrue($this->subject->persist($record));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId($record, 0));
        self::assertSame(
            [['uid' => 1, 'title' => 'Start', 'hidden' => 1]],
            $this->connection->fetchAllAssociative('SELECT uid, title, hidden FROM pages')
        );
        self::assertSame([], $this->subject->getAndPurgeMessages());
    }

    public function testUpdateOnlyAcceptsTheIdFieldAsKey(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only', 'key' => ['uid']]);
        $record = ['uid' => 1, 'title' => 'Start'];

        $this->subject->persist($record);
        $this->subject->persistAll();

        self::assertSame('1', $this->subject->getTargetId($record, 0));
        self::assertSame(['Start'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testUpdateOnlyTakesTheTargetIdFromTargetIdFieldAndDoesNotWriteIt(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->connection->insert('pages', ['title' => 'News']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only', 'targetIdField' => 'target_uid']);
        $record = ['target_uid' => '2', 'title' => 'Latest news'];

        self::assertFalse($this->subject->isDisabled($this->subject->getConfiguration(), $record));
        self::assertTrue($this->subject->persist($record));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('2', $this->subject->getTargetId($record, 0));
        self::assertSame(['Home', 'Latest news'], $this->connection->fetchFirstColumn('SELECT title FROM pages ORDER BY uid'));
    }

    /**
     * The primary key of the row is never changed, and exactly one row is
     * updated.
     */
    public function testUpdateOnlyDoesNotWriteTheIdField(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->connection->insert('pages', ['title' => 'News']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only', 'targetIdField' => 'target_uid']);
        $record = ['target_uid' => 2, 'uid' => 50, 'title' => 'Latest news'];

        $this->subject->persist($record);
        $this->subject->persistAll();

        self::assertSame('2', $this->subject->getTargetId($record, 0));
        self::assertSame(
            [[1, 'Home'], [2, 'Latest news']],
            array_map(array_values(...), $this->connection->fetchAllAssociative('SELECT uid, title FROM pages ORDER BY uid'))
        );
    }

    public function testUpdateOnlyWritesNothingForARecordWithOnlyTheTargetId(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only']);
        $record = ['uid' => 1];

        self::assertTrue($this->subject->persist($record));
        $this->subject->persistAll();

        self::assertSame('1', $this->subject->getTargetId($record, 0));
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
    }

    public function testUpdateOnlyWithSchemaAndTable(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'main.pages', 'idField' => 'uid', 'mode' => 'update-only']);
        $record = ['uid' => 1, 'title' => 'Start'];

        self::assertFalse($this->subject->isDisabled($this->subject->getConfiguration(), $record));
        self::assertTrue($this->subject->isDisabled($this->subject->getConfiguration(), ['uid' => 2, 'title' => 'Gone']));
        $this->subject->persist($record);
        $this->subject->persistAll();

        self::assertSame(['Start'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertSame('1 record(s) were not written: table "main.pages" has no row with "uid" = 2.', $messages[0]->getMessage());
    }

    /**
     * A null key value does not match rows where the column is NULL: the
     * record has no target ID.
     */
    public function testUpdateOnlySkipsRecordsWithNullTargetId(): void
    {
        $this->connection->executeStatement('CREATE TABLE tags (id TEXT, title TEXT)');
        $this->connection->insert('tags', ['id' => null, 'title' => 'Untagged']);
        $configuration = ['table' => 'tags', 'mode' => 'update-only', 'key' => ['id']];
        $this->subject->setConfiguration($configuration);
        $record = ['id' => null, 'title' => 'Changed'];

        self::assertTrue($this->subject->isDisabled($configuration, $record));
        self::assertFalse($this->subject->persist($record));
        $this->subject->persistAll();

        self::assertSame(['Untagged'], $this->connection->fetchFirstColumn('SELECT title FROM tags'));
        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertSame(DataTargetDBAL::NOTICE_NO_TARGET_ID, $messages[0]->getId());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidTargetIdProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'blank string' => ['  '],
            'zero' => [0],
            'zero as string' => ['0'],
            'negative' => [-1],
            'below 1' => [0.5],
            'below 1 as string' => ['0.5'],
            'boolean' => [true],
            'list' => [[1]],
        ];
    }

    #[DataProvider('invalidTargetIdProvider')]
    public function testUpdateOnlySkipsRecordsWithoutTargetId(mixed $targetId): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only', 'targetIdField' => 'target_uid'];
        $this->subject->setConfiguration($configuration);
        $record = ['target_uid' => $targetId, 'title' => 'Start'];

        self::assertTrue($this->subject->isDisabled($configuration, $record));
        self::assertTrue($this->subject->isDisabled($configuration, ['title' => 'Start']));
        self::assertFalse($this->subject->persist($record));
        $this->subject->flushBatch(new TaskResult());

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertSame(DataTargetDBAL::NOTICE_NO_TARGET_ID, $messages[0]->getId());
        self::assertSame(Message::SEVERITY_NOTICE, $messages[0]->getSeverity());
        self::assertSame('3 record(s) without target ID in field "target_uid" were not written to table "pages".', $messages[0]->getMessage());
    }

    public function testUpdateOnlyAcceptsNonNumericTargetIds(): void
    {
        $this->connection->executeStatement('CREATE TABLE tags (id TEXT PRIMARY KEY, title TEXT)');
        $this->connection->insert('tags', ['id' => 'a-1', 'title' => 'Old']);
        $configuration = ['table' => 'tags', 'mode' => 'update-only'];
        $this->subject->setConfiguration($configuration);
        $record = ['id' => 'a-1', 'title' => 'New'];

        self::assertFalse($this->subject->isDisabled($configuration, $record));
        $this->subject->persist($record);
        $this->subject->persistAll();

        self::assertSame('a-1', $this->subject->getTargetId($record, 0));
        self::assertSame(['New'], $this->connection->fetchFirstColumn('SELECT title FROM tags'));
    }

    public function testUpsertDisablesNoRecords(): void
    {
        $configuration = ['table' => 'pages', 'idField' => 'uid'];

        self::assertFalse($this->subject->isDisabled($configuration, ['title' => 'Home']));
        self::assertFalse($this->subject->isDisabled($configuration + ['mode' => 'upsert'], ['uid' => 0]));
    }

    public function testUpdateOnlySkipsRecordsWhoseRowDoesNotExistWithOneWarningPerBatch(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only'];
        $this->subject->setConfiguration($configuration);
        $existing = ['uid' => 1, 'title' => 'Start'];
        $missing = ['uid' => 98, 'title' => 'Gone'];

        self::assertTrue($this->subject->isDisabled($configuration, $missing));
        self::assertTrue($this->subject->persist($existing));
        self::assertFalse($this->subject->persist(['uid' => 99, 'title' => 'Gone too']));
        self::assertFalse($this->subject->persist($missing));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame([['uid' => 1, 'title' => 'Start']], $this->connection->fetchAllAssociative('SELECT uid, title FROM pages'));
        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertSame(DataTargetDBAL::WARNING_ROWS_NOT_FOUND, $messages[0]->getId());
        self::assertSame(Message::SEVERITY_WARNING, $messages[0]->getSeverity());
        self::assertSame(
            '3 record(s) were not written: table "pages" has no row with "uid" = 98, 99, 98.',
            $messages[0]->getMessage()
        );
        self::assertSame('1', $this->subject->getTargetId($existing, 0));

        $this->subject->persist(['uid' => 97, 'title' => 'Next batch']);
        $this->subject->flushBatch(new TaskResult());
        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertStringContainsString('1 record(s)', $messages[0]->getMessage());

        $this->expectException(\LogicException::class);
        $this->expectExceptionCode(1794700024);
        $this->subject->getTargetId(['uid' => 97, 'title' => 'Next batch'], 0);
    }

    /**
     * A `persist()` call that does not write the record counts for the
     * positions as well.
     */
    public function testUpdateOnlyCountsPositionsOfRecordsNotWritten(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only']);
        $existing = ['uid' => 1, 'title' => 'Start'];

        self::assertFalse($this->subject->persist(['uid' => 98, 'title' => 'Gone']));
        self::assertTrue($this->subject->persist($existing));
        $this->subject->flushBatch(new TaskResult());

        self::assertSame('1', $this->subject->getTargetId($existing, 1));

        $this->expectException(\LogicException::class);
        $this->expectExceptionCode(1794700024);
        $this->subject->getTargetId($existing, 0);
    }

    public function testUpdateOnlyLimitsTheTargetIdsInTheWarning(): void
    {
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only']);
        foreach (range(1, DataTargetDBAL::MAX_IDS_IN_WARNING + 2) as $uid) {
            $this->subject->persist(['uid' => $uid, 'title' => 'Gone']);
        }
        $this->subject->persistAll();

        $messages = $this->subject->getAndPurgeMessages();
        self::assertCount(1, $messages);
        self::assertStringEndsWith(', 19, 20 and 2 more.', $messages[0]->getMessage());
    }

    public function testUpdateOnlyIsRolledBackWhenTheTaskFails(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->subject->setConfiguration(['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only']);
        $this->subject->persist(['uid' => 1, 'title' => 'Start']);
        $this->subject->persist(['uid' => 99, 'title' => 'Gone']);
        self::assertTrue($this->connection->isTransactionActive());

        $this->subject->fail(new \RuntimeException('Task failed'));
        $this->subject->persistAll();

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
        self::assertSame([], $this->subject->getAndPurgeMessages());
    }

    public function testIsDisabledLooksUpTheRowInTheTransactionOfTheBatch(): void
    {
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only'];
        $this->subject->setConfiguration($configuration);

        $this->subject->isDisabled($configuration, ['uid' => 1, 'title' => 'Start']);

        self::assertTrue($this->connection->isTransactionActive());
        $this->subject->flushBatch(new TaskResult());
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testFailDropsTheMessagesOfRecordsSkippedInIsDisabled(): void
    {
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only'];
        $this->subject->setConfiguration($configuration);
        self::assertTrue($this->subject->isDisabled($configuration, ['uid' => 98, 'title' => 'Gone']));
        self::assertTrue($this->subject->isDisabled($configuration, ['title' => 'No ID']));

        $this->subject->fail(new \RuntimeException('Task failed'));
        $this->subject->persistAll();

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->subject->getAndPurgeMessages());
    }

    public function testSubclassOverridingIsDisabledKeepsTheSkipOfModeUpdateOnly(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $this->connection->insert('pages', ['title' => 'News']);
        $subject = new class(new ConnectionRegistry(['default' => $this->connection])) extends DataTargetDBAL {
            public function isDisabled(array $configuration, array $record = [], ?ResultInterface $result = null): bool
            {
                return parent::isDisabled($configuration, $record, $result) || ($record['title'] ?? '') === 'Draft';
            }
        };
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only'];
        $subject->setConfiguration($configuration);

        self::assertFalse($subject->isDisabled($configuration, ['uid' => 1, 'title' => 'Start']));
        self::assertTrue($subject->isDisabled($configuration, ['uid' => 2, 'title' => 'Draft']));
        self::assertTrue($subject->isDisabled($configuration, ['uid' => 3, 'title' => 'Gone']));
        self::assertFalse($subject->isDisabled(['table' => 'pages'], ['title' => 'Start']));
        $subject->persistAll();

        self::assertSame(DataTargetDBAL::WARNING_ROWS_NOT_FOUND, $subject->getAndPurgeMessages()[0]->getId());
    }

    public function testUpdateOnlyLooksUpTheRowAgainIfTheRecordChangedAfterIsDisabled(): void
    {
        $this->connection->insert('pages', ['title' => 'Home']);
        $configuration = ['table' => 'pages', 'idField' => 'uid', 'mode' => 'update-only'];
        $this->subject->setConfiguration($configuration);

        self::assertFalse($this->subject->isDisabled($configuration, ['uid' => 1, 'title' => 'Start']));
        $this->subject->persist(['uid' => 2, 'title' => 'Converted']);
        $this->subject->persistAll();

        self::assertSame(['Home'], $this->connection->fetchFirstColumn('SELECT title FROM pages'));
        self::assertCount(1, $this->subject->getAndPurgeMessages());
    }

    /**
     * @return array<string, array{mixed, array<string, mixed>, int}>
     */
    public static function invalidRecordProvider(): array
    {
        return [
            'object' => [new \stdClass(), ['table' => 'pages'], 1794700021],
            'invalid configuration' => [['title' => 'Home'], ['table' => ''], 1794700022],
            'invalid column' => [['title = 1; --' => 'Home'], ['table' => 'pages'], 1794700023],
            'list' => [['Home'], ['table' => 'pages'], 1794700023],
            'some key fields missing' => [['import_id' => '7', 'title' => 'Home'], ['table' => 'pages', 'key' => ['import_source', 'import_id']], 1794700025],
            'empty record' => [[], ['table' => 'pages'], 1794700026],
            'array value' => [['title' => ['Home']], ['table' => 'pages'], 1794700027],
            'invalid configuration in mode update-only' => [['uid' => 1], ['table' => 'pages', 'mode' => 'update-only', 'idField' => ''], 1794700022],
            'invalid column in mode update-only' => [['uid' => 1, 'title = 1; --' => 'Home'], ['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid'], 1794700023],
            'other key in mode update-only' => [['uid' => 1, 'import_id' => '7'], ['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid', 'key' => ['import_source', 'import_id']], 1794700022],
            'array value in mode update-only' => [['uid' => 1, 'title' => ['Home']], ['table' => 'pages', 'mode' => 'update-only', 'idField' => 'uid'], 1794700027],
        ];
    }

    /**
     * @param array<mixed>|object $record
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidRecordProvider')]
    public function testThrowsForInvalidRecords(array|object $record, array $configuration, int $code): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode($code);

        $this->subject->persist($record, $configuration);
    }
}
