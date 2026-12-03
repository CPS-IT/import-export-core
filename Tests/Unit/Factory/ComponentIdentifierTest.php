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

namespace CPSIT\ImportExportCore\Tests\Unit\Factory;

use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Factory\ComponentIdentifier;
use CPSIT\ImportExportCore\Factory\ComponentRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComponentIdentifierTest extends TestCase
{
    /**
     * @return array<string, array{string, ComponentRole, string|null, string, int}>
     */
    public static function validProvider(): array
    {
        return [
            'core' => ['processor.set-values@1', ComponentRole::PreProcessor, null, 'set-values', 1],
            'single word' => ['source.csv@1', ComponentRole::Source, null, 'csv', 1],
            'digits in name' => ['post-processor.l10n-parent@1', ComponentRole::PostProcessor, null, 'l10n-parent', 1],
            'name starting with digit' => ['target.3d-model@2', ComponentRole::Target, null, '3d-model', 2],
            'third party' => ['finisher.acme.send-mail@1', ComponentRole::Finisher, 'acme', 'send-mail', 1],
            'vendor with hyphen' => ['filter.acme-corp.only-new@3', ComponentRole::Filter, 'acme-corp', 'only-new', 3],
            'initializer' => ['initializer.truncate-tables@1', ComponentRole::Initializer, null, 'truncate-tables', 1],
            'converter' => ['converter.domain-object@1', ComponentRole::Converter, null, 'domain-object', 1],
            'multi-digit major' => ['source.database@10', ComponentRole::Source, null, 'database', 10],
            'largest major' => ['source.database@999999999', ComponentRole::Source, null, 'database', 999999999],
        ];
    }

    #[DataProvider('validProvider')]
    public function testParsesValidIdentifier(string $value, ComponentRole $role, ?string $vendor, string $name, int $major): void
    {
        $identifier = ComponentIdentifier::fromString($value);

        self::assertSame($role, $identifier->role);
        self::assertSame($vendor, $identifier->vendor);
        self::assertSame($name, $identifier->name);
        self::assertSame($major, $identifier->major);
        self::assertSame($value, $identifier->toString());
        self::assertSame($value, (string)$identifier);
        self::assertTrue(ComponentIdentifier::isValid($value));
        self::assertTrue(ComponentIdentifier::looksLikeIdentifier($value));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'empty' => [''],
            'without major' => ['processor.set-values'],
            'empty major' => ['processor.set-values@'],
            'major zero' => ['processor.set-values@0'],
            'leading zero' => ['processor.set-values@01'],
            'major too long' => ['processor.set-values@1000000000'],
            'minor version' => ['processor.set-values@1.2'],
            'unknown role' => ['preprocessor.set-values@1'],
            'role in camel case' => ['postProcessor.set-values@1'],
            'role only' => ['processor@1'],
            'empty name' => ['processor.@1'],
            'upper case' => ['processor.Set-Values@1'],
            'underscore' => ['processor.set_values@1'],
            'leading hyphen' => ['processor.-set-values@1'],
            'trailing hyphen' => ['processor.set-values-@1'],
            'double hyphen' => ['processor.set--values@1'],
            'four segments' => ['processor.acme.tools.set-values@1'],
            'empty vendor' => ['processor..set-values@1'],
            'backslash' => ['processor.acme\\set-values@1'],
            'class name' => ['Vendor\\Package\\SetValues'],
            'whitespace' => ['processor.set-values@1 '],
            'trailing newline' => ["processor.set-values@1\n"],
            'non-ascii' => ['processor.größe@1'],
            'two at signs' => ['processor.set-values@1@2'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsInvalidIdentifier(string $value): void
    {
        self::assertFalse(ComponentIdentifier::isValid($value));
        self::assertNull(ComponentIdentifier::tryFromString($value));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentIdentifier::INVALID_IDENTIFIER_EXCEPTION_CODE);

        ComponentIdentifier::fromString($value);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function looksLikeIdentifierProvider(): array
    {
        return [
            'valid identifier' => ['processor.set-values@1', true],
            'role prefix without major' => ['processor.set-values', true],
            'at sign' => ['setValues@1', true],
            'free-form name' => ['mapFields', false],
            'free-form name with dot' => ['my.processor', false],
            'class name' => ['Vendor\\Package\\SetValues', false],
            'class name with at sign' => ['Vendor\\Package@1', false],
            'role without dot' => ['processorSetValues', false],
        ];
    }

    #[DataProvider('looksLikeIdentifierProvider')]
    public function testTellsIfValueLooksLikeIdentifier(string $value, bool $expected): void
    {
        self::assertSame($expected, ComponentIdentifier::looksLikeIdentifier($value));
    }
}
