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

namespace CPSIT\ImportExportCore\Tests\Unit\Processor;

use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Processor\NotEmptyFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotEmptyFilterTest extends TestCase
{
    /**
     * @param array<string, mixed> $configuration
     */
    private static function createSubject(array $configuration = ['fields' => ['uid_local', 'uid_foreign']]): NotEmptyFilter
    {
        $subject = new NotEmptyFilter();
        $subject->setConfiguration($configuration);

        return $subject;
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function emptyValueProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'integer zero' => [0];
        yield 'string zero' => ['0'];
        yield 'empty array' => [[]];
    }

    #[DataProvider('emptyValueProvider')]
    public function testRejectsRecordWithEmptyField(mixed $value): void
    {
        self::assertFalse(self::createSubject()->acceptsProcessed(['uid_local' => 1, 'uid_foreign' => $value], []));
    }

    public function testRejectsRecordWithMissingField(): void
    {
        self::assertFalse(self::createSubject()->acceptsProcessed(['uid_local' => 1], []));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonEmptyValueProvider(): iterable
    {
        yield 'integer' => [7];
        yield 'string' => ['7'];
        yield 'list' => [[7]];
        yield 'whitespace' => [' '];
        yield 'false' => [false];
        yield 'float zero' => [0.0];
        yield 'string zero with space' => ['0 '];
    }

    #[DataProvider('nonEmptyValueProvider')]
    public function testAcceptsRecordWithNonEmptyFields(mixed $value): void
    {
        self::assertTrue(self::createSubject()->acceptsProcessed(['uid_local' => 1, 'uid_foreign' => $value], []));
    }

    public function testChecksEveryConfiguredField(): void
    {
        $subject = self::createSubject(['fields' => 'a, b, c']);

        self::assertTrue($subject->acceptsProcessed(['a' => 1, 'b' => 2, 'c' => 3], []));
        self::assertFalse($subject->acceptsProcessed(['a' => '', 'b' => 2, 'c' => 3], []));
        self::assertFalse($subject->acceptsProcessed(['a' => 1, 'b' => 2, 'c' => null], []));
    }

    public function testIgnoresFieldsThatAreNotConfigured(): void
    {
        self::assertTrue(self::createSubject()->acceptsProcessed(['uid_local' => 1, 'uid_foreign' => 2, 'title' => ''], []));
    }

    public function testChecksThePreProcessedRecordOnly(): void
    {
        $subject = self::createSubject();

        self::assertFalse($subject->acceptsProcessed(['uid_local' => 1, 'uid_foreign' => ''], ['uid_local' => 1, 'uid_foreign' => 5]));
        self::assertTrue($subject->acceptsProcessed(['uid_local' => 1, 'uid_foreign' => 2], ['uid_local' => '', 'uid_foreign' => '']));
    }

    public function testAcceptsChecksTheRecord(): void
    {
        $subject = self::createSubject();

        self::assertTrue($subject->accepts(['uid_local' => 1, 'uid_foreign' => 2]));
        self::assertFalse($subject->accepts(['uid_local' => 1, 'uid_foreign' => 0]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        yield 'empty' => [[]];
        yield 'fields empty string' => [['fields' => '']];
        yield 'fields only separators' => [['fields' => ' , ']];
        yield 'fields empty list' => [['fields' => []]];
        yield 'fields no list' => [['fields' => ['a' => 'b']]];
        yield 'fields not strings' => [['fields' => [1, 2]]];
        yield 'fields integer' => [['fields' => 1]];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidConfigurationProvider')]
    public function testRejectsInvalidConfiguration(array $configuration): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new NotEmptyFilter())->setConfiguration($configuration);
    }
}
