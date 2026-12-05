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

use CPSIT\ImportExportCore\Dbal\Identifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IdentifierTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function validColumnProvider(): array
    {
        return [
            'lowercase' => ['uid'],
            'underscore and digits' => ['tx_ext_field2'],
            'leading underscore' => ['_hidden'],
            'mixed case' => ['camelCase'],
        ];
    }

    #[DataProvider('validColumnProvider')]
    public function testIsColumnAcceptsValidName(string $name): void
    {
        self::assertTrue(Identifier::isColumn($name));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidColumnProvider(): array
    {
        return [
            'empty' => [''],
            'leading digit' => ['1uid'],
            'hyphen' => ['my-field'],
            'space' => ['my field'],
            'qualified' => ['pages.uid'],
            'trailing newline' => ["uid\n"],
            'leading newline' => ["\nuid"],
            'trailing carriage return and newline' => ["uid\r\n"],
            'not a string' => [42],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidColumnProvider')]
    public function testIsColumnRejectsInvalidName(mixed $name): void
    {
        self::assertFalse(Identifier::isColumn($name));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validTableProvider(): array
    {
        return [
            'plain' => ['pages'],
            'with schema' => ['public.pages'],
            'underscore and digits' => ['tx_ext_domain_model_item2'],
        ];
    }

    #[DataProvider('validTableProvider')]
    public function testIsTableAcceptsValidName(string $name): void
    {
        self::assertTrue(Identifier::isTable($name));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidTableProvider(): array
    {
        return [
            'empty' => [''],
            'leading digit' => ['1pages'],
            'two dots' => ['a.b.c'],
            'trailing dot' => ['pages.'],
            'hyphen' => ['my-table'],
            'trailing newline' => ["pages\n"],
            'trailing newline with schema' => ["public.pages\n"],
            'not a string' => [42],
        ];
    }

    #[DataProvider('invalidTableProvider')]
    public function testIsTableRejectsInvalidName(mixed $name): void
    {
        self::assertFalse(Identifier::isTable($name));
    }
}
