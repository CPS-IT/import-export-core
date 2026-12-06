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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The options of the lookup beyond equality conditions: operators and
 * prefixes in `match`, `in` with `keepOrder`, `filter` with OR and relative
 * dates, fields of `columns`, `multiple` and `onMissing: remove`.
 */
class LookupPreProcessorConditionsTest extends TestCase
{
    use ConnectionFactoryTrait;

    /**
     * 2026-11-15 12:00:00 UTC
     */
    private const int NOW = 1794744000;

    private ConnectionRegistry $connections;

    protected function setUp(): void
    {
        $connection = self::createConnection();
        $connection->executeStatement(
            'CREATE TABLE news (uid INTEGER, import_id VARCHAR(20), sys_language_uid INTEGER, deleted INTEGER, hidden INTEGER, starttime INTEGER, endtime INTEGER, title TEXT, "order" INTEGER)'
        );
        foreach ([
            [1, 'news_1', 0, 0, 0, 0, 0, 'Visible', 3],
            [2, 'news_2', 0, 1, 0, 0, 0, 'Deleted', 1],
            [3, 'news_3', 0, 0, 1, 0, 0, 'Hidden', 2],
            [4, 'news_4', 0, 0, 0, self::NOW + 60, 0, 'Scheduled', 4],
            [5, 'news_5', 0, 0, 0, 0, self::NOW - 60, 'Expired', 5],
            [6, 'news_6', 0, 0, 0, self::NOW - 60, self::NOW + 60, 'Running', 6],
            [7, 'news_1', 1, 0, 0, 0, 0, 'Translation', 7],
        ] as [$uid, $importId, $language, $deleted, $hidden, $starttime, $endtime, $title, $order]) {
            Queries::insert($connection, 'news', [
                'uid' => $uid,
                'import_id' => $importId,
                'sys_language_uid' => $language,
                'deleted' => $deleted,
                'hidden' => $hidden,
                'starttime' => $starttime,
                'endtime' => $endtime,
                'title' => $title,
                'order' => $order,
            ]);
        }
        $this->connections = new ConnectionRegistry(['legacy' => $connection]);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createSubject(array $configuration): LookupPreProcessor
    {
        $subject = new LookupPreProcessor($this->connections, static fn (): \DateTimeImmutable => new \DateTimeImmutable('@' . self::NOW));
        $subject->setConfiguration($configuration + ['connection' => 'legacy', 'table' => 'news', 'columns' => ['title']]);

        return $subject;
    }

    /**
     * @return iterable<string, array{string, mixed, list<string>}>
     */
    public static function operatorProvider(): iterable
    {
        yield '=' => ['=', 3, ['Hidden']];
        yield '<>' => ['<>', 1, ['Deleted', 'Hidden', 'Scheduled', 'Expired', 'Running', 'Translation']];
        yield '<' => ['<', 3, ['Visible', 'Deleted']];
        yield '<=' => ['<=', '3', ['Visible', 'Deleted', 'Hidden']];
        yield '>' => ['>', 5, ['Running', 'Translation']];
        yield '>=' => ['>=', 6, ['Running', 'Translation']];
        yield 'like' => ['like', '%e_', ['Deleted', 'Hidden', 'Scheduled', 'Expired']];
        yield 'notLike' => ['notLike', '%i%', ['Deleted', 'Scheduled']];
    }

    #[DataProvider('operatorProvider')]
    public function testComparesWithOperator(string $operator, mixed $value, array $titles): void
    {
        $column = \in_array($operator, ['like', 'notLike'], true) ? 'title' : 'uid';
        $subject = $this->createSubject([
            'match' => [$column => ['field' => 'value', 'op' => $operator]],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['uid' => 'asc'],
        ]);

        $record = $subject->process(['value' => $value]);

        self::assertSame($titles, array_column(\is_array($record['rows'] ?? null) ? $record['rows'] : [], 'title'));
    }

    public function testMatchEntryAsMapWithoutOperatorComparesForEquality(): void
    {
        $subject = $this->createSubject(['match' => ['uid' => ['field' => 'id']]]);

        self::assertSame(['id' => '3', 'title' => 'Hidden'], $subject->process(['id' => '3']));
    }

    public function testPutsPrefixInFrontOfTheValue(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'parent', 'prefix' => 'news_'], 'sys_language_uid' => 'language'],
            'columns' => [['column' => 'uid', 'field' => 'l10n_parent']],
        ]);

        self::assertSame(['parent' => 1, 'language' => 0, 'l10n_parent' => 1], $subject->process(['parent' => 1, 'language' => 0]));
        self::assertSame(['parent' => '1', 'language' => 1, 'l10n_parent' => 7], $subject->process(['parent' => '1', 'language' => 1]));
    }

    public function testMatchesValuesOfAnArray(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'ids', 'prefix' => 'news_', 'op' => 'in']],
            'values' => ['sys_language_uid' => 0],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['uid' => 'desc'],
        ]);

        self::assertSame(
            ['ids' => [2, '3', null, ''], 'rows' => [['title' => 'Hidden'], ['title' => 'Deleted']]],
            $subject->process(['ids' => [2, '3', null, '']])
        );
    }

    public function testMatchesASingleValueWithIn(): void
    {
        $subject = $this->createSubject(['match' => ['uid' => ['field' => 'ids', 'op' => 'in']]]);

        self::assertSame(['ids' => '5', 'title' => 'Expired'], $subject->process(['ids' => '5']));
    }

    public function testExcludesValuesOfAnArrayWithNotIn(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'notIn']],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['uid' => 'asc'],
        ]);

        self::assertSame(
            [['title' => 'Visible'], ['title' => 'Running']],
            $subject->process(['ids' => [2, 3, 4, 5, 7]])['rows']
        );
    }

    public function testKeepsTheOrderOfTheValues(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in', 'keepOrder' => true]],
            'columns' => ['uid', 'title'],
            'multiple' => ['field' => 'rows'],
        ]);

        self::assertSame(
            [['uid' => 6, 'title' => 'Running'], ['uid' => 1, 'title' => 'Visible'], ['uid' => 4, 'title' => 'Scheduled']],
            $subject->process(['ids' => ['6', 99, 1, 4]])['rows']
        );
    }

    public function testUsesTheRowOfTheFirstValueWithKeepOrder(): void
    {
        $subject = $this->createSubject(['match' => ['uid' => ['field' => 'ids', 'op' => 'in', 'keepOrder' => true]]]);

        self::assertSame(['ids' => [99, 5, 1], 'title' => 'Expired'], $subject->process(['ids' => [99, 5, 1]]));
    }

    public function testOrdersByOrderByAfterKeepOrder(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'ids', 'op' => 'in', 'keepOrder' => true]],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['order' => 'desc'],
        ]);

        self::assertSame(
            [['title' => 'Running'], ['title' => 'Translation'], ['title' => 'Visible']],
            $subject->process(['ids' => ['news_6', 'news_1']])['rows']
        );
    }

    public function testLimitsTheNumberOfRows(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in', 'keepOrder' => true]],
            'multiple' => ['field' => 'rows', 'limit' => 2],
        ]);

        self::assertSame([['title' => 'Running'], ['title' => 'Expired']], $subject->process(['ids' => [6, 5, 4]])['rows']);
    }

    public function testWritesRowsWithTheFieldsOfColumns(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in']],
            'columns' => ['title', ['column' => 'uid', 'field' => 'id'], ['column' => 'order', 'field' => 'position']],
            'prefix' => 'news_',
            'multiple' => ['field' => 'news'],
            'orderBy' => ['uid' => 'asc'],
        ]);

        self::assertSame(
            ['ids' => [1, 3], 'news' => [
                ['news_title' => 'Visible', 'id' => 1, 'position' => 3],
                ['news_title' => 'Hidden', 'id' => 3, 'position' => 2],
            ]],
            $subject->process(['ids' => [1, 3]])
        );
    }

    public function testWritesColumnsToTheirFieldsWithoutPrefix(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => 'uid'],
            'columns' => [['column' => 'uid', 'field' => 'parent'], 'title', ['column' => 'import_id', 'field' => 'title']],
            'prefix' => 'news_',
        ]);

        self::assertSame(
            ['uid' => 4, 'title' => 'news_4', 'parent' => 4, 'news_title' => 'Scheduled'],
            $subject->process(['uid' => 4, 'title' => 'x'])
        );
    }

    public function testAppliesFilterWithOrAndTheCurrentTime(): void
    {
        $subject = $this->createSubject([
            'match' => ['sys_language_uid' => 'language'],
            'values' => ['deleted' => 0, 'hidden' => 0],
            'filter' => ['all' => [
                ['field' => 'starttime', 'op' => '<=', 'value' => ['date' => 'P0D']],
                ['any' => [
                    ['field' => 'endtime', 'op' => '=', 'value' => 0],
                    ['field' => 'endtime', 'op' => '>', 'value' => ['date' => 'P0D']],
                ]],
            ]],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['uid' => 'asc'],
        ]);

        self::assertSame([['title' => 'Visible'], ['title' => 'Running']], $subject->process(['language' => 0])['rows']);
    }

    public function testTakesTheCurrentTimeForEachRecord(): void
    {
        $now = self::NOW;
        $subject = new LookupPreProcessor($this->connections, static function () use (&$now): \DateTimeImmutable {
            return new \DateTimeImmutable('@' . $now);
        });
        $subject->setConfiguration([
            'connection' => 'legacy',
            'table' => 'news',
            'match' => ['uid' => 'uid'],
            'filter' => ['field' => 'starttime', 'op' => '<=', 'value' => ['date' => 'P0D']],
            'columns' => ['title'],
        ]);

        self::assertSame(['uid' => 4], $subject->process(['uid' => 4]));
        $now += 120;
        self::assertSame(['uid' => 4, 'title' => 'Scheduled'], $subject->process(['uid' => 4]));
    }

    public function testAppliesFilterWithNullChecksAndNot(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in']],
            'filter' => ['all' => [
                ['field' => 'title', 'op' => 'isNotNull'],
                ['not' => ['field' => 'import_id', 'op' => 'like', 'value' => 'news_1']],
            ]],
            'multiple' => ['field' => 'rows'],
            'orderBy' => ['uid' => 'asc'],
        ]);

        self::assertSame([['title' => 'Deleted']], $subject->process(['ids' => [1, 2, 7]])['rows']);
    }

    public function testComputesRelativeDatesInTheTimeZone(): void
    {
        $connection = $this->connections->getConnection('legacy');
        $connection->executeStatement('CREATE TABLE days (uid INTEGER, day TEXT)');
        Queries::insert($connection, 'days', ['uid' => 1, 'day' => '2026-11-15']);
        Queries::insert($connection, 'days', ['uid' => 2, 'day' => '2026-11-16']);
        $configuration = [
            'table' => 'days',
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in']],
            'filter' => ['field' => 'day', 'op' => '=', 'value' => ['date' => 'P0D', 'format' => 'date']],
            'columns' => ['uid'],
            'prefix' => 'day_',
        ];

        // 2026-11-15 12:00 UTC is 2026-11-16 02:00 in Pacific/Kiritimati (UTC+14)
        self::assertSame(['ids' => [1, 2], 'day_uid' => 1], $this->createSubject($configuration + ['timezone' => 'UTC'])->process(['ids' => [1, 2]]));
        self::assertSame(['ids' => [1, 2], 'day_uid' => 2], $this->createSubject($configuration + ['timezone' => 'Pacific/Kiritimati'])->process(['ids' => [1, 2]]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function removeProvider(): iterable
    {
        yield 'no row' => [['uid' => 99, 'news_title' => 'x', 'parent' => 1, 'other' => 2], ['uid' => 99, 'other' => 2]];
        yield 'empty field' => [['uid' => '', 'news_title' => 'x', 'other' => 2], ['uid' => '', 'other' => 2]];
        yield 'missing field' => [['other' => 2], ['other' => 2]];
        yield 'array for =' => [['uid' => [1], 'parent' => 1], ['uid' => [1]]];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $expected
     */
    #[DataProvider('removeProvider')]
    public function testRemovesTheFieldsOfColumns(array $record, array $expected): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => 'uid'],
            'columns' => ['title', ['column' => 'uid', 'field' => 'parent']],
            'prefix' => 'news_',
            'onMissing' => 'remove',
        ]);

        self::assertSame($expected, $subject->process($record));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function emptyListProvider(): iterable
    {
        yield 'empty array' => [[]];
        yield 'only empty items' => [[null, '']];
        yield 'nested array' => [[1, [2]]];
        yield 'float item' => [[1, 1.5]];
        yield 'empty string' => [''];
        yield 'boolean' => [true];
        yield 'float' => [1.5];
        yield 'no row' => [[98, 99]];
    }

    #[DataProvider('emptyListProvider')]
    public function testRemovesTheFieldOfMultiple(mixed $ids): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in']],
            'multiple' => ['field' => 'rows'],
            'onMissing' => 'remove',
        ]);

        self::assertSame(['ids' => $ids, 'title' => 'x'], $subject->process(['ids' => $ids, 'rows' => [['title' => 'old']], 'title' => 'x']));
    }

    public function testKeepsTheFieldOfMultipleWithoutRow(): void
    {
        $subject = $this->createSubject(['match' => ['uid' => ['field' => 'ids', 'op' => 'in']], 'multiple' => ['field' => 'rows']]);

        self::assertSame(['ids' => [99], 'rows' => 'old'], $subject->process(['ids' => [99], 'rows' => 'old']));
    }

    public function testFailsWithMultipleIfNoRowMatches(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => ['field' => 'ids', 'op' => 'in']],
            'multiple' => ['field' => 'rows'],
            'onMissing' => 'fail',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794700042);

        $subject->process(['ids' => [99]]);
    }

    public function testFailsIfTheListOfMatchIsEmpty(): void
    {
        $subject = $this->createSubject(['match' => ['uid' => ['field' => 'ids', 'op' => 'in']], 'onMissing' => 'fail']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1794700041);

        $subject->process(['ids' => []]);
    }

    public function testFindsTheParentOfATranslationInATask(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'parent', 'prefix' => 'news_']],
            'values' => ['sys_language_uid' => 0, 'deleted' => 0, 'hidden' => 0],
            'filter' => ['all' => [
                ['field' => 'starttime', 'op' => '<=', 'value' => ['date' => 'P0D']],
                ['any' => [
                    ['field' => 'endtime', 'op' => '=', 'value' => 0],
                    ['field' => 'endtime', 'op' => '>', 'value' => ['date' => 'P0D']],
                ]],
            ]],
            'columns' => [['column' => 'uid', 'field' => 'l10n_parent']],
            'onMissing' => 'remove',
        ]);
        $task = new TransferTask();
        $task->setIdentifier('translations');
        $task->setSource(new ArraySource([
            ['id' => 'a', 'parent' => 1],
            ['id' => 'b', 'parent' => 2, 'l10n_parent' => 0],
            ['id' => 'c', 'parent' => 3],
            ['id' => 'd', 'parent' => 4],
            ['id' => 'e', 'parent' => 5],
            ['id' => 'f', 'parent' => 6],
            ['id' => 'g'],
        ]));
        $task->setTarget(new InMemoryTarget());
        $task->setPreProcessors([$subject]);

        $result = (new DataTransferProcessor())->process($task);

        self::assertSame([
            ['id' => 'a', 'parent' => 1, 'l10n_parent' => 1],
            ['id' => 'b', 'parent' => 2],
            ['id' => 'c', 'parent' => 3],
            ['id' => 'd', 'parent' => 4],
            ['id' => 'e', 'parent' => 5],
            ['id' => 'f', 'parent' => 6, 'l10n_parent' => 6],
            ['id' => 'g'],
        ], $result->toArray());
    }

    public function testUsesValueAndPrefixUnescapedAsLikePattern(): void
    {
        $connection = $this->connections->getConnection('legacy');
        $connection->executeStatement('CREATE TABLE codes (uid INTEGER, code TEXT)');
        foreach ([[1, 'news_1'], [2, 'newsA1'], [3, 'news_12'], [4, '50%']] as [$uid, $code]) {
            Queries::insert($connection, 'codes', ['uid' => $uid, 'code' => $code]);
        }
        $configuration = ['table' => 'codes', 'columns' => ['uid'], 'multiple' => ['field' => 'rows'], 'orderBy' => ['uid' => 'asc']];
        $prefixed = $this->createSubject(['match' => ['code' => ['field' => 'value', 'prefix' => 'news_', 'op' => 'like']]] + $configuration);
        $plain = $this->createSubject(['match' => ['code' => ['field' => 'value', 'op' => 'like']]] + $configuration);

        // "_" of the prefix matches any character
        self::assertSame([['uid' => 1], ['uid' => 2]], $prefixed->process(['value' => 1])['rows']);
        self::assertSame([['uid' => 1], ['uid' => 2], ['uid' => 3]], $prefixed->process(['value' => '1%'])['rows']);
        self::assertSame([['uid' => 4]], $plain->process(['value' => '5_%'])['rows']);
    }

    public function testNotInDoesNotMatchNull(): void
    {
        $connection = $this->connections->getConnection('legacy');
        $connection->executeStatement('CREATE TABLE kinds (uid INTEGER, kind TEXT)');
        foreach ([[1, 'a'], [2, null], [3, 'b']] as [$uid, $kind]) {
            Queries::insert($connection, 'kinds', ['uid' => $uid, 'kind' => $kind]);
        }
        $subject = $this->createSubject([
            'table' => 'kinds',
            'match' => ['kind' => ['field' => 'kinds', 'op' => 'notIn']],
            'columns' => ['uid'],
            'multiple' => ['field' => 'rows'],
        ]);

        self::assertSame([['uid' => 3]], $subject->process(['kinds' => ['a']])['rows']);
    }

    public function testAppliesExistsOnARelatedTable(): void
    {
        $connection = $this->connections->getConnection('legacy');
        // "group" is a reserved word and needs quoting
        $connection->executeStatement('CREATE TABLE news_tag (news INTEGER, tag TEXT, "group" TEXT)');
        foreach ([[1, 'harbour', 'a'], [3, 'harbour', 'b'], [6, 'festival', 'a']] as [$news, $tag, $group]) {
            Queries::insert($connection, 'news_tag', ['news' => $news, 'tag' => $tag, 'group' => $group]);
        }
        $subject = $this->createSubject([
            'match' => ['sys_language_uid' => 'language'],
            'filter' => ['exists' => ['table' => 'news_tag', 'match' => ['news' => 'uid'], 'filter' => ['all' => [
                ['field' => 'tag', 'op' => '=', 'value' => 'harbour'],
                ['field' => 'group', 'op' => 'in', 'value' => ['a', 'c']],
            ]]]],
            'multiple' => ['field' => 'rows'],
        ]);

        self::assertSame([['title' => 'Visible']], $subject->process(['language' => 0])['rows']);
    }

    public function testKeepsOrderWithPrefixDuplicatesAndFilter(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'ids', 'prefix' => 'news_', 'op' => 'in', 'keepOrder' => true]],
            'filter' => ['field' => 'title', 'op' => '<>', 'value' => 'Translation'],
            'multiple' => ['field' => 'rows'],
        ]);

        self::assertSame([['title' => 'Running'], ['title' => 'Visible']], $subject->process(['ids' => ['6', 1, '6']])['rows']);
    }

    public function testWritesAColumnIntoSeveralFields(): void
    {
        $subject = $this->createSubject([
            'match' => ['import_id' => ['field' => 'parent', 'prefix' => 'news_']],
            'values' => ['sys_language_uid' => 0],
            'columns' => ['title', ['column' => 'uid', 'field' => 'l10n_parent'], ['column' => 'uid', 'field' => 'l10n_source'], ['column' => 'TITLE', 'field' => 'label']],
        ]);

        self::assertSame(
            ['parent' => 6, 'title' => 'Running', 'l10n_parent' => 6, 'l10n_source' => 6, 'label' => 'Running'],
            $subject->process(['parent' => 6])
        );
    }

    public function testRemovesAFieldOfColumnsWithTheNameOfAMatchField(): void
    {
        $subject = $this->createSubject([
            'match' => ['uid' => 'parent'],
            'columns' => [['column' => 'uid', 'field' => 'parent']],
            'onMissing' => 'remove',
        ]);

        self::assertSame(['parent' => 2], $subject->process(['parent' => '2']));
        self::assertSame(['title' => 'x'], $subject->process(['parent' => 99, 'title' => 'x']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        $valid = ['table' => 'news', 'match' => ['uid' => 'uid'], 'columns' => ['title']];

        yield 'match entry not a map or string' => [['match' => ['uid' => 1]] + $valid];
        yield 'match entry without field' => [['match' => ['uid' => ['op' => 'in']]] + $valid];
        yield 'match entry with empty field' => [['match' => ['uid' => ['field' => '']]] + $valid];
        yield 'match entry with unknown key' => [['match' => ['uid' => ['field' => 'id', 'value' => 1]]] + $valid];
        yield 'match entry with prefix not a string' => [['match' => ['uid' => ['field' => 'id', 'prefix' => 1]]] + $valid];
        yield 'match entry with unknown operator' => [['match' => ['uid' => ['field' => 'id', 'op' => 'isNull']]] + $valid];
        yield 'match entry with operator in upper case' => [['match' => ['uid' => ['field' => 'id', 'op' => 'LIKE']]] + $valid];
        yield 'keepOrder not a boolean' => [['match' => ['uid' => ['field' => 'id', 'op' => 'in', 'keepOrder' => 1]]] + $valid];
        yield 'keepOrder without in' => [['match' => ['uid' => ['field' => 'id', 'op' => 'notIn', 'keepOrder' => true]]] + $valid];
        yield 'keepOrder twice' => [['match' => [
            'uid' => ['field' => 'a', 'op' => 'in', 'keepOrder' => true],
            'pid' => ['field' => 'b', 'op' => 'in', 'keepOrder' => true],
        ]] + $valid];
        yield 'invalid filter' => [['filter' => ['field' => 'uid', 'op' => 'between', 'value' => 1]] + $valid];
        yield 'filter not a map' => [['filter' => 'uid > 1'] + $valid];
        yield 'unknown timezone' => [['timezone' => 'Mars/Olympus'] + $valid];
        yield 'column map without field' => [['columns' => [['column' => 'uid']]] + $valid];
        yield 'column map with unknown key' => [['columns' => [['column' => 'uid', 'field' => 'a', 'prefix' => 'b']]] + $valid];
        yield 'column map with empty field' => [['columns' => [['column' => 'uid', 'field' => '']]] + $valid];
        yield 'column map with invalid column' => [['columns' => [['column' => 'a b', 'field' => 'a']]] + $valid];
        yield 'column map with field not a string' => [['columns' => [['column' => 'uid', 'field' => 1]]] + $valid];
        yield 'column name twice next to a map' => [['columns' => ['uid', ['column' => 'pid', 'field' => 'a'], 'UID']] + $valid];
        yield 'field twice' => [['columns' => [['column' => 'uid', 'field' => 'a'], ['column' => 'pid', 'field' => 'a']]] + $valid];
        yield 'field of a map equal to prefix + column' => [['columns' => ['title', ['column' => 'uid', 'field' => 'news_title']], 'prefix' => 'news_'] + $valid];
        yield 'multiple not a map' => [['multiple' => true] + $valid];
        yield 'multiple without field' => [['multiple' => ['limit' => 1]] + $valid];
        yield 'multiple with empty field' => [['multiple' => ['field' => '']] + $valid];
        yield 'multiple with limit 0' => [['multiple' => ['field' => 'rows', 'limit' => 0]] + $valid];
        yield 'multiple with limit as string' => [['multiple' => ['field' => 'rows', 'limit' => '2']] + $valid];
        yield 'multiple with unknown key' => [['multiple' => ['field' => 'rows', 'keepOrder' => true]] + $valid];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidConfigurationProvider')]
    public function testRejectsInvalidConfiguration(array $configuration): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(1451659793);

        (new LookupPreProcessor($this->connections))->setConfiguration($configuration);
    }
}
