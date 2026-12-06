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
use CPSIT\ImportExportCore\Dbal\DataSourceDBAL;
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;
use CPSIT\ImportExportCore\Dbal\Schema\SchemaInstaller;
use CPSIT\ImportExportCore\Dbal\State\DbalCheckpointStore;
use CPSIT\ImportExportCore\Dbal\State\DbalIdMap;
use CPSIT\ImportExportCore\Domain\Model\TaskResult;
use CPSIT\ImportExportCore\Domain\Model\TransferTask;
use CPSIT\ImportExportCore\Event\NullEventDispatcher;
use CPSIT\ImportExportCore\Messaging\MessageInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\PostProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;
use CPSIT\ImportExportCore\Service\DataTransferProcessor;
use CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor;
use CPSIT\ImportExportCore\State\Component\UnchangedRecordFilter;
use CPSIT\ImportExportCore\State\IdMapSettings;
use CPSIT\ImportExportCore\State\InMemoryCheckpointStore;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Transfers between two databases with the DBAL source and target.
 */
class DbalTransferTest extends TestCase
{
    use ConnectionFactoryTrait;

    private Connection $legacy;

    private Connection $target;

    private ConnectionRegistry $connections;

    private InMemoryIdMap $idMap;

    private InMemoryCheckpointStore $checkpoints;

    protected function setUp(): void
    {
        $this->legacy = self::createConnection();
        $this->legacy->executeStatement('CREATE TABLE news (id INTEGER PRIMARY KEY, headline TEXT, deleted INTEGER)');
        foreach ([[11, 'One', 0], [12, 'Two', 1], [13, 'Three', 0], [14, 'Four', 0], [15, 'Five', 0]] as [$id, $headline, $deleted]) {
            $this->legacy->insert('news', ['id' => $id, 'headline' => $headline, 'deleted' => $deleted]);
        }
        $this->target = self::createConnection();
        $this->target->executeStatement(
            'CREATE TABLE tx_news (uid INTEGER PRIMARY KEY AUTOINCREMENT, import_id TEXT UNIQUE, title TEXT NOT NULL)'
        );
        $this->connections = new ConnectionRegistry(['legacy' => $this->legacy, 'default' => $this->target]);
        $this->idMap = new InMemoryIdMap();
        $this->checkpoints = new InMemoryCheckpointStore();
    }

    private function createTask(): TransferTask
    {
        $source = new DataSourceDBAL($this->connections);
        $source->setConfiguration([
            'connection' => 'legacy',
            'table' => 'news',
            'fields' => ['id', 'headline'],
            'where' => ['deleted' => 0],
            'cursorField' => 'id',
            'pageSize' => 2,
        ]);
        $target = new DataTargetDBAL($this->connections);
        $target->setConfiguration(['table' => 'tx_news', 'key' => ['import_id'], 'idField' => 'uid']);
        $task = new TransferTask();
        $task->setIdentifier('news');
        $task->setSource($source);
        $task->setTarget($target);
        $task->setPreProcessors([new class implements PreProcessorInterface {
            public function process(array $record): array
            {
                return ['import_id' => (string)$record['id'], 'title' => $record['headline']];
            }
        }]);
        $task->setIdMapSettings(new IdMapSettings('news', 'id'));

        return $task;
    }

    private function createProcessor(): DataTransferProcessor
    {
        return new DataTransferProcessor(
            batchSize: 2,
            eventDispatcher: new NullEventDispatcher(),
            idMap: $this->idMap,
            checkpointStore: $this->checkpoints
        );
    }

    public function testTransfersRecordsAndRecordsIds(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());

        self::assertSame(
            [['uid' => 1, 'import_id' => '11', 'title' => 'One'], ['uid' => 2, 'import_id' => '13', 'title' => 'Three'], ['uid' => 3, 'import_id' => '14', 'title' => 'Four'], ['uid' => 4, 'import_id' => '15', 'title' => 'Five']],
            $this->target->fetchAllAssociative('SELECT * FROM tx_news ORDER BY uid')
        );
        self::assertSame('1', $this->idMap->get('news', '11')->targetId);
        self::assertSame('4', $this->idMap->get('news', '15')->targetId);
        self::assertFalse($this->target->isTransactionActive());
    }

    public function testSecondRunUpdatesRows(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $this->legacy->update('news', ['headline' => 'One, changed'], ['id' => 11]);

        $this->createProcessor()->process($this->createTask(), new TaskResult());

        self::assertSame(
            ['One, changed', 'Three', 'Four', 'Five'],
            $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid')
        );
        self::assertSame('1', $this->idMap->get('news', '11')->targetId);
    }

    public function testResumesAfterLastCommittedBatch(): void
    {
        $this->legacy->update('news', ['headline' => null], ['id' => 14]);
        try {
            $this->createProcessor()->process($this->createTask(), new TaskResult());
            self::fail('The NOT NULL constraint should have stopped the task.');
        } catch (\Doctrine\DBAL\Exception\NotNullConstraintViolationException) {
            // The target rolled back the transaction of the failed batch.
            self::assertFalse($this->target->isTransactionActive());
        }

        self::assertSame(['11', '13'], $this->target->fetchFirstColumn('SELECT import_id FROM tx_news ORDER BY uid'));
        self::assertSame('13', $this->checkpoints->get('news')->cursor);

        $this->legacy->update('news', ['headline' => 'Four'], ['id' => 14]);
        $this->target->executeStatement('UPDATE tx_news SET title = \'not read again\'');
        $this->createProcessor()->process($this->createTask(), new TaskResult());

        self::assertSame(
            ['not read again', 'not read again', 'Four', 'Five'],
            $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid')
        );
        self::assertTrue($this->checkpoints->get('news')->isInitial());
    }

    public function testKeepsStateInDatabaseAcrossProcesses(): void
    {
        $state = self::createConnection();
        (new SchemaInstaller($state))->install(new DbalIdMap($state), new DbalCheckpointStore($state));
        $createProcessor = static fn (): DataTransferProcessor => new DataTransferProcessor(
            batchSize: 2,
            eventDispatcher: new NullEventDispatcher(),
            idMap: new DbalIdMap($state),
            checkpointStore: new DbalCheckpointStore($state)
        );
        $this->legacy->update('news', ['headline' => null], ['id' => 14]);
        try {
            $createProcessor()->process($this->createTask(), new TaskResult());
            self::fail('The NOT NULL constraint should have stopped the task.');
        } catch (\Doctrine\DBAL\Exception\NotNullConstraintViolationException) {
            self::assertFalse($this->target->isTransactionActive());
        }

        self::assertSame('13', (new DbalCheckpointStore($state))->get('news')->cursor);
        self::assertSame('2', (new DbalIdMap($state))->get('news', '13')->targetId);

        $this->legacy->update('news', ['headline' => 'Four'], ['id' => 14]);
        $createProcessor()->process($this->createTask(), new TaskResult());

        self::assertSame(['11', '13', '14', '15'], $this->target->fetchFirstColumn('SELECT import_id FROM tx_news ORDER BY uid'));
        self::assertSame('4', (new DbalIdMap($state))->get('news', '15')->targetId);
        self::assertTrue((new DbalCheckpointStore($state))->get('news')->isInitial());
    }

    public function testUpsertsByIdMapWithoutImportColumns(): void
    {
        $this->target->executeStatement('CREATE TABLE plain_news (uid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
        $this->target->insert('plain_news', ['title' => 'Existing']);
        $createTask = function (): TransferTask {
            $task = $this->createTask();
            $target = new DataTargetDBAL($this->connections);
            $target->setConfiguration(['table' => 'plain_news', 'key' => ['uid'], 'idField' => 'uid']);
            $task->setTarget($target);
            $targetId = new TargetIdPreProcessor($this->idMap);
            $targetId->setConfiguration(['namespace' => 'news', 'sourceIdField' => 'id', 'targetIdField' => 'uid']);
            $task->setPreProcessors([$targetId, new class implements PreProcessorInterface {
                public function process(array $record): array
                {
                    return array_intersect_key($record, ['uid' => true]) + ['title' => $record['headline']];
                }
            }]);

            return $task;
        };

        $this->createProcessor()->process($createTask(), new TaskResult());
        $this->legacy->update('news', ['headline' => 'One, changed'], ['id' => 11]);
        $this->createProcessor()->process($createTask(), new TaskResult());

        self::assertSame(
            [[1, 'Existing'], [2, 'One, changed'], [3, 'Three'], [4, 'Four'], [5, 'Five']],
            array_map(array_values(...), $this->target->fetchAllAssociative('SELECT uid, title FROM plain_news ORDER BY uid'))
        );
        self::assertSame('2', $this->idMap->get('news', '11')->targetId);
        self::assertSame('5', $this->idMap->get('news', '15')->targetId);
    }

    /**
     * Regression test for issue #232: two new records of one batch that are
     * equal after `TargetIdPreProcessor` removed the ID get the IDs of their
     * own rows, and the next run updates the right rows.
     */
    public function testEqualNewRecordsOfOneBatchGetTheIdsOfTheirOwnRows(): void
    {
        // 11 and 13 are read in the first batch (batch size 2).
        $this->legacy->update('news', ['headline' => 'Weekly meeting'], ['id' => 11]);
        $this->legacy->update('news', ['headline' => 'Weekly meeting'], ['id' => 13]);
        $this->target->executeStatement('CREATE TABLE plain_news (uid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
        $createTask = function (): TransferTask {
            $task = $this->createTask();
            $target = new DataTargetDBAL($this->connections);
            $target->setConfiguration(['table' => 'plain_news', 'key' => ['uid'], 'idField' => 'uid']);
            $task->setTarget($target);
            $targetId = new TargetIdPreProcessor($this->idMap);
            $targetId->setConfiguration(['namespace' => 'news', 'sourceIdField' => 'id', 'targetIdField' => 'uid']);
            $task->setPreProcessors([$targetId, new class implements PreProcessorInterface {
                public function process(array $record): array
                {
                    return array_intersect_key($record, ['uid' => true]) + ['title' => $record['headline']];
                }
            }]);

            return $task;
        };

        $this->createProcessor()->process($createTask(), new TaskResult());

        self::assertSame('1', $this->idMap->get('news', '11')->targetId);
        self::assertSame('2', $this->idMap->get('news', '13')->targetId);

        $this->legacy->update('news', ['headline' => 'Weekly meeting, moved'], ['id' => 13]);
        $this->createProcessor()->process($createTask(), new TaskResult());

        self::assertSame(
            [[1, 'Weekly meeting'], [2, 'Weekly meeting, moved'], [3, 'Four'], [4, 'Five']],
            array_map(array_values(...), $this->target->fetchAllAssociative('SELECT uid, title FROM plain_news ORDER BY uid'))
        );
    }

    /**
     * A second task that updates the titles of the rows written by the first
     * task (`createTask()`), with the target IDs from its ID map.
     */
    private function createUpdateTask(): TransferTask
    {
        $task = $this->createTask();
        $task->setIdentifier('news-titles');
        $target = new DataTargetDBAL($this->connections);
        $target->setConfiguration(['table' => 'tx_news', 'idField' => 'uid', 'mode' => 'update-only', 'targetIdField' => 'target_uid']);
        $task->setTarget($target);
        $targetId = new TargetIdPreProcessor($this->idMap);
        $targetId->setConfiguration(['namespace' => 'news', 'sourceIdField' => 'id', 'targetIdField' => 'target_uid']);
        $task->setPreProcessors([$targetId, new class implements PreProcessorInterface {
            public function process(array $record): array
            {
                return array_intersect_key($record, ['target_uid' => true]) + ['title' => strtoupper((string)$record['headline'])];
            }
        }]);
        $unchanged = new UnchangedRecordFilter($this->idMap);
        $unchanged->setConfiguration(['namespace' => 'news-titles', 'sourceIdField' => 'id']);
        $task->setFilters([$unchanged]);
        $task->setIdMapSettings(new IdMapSettings('news-titles', 'id'));

        return $task;
    }

    /**
     * Records without target ID or without row are skipped and get no ID
     * mapping, so the next run sends them again.
     */
    public function testUpdateOnlyTaskSkipsRecordsNotWrittenAndSendsThemAgain(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $this->target->delete('tx_news', ['uid' => 2]);
        $this->legacy->insert('news', ['id' => 16, 'headline' => 'Six', 'deleted' => 0]);

        $result = new TaskResult();
        $this->createProcessor()->process($this->createUpdateTask(), $result);

        self::assertSame(
            [[1, 'ONE'], [3, 'FOUR'], [4, 'FIVE']],
            array_map(array_values(...), $this->target->fetchAllAssociative('SELECT uid, title FROM tx_news ORDER BY uid'))
        );
        self::assertSame(5, $result->getStatistics()->getRead());
        self::assertSame(3, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
        $warnings = self::messagesWithId($result, DataTargetDBAL::WARNING_ROWS_NOT_FOUND);
        self::assertCount(1, $warnings);
        self::assertStringEndsWith('has no row with "uid" = 2.', $warnings[0]->getMessage());
        $notices = self::messagesWithId($result, DataTargetDBAL::NOTICE_NO_TARGET_ID);
        self::assertCount(1, $notices);
        self::assertStringStartsWith('1 record(s) without target ID in field "target_uid"', $notices[0]->getMessage());
        self::assertSame('3', $this->idMap->get('news-titles', '14')->targetId);
        self::assertFalse($this->idMap->has('news-titles', '13'));
        self::assertFalse($this->idMap->has('news-titles', '16'));
        self::assertFalse($this->target->isTransactionActive());

        $this->target->insert('tx_news', ['uid' => 2, 'import_id' => '13', 'title' => 'Three']);
        $result = new TaskResult();
        $this->createProcessor()->process($this->createUpdateTask(), $result);

        self::assertSame(['ONE', 'THREE', 'FOUR', 'FIVE'], $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid'));
        self::assertSame(1, $result->getStatistics()->getPersisted());
        self::assertSame(4, $result->getStatistics()->getSkipped());
        self::assertSame('2', $this->idMap->get('news-titles', '13')->targetId);
        self::assertFalse($this->idMap->has('news-titles', '16'));
    }

    public function testUpdateOnlyTaskWarnsOncePerBatch(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $this->target->executeStatement('DELETE FROM tx_news WHERE uid IN (2, 3)');

        $result = new TaskResult();
        $this->createProcessor()->process($this->createUpdateTask(), $result);

        $warnings = self::messagesWithId($result, DataTargetDBAL::WARNING_ROWS_NOT_FOUND);
        self::assertSame(
            ['1 record(s) were not written: table "tx_news" has no row with "uid" = 2.', '1 record(s) were not written: table "tx_news" has no row with "uid" = 3.'],
            array_map(static fn (MessageInterface $message): string => $message->getMessage(), $warnings)
        );
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
    }

    /**
     * The failed batch is rolled back; its records get no ID mapping and no
     * checkpoint is saved for it.
     */
    public function testFailureInUpdateOnlyBatchRecordsNoMappingAndNoCheckpoint(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $task = $this->createUpdateTask();
        $task->setPostProcessors([new class implements PostProcessorInterface {
            public function process(mixed $convertedRecord, array $record): mixed
            {
                if (($record['title'] ?? '') === 'FIVE') {
                    throw new \RuntimeException('Post-processor broken', 1794800103);
                }

                return $convertedRecord;
            }
        }]);

        try {
            $this->createProcessor()->process($task, new TaskResult());
            self::fail('The post-processor should have stopped the task.');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794800103, $exception->getCode());
        }

        self::assertFalse($this->target->isTransactionActive());
        self::assertSame(['ONE', 'THREE', 'Four', 'Five'], $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid'));
        self::assertTrue($this->idMap->has('news-titles', '13'));
        self::assertFalse($this->idMap->has('news-titles', '14'));
        self::assertFalse($this->idMap->has('news-titles', '15'));
        self::assertSame('13', $this->checkpoints->get('news-titles')->cursor);
    }

    /**
     * The target checks the record after the pre-processors. If a
     * post-processor changes the target ID to one without row, `persist()`
     * looks up the row again and returns false: the records are counted as
     * skipped and get no ID mapping, so the next run sends them again.
     */
    public function testUpdateOnlyTaskSkipsRecordsIfAPostProcessorChangesTheTargetIdToAMissingRow(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $task = $this->createUpdateTask();
        $task->setPostProcessors([new class implements PostProcessorInterface {
            public function process(mixed $convertedRecord, array $record): mixed
            {
                return \is_array($convertedRecord) ? ['target_uid' => 99] + $convertedRecord : $convertedRecord;
            }
        }]);
        $result = new TaskResult();

        $this->createProcessor()->process($task, $result);

        self::assertSame(['One', 'Three', 'Four', 'Five'], $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid'));
        self::assertSame(0, $result->getStatistics()->getPersisted());
        self::assertSame(4, $result->getStatistics()->getSkipped());
        self::assertSame([], $result->toArray());
        self::assertCount(2, self::messagesWithId($result, DataTargetDBAL::WARNING_ROWS_NOT_FOUND));
        foreach (['11', '13', '14', '15'] as $sourceId) {
            self::assertFalse($this->idMap->has('news-titles', $sourceId));
        }
        self::assertFalse($this->target->isTransactionActive());
    }

    /**
     * Batches with records that are written and records for which `persist()`
     * returns false: only the written records get an ID mapping.
     */
    public function testUpdateOnlyTaskMapsOnlyWrittenRecordsOfMixedBatches(): void
    {
        $this->createProcessor()->process($this->createTask(), new TaskResult());
        $task = $this->createUpdateTask();
        $task->setPostProcessors([new class implements PostProcessorInterface {
            public function process(mixed $convertedRecord, array $record): mixed
            {
                if (\is_array($convertedRecord) && \in_array($record['title'] ?? null, ['THREE', 'FIVE'], true)) {
                    return ['target_uid' => 99] + $convertedRecord;
                }

                return $convertedRecord;
            }
        }]);
        $result = new TaskResult();

        $this->createProcessor()->process($task, $result);

        self::assertSame(['ONE', 'Three', 'FOUR', 'Five'], $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid'));
        self::assertSame(2, $result->getStatistics()->getBatches());
        self::assertSame(2, $result->getStatistics()->getPersisted());
        self::assertSame(2, $result->getStatistics()->getSkipped());
        self::assertSame('1', $this->idMap->get('news-titles', '11')->targetId);
        self::assertSame('3', $this->idMap->get('news-titles', '14')->targetId);
        self::assertFalse($this->idMap->has('news-titles', '13'));
        self::assertFalse($this->idMap->has('news-titles', '15'));
        self::assertFalse($this->target->isTransactionActive());
    }

    /**
     * @return list<MessageInterface>
     */
    private static function messagesWithId(TaskResult $result, int $id): array
    {
        return array_values(array_filter(
            $result->getMessages(),
            static fn (MessageInterface $message): bool => $message->getId() === $id
        ));
    }

    private function failingFinisher(): FinisherInterface
    {
        return new class implements FinisherInterface {
            public function finish(TaskContext $context): void
            {
                throw new \RuntimeException('Finisher broken', 1794800102);
            }
        };
    }

    /**
     * The target committed before the finishers ran; nothing is rolled back.
     */
    public function testFinisherFailureKeepsCommittedRows(): void
    {
        $task = $this->createTask();
        $task->setFinishers([$this->failingFinisher()]);

        try {
            $this->createProcessor()->process($task, new TaskResult());
            self::fail('The finisher should have stopped the task.');
        } catch (\RuntimeException $exception) {
            self::assertSame(1794800102, $exception->getCode());
        }

        self::assertSame(['11', '13', '14', '15'], $this->target->fetchFirstColumn('SELECT import_id FROM tx_news ORDER BY uid'));
        self::assertFalse($this->target->isTransactionActive());
    }

    /**
     * A checkpoint left by a run whose records were all committed would make
     * the next run skip them.
     */
    public function testFinisherFailureClearsCheckpoint(): void
    {
        $task = $this->createTask();
        $task->setFinishers([$this->failingFinisher()]);
        try {
            $this->createProcessor()->process($task, new TaskResult());
            self::fail('The finisher should have stopped the task.');
        } catch (\RuntimeException) {
        }

        self::assertTrue($this->checkpoints->get('news')->isInitial());

        $this->legacy->update('news', ['headline' => 'One, changed'], ['id' => 11]);
        $this->createProcessor()->process($this->createTask(), new TaskResult());

        self::assertSame(
            ['One, changed', 'Three', 'Four', 'Five'],
            $this->target->fetchFirstColumn('SELECT title FROM tx_news ORDER BY uid')
        );
    }
}
