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

namespace CPSIT\ImportExportCore\Tests\Unit\Schema;

use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Schema\ComponentSchemaRegistry;
use PHPUnit\Framework\TestCase;

class ComponentSchemaRegistryTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/Fixtures/ThirdParty';

    public function testRegistersTheSchemasOfTheCore(): void
    {
        $subject = new ComponentSchemaRegistry();

        self::assertSame('urn:cpsit:import-export:component:processor.set-values@1', $subject->schemaIdOf('processor.set-values@1'));
        self::assertArrayHasKey('urn:cpsit:import-export:common:v1', $subject->getFiles());
        self::assertArrayHasKey('urn:cpsit:import-export:component:processor.set-values@1.base', $subject->getFiles());
    }

    public function testBaseSchemaIsNotTheSchemaOfAnIdentifier(): void
    {
        $subject = new ComponentSchemaRegistry();

        self::assertNull($subject->schemaIdOf('processor.set-values@1.base'));
    }

    public function testWithoutCoreSchemasNothingIsRegistered(): void
    {
        $subject = new ComponentSchemaRegistry(false);

        self::assertSame([], $subject->getFiles());
        self::assertNull($subject->schemaIdOf('processor.set-values@1'));
    }

    public function testUnknownIdentifierHasNoSchema(): void
    {
        self::assertNull((new ComponentSchemaRegistry())->schemaIdOf('processor.acme.unknown@1'));
    }

    public function testAddComponentSchemaMapsTheIdentifierToTheIdOfTheFile(): void
    {
        $subject = new ComponentSchemaRegistry(false);
        $subject->addFile(self::FIXTURES . '/common.json');
        $subject->addComponentSchema('processor.acme.label@1', self::FIXTURES . '/label.json');

        self::assertSame('urn:acme:component:processor.acme.label@1', $subject->schemaIdOf('processor.acme.label@1'));
        self::assertSame(
            ['urn:acme:common' => self::FIXTURES . '/common.json', 'urn:acme:component:processor.acme.label@1' => self::FIXTURES . '/label.json'],
            $subject->getFiles()
        );
    }

    public function testDirectoryRegistersAllFilesByTheirId(): void
    {
        $subject = new ComponentSchemaRegistry(false);
        $subject->addDirectory(self::FIXTURES);

        self::assertSame(
            ['urn:acme:common', 'urn:acme:component:processor.acme.label@1', 'urn:acme:component:processor.set-values@1'],
            array_keys($subject->getFiles())
        );
        // only $ids of the core URN scheme name an identifier
        self::assertNull($subject->schemaIdOf('processor.acme.label@1'));
    }

    public function testSetComponentSchemaReplacesTheSchemaOfACoreIdentifier(): void
    {
        $subject = new ComponentSchemaRegistry();
        $subject->addFile(self::FIXTURES . '/set-values-wrapper.json');
        $subject->setComponentSchema('processor.set-values@1', 'urn:acme:component:processor.set-values@1');

        self::assertSame('urn:acme:component:processor.set-values@1', $subject->schemaIdOf('processor.set-values@1'));
    }

    public function testMissingDirectoryThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentSchemaRegistry::MISSING_DIRECTORY_EXCEPTION_CODE);

        (new ComponentSchemaRegistry(false))->addDirectory(__DIR__ . '/Fixtures/missing');
    }

    public function testMissingFileThrowsWhenSchemasAreRead(): void
    {
        $subject = new ComponentSchemaRegistry(false);
        $subject->addFile(__DIR__ . '/Fixtures/missing.json');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentSchemaRegistry::INVALID_SCHEMA_FILE_EXCEPTION_CODE);

        $subject->getFiles();
    }

    public function testFileWithoutIdThrows(): void
    {
        $subject = new ComponentSchemaRegistry(false);
        $subject->addDirectory(__DIR__ . '/Fixtures/Invalid');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(ComponentSchemaRegistry::INVALID_SCHEMA_FILE_EXCEPTION_CODE);

        $subject->schemaIdOf('processor.set-values@1');
    }
}
