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
use CPSIT\ImportExportCore\Dbal\RelationListPreProcessor;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor;
use CPSIT\ImportExportCore\State\IdMapping;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;

class RelationListPreProcessorTest extends TestCase
{
    use ConnectionFactoryTrait;

    private ConnectionRegistry $connections;

    protected function setUp(): void
    {
        $connection = self::createConnection();
        $connection->executeStatement('CREATE TABLE event_genre_mm (uid_local INTEGER, uid_foreign INTEGER, sorting INTEGER, fieldname TEXT)');
        foreach ([[1, 7, 2, 'genre'], [1, 5, 1, 'genre'], [1, 9, 3, 'other'], [2, 7, 1, 'genre']] as [$local, $foreign, $sorting, $fieldname]) {
            $connection->insert('event_genre_mm', ['uid_local' => $local, 'uid_foreign' => $foreign, 'sorting' => $sorting, 'fieldname' => $fieldname]);
        }
        $this->connections = new ConnectionRegistry(['legacy' => $connection]);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createSubject(array $configuration = []): RelationListPreProcessor
    {
        $subject = new RelationListPreProcessor($this->connections);
        $subject->setConfiguration($configuration + ['connection' => 'legacy', 'table' => 'event_genre_mm', 'targetField' => 'genre']);

        return $subject;
    }

    public function testSetsRelatedIdsInOrder(): void
    {
        self::assertSame(['uid' => 1, 'genre' => ['5', '7', '9']], $this->createSubject()->process(['uid' => 1]));
        self::assertSame(['uid' => 3, 'genre' => []], $this->createSubject()->process(['uid' => 3]));
    }

    public function testAppliesConditionsAndSeparator(): void
    {
        $subject = $this->createSubject(['where' => ['fieldname' => 'genre'], 'separator' => ',', 'sortField' => '']);

        self::assertSame(['uid' => 1, 'genre' => '5,7'], $subject->process(['uid' => 1]));
        self::assertSame(['genre' => ''], $subject->process([]));
    }

    public function testAppliesConditionOnForeignFieldWithOtherLocalField(): void
    {
        $subject = $this->createSubject(['localField' => 'uid_foreign', 'foreignField' => 'uid_local', 'where' => ['uid_local' => 1]]);

        self::assertSame(['uid' => 7, 'genre' => ['1']], $subject->process(['uid' => 7]));
    }

    public function testUsesOtherFields(): void
    {
        $subject = $this->createSubject(['idField' => 'id', 'localField' => 'uid_foreign', 'foreignField' => 'uid_local']);

        self::assertSame(['id' => 7, 'genre' => ['2', '1']], $subject->process(['id' => 7]));
    }

    public function testResolvesIdsWithIdMap(): void
    {
        $idMap = new InMemoryIdMap();
        $idMap->set(new IdMapping('genre', '5', '50'));
        $idMap->set(new IdMapping('genre', '7', '70'));
        $resolve = new ResolveReferencePreProcessor($idMap);
        $resolve->setConfiguration(['field' => 'genre', 'namespace' => 'genre', 'separator' => ',']);

        $record = $resolve->process($this->createSubject(['where' => ['fieldname' => 'genre'], 'separator' => ','])->process(['uid' => 1]));

        self::assertSame('50,70', $record['genre']);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function idBindingProvider(): iterable
    {
        yield 'leading zeros' => ['007', ['1']];
        yield 'integer without leading zeros' => ['7', ['2']];
        yield 'beyond PHP_INT_MAX' => ['99999999999999999999', ['4']];
        yield 'PHP_INT_MAX' => [(string)\PHP_INT_MAX, ['3']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('idBindingProvider')]
    public function testBindsIdAsIntegerOnlyIfItIsAnIntegerWithoutLeadingZeros(string $id, array $expected): void
    {
        $connection = $this->connections->getConnection('legacy');
        $connection->executeStatement('CREATE TABLE code_mm (code TEXT, uid_foreign INTEGER)');
        foreach ([['007', 1], ['7', 2], [(string)\PHP_INT_MAX, 3], ['99999999999999999999', 4]] as [$code, $foreign]) {
            $connection->insert('code_mm', ['code' => $code, 'uid_foreign' => $foreign]);
        }
        $subject = $this->createSubject(['table' => 'code_mm', 'idField' => 'code', 'localField' => 'code', 'sortField' => '']);

        self::assertSame(['code' => $id, 'genre' => $expected], $subject->process(['code' => $id]));
    }

    // PHPUnit lowers error_reporting while its error handler is active, so
    // Conditions::columnTypes() would pass the warning of the schema manager
    // for the column without type on to it instead of treating it as failure
    #[WithoutErrorHandler]
    public function testBindsNegativeIdAsString(): void
    {
        $connection = $this->connections->getConnection('legacy');
        // A column without type affinity compares a string and an integer as different values
        $connection->executeStatement('CREATE TABLE signed_mm (code, uid_foreign INTEGER)');
        $connection->insert('signed_mm', ['code' => '-5', 'uid_foreign' => 1], [ParameterType::STRING, ParameterType::INTEGER]);
        $connection->insert('signed_mm', ['code' => -5, 'uid_foreign' => 2], [ParameterType::INTEGER, ParameterType::INTEGER]);
        $subject = $this->createSubject(['table' => 'signed_mm', 'idField' => 'code', 'localField' => 'code', 'sortField' => '']);

        self::assertSame(['code' => '-5', 'genre' => ['1']], $subject->process(['code' => '-5']));
    }

    public function testAcceptsConditionOnColumnThatIsNotLocalField(): void
    {
        self::assertTrue(
            (new RelationListPreProcessor($this->connections))->isConfigurationValid(
                ['table' => 'mm', 'targetField' => 'genre', 'localField' => 'uid_foreign', 'where' => ['uid_local' => 1]]
            )
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        yield 'missing table' => [['targetField' => 'genre']];
        yield 'missing target field' => [['table' => 'mm']];
        yield 'invalid local field' => [['table' => 'mm', 'targetField' => 'genre', 'localField' => 'a b']];
        yield 'invalid sort field' => [['table' => 'mm', 'targetField' => 'genre', 'sortField' => 'x;']];
        yield 'invalid where' => [['table' => 'mm', 'targetField' => 'genre', 'where' => ['a b' => 1]]];
        yield 'condition on default local field' => [['table' => 'mm', 'targetField' => 'genre', 'where' => ['uid_local' => 1]]];
        yield 'condition on local field in other letter case' => [['table' => 'mm', 'targetField' => 'genre', 'where' => ['UID_LOCAL' => 1]]];
        yield 'condition on local field' => [['table' => 'mm', 'targetField' => 'genre', 'localField' => 'uid_foreign', 'where' => ['fieldname' => 'genre', 'uid_foreign' => null]]];
        yield 'empty separator' => [['table' => 'mm', 'targetField' => 'genre', 'separator' => '']];
        yield 'empty connection' => [['table' => 'mm', 'targetField' => 'genre', 'connection' => '']];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidConfigurationProvider')]
    public function testRejectsInvalidConfiguration(array $configuration): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new RelationListPreProcessor($this->connections))->setConfiguration($configuration);
    }
}
