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

use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Schema\ComponentSchemaRegistry;
use CPSIT\ImportExportCore\Schema\ConfigurationViolation;
use CPSIT\ImportExportCore\Schema\JsonSchemaConfigurationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The configurations come as PHP arrays, as read from YAML at runtime.
 */
class JsonSchemaConfigurationValidatorTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/Fixtures/ThirdParty';

    private static ?JsonSchemaConfigurationValidator $validator = null;

    /**
     * Examples of the base schemas of the core, decoded as PHP arrays
     *
     * @return iterable<string, array{string, array<array-key, mixed>}>
     */
    public static function exampleProvider(): iterable
    {
        foreach (glob(ComponentSchemaRegistry::CORE_SCHEMA_DIRECTORY . '/components/*.base.json') ?: [] as $file) {
            $schema = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($schema);
            $identifier = basename($file, '.base.json');
            self::assertIsArray($schema['examples']);
            foreach ($schema['examples'] as $index => $example) {
                self::assertIsArray($example);
                yield $identifier . ' ' . $index => [$identifier, $example];
            }
        }
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    #[DataProvider('exampleProvider')]
    public function testExamplesOfTheSchemasAreValidAsArrays(string $identifier, array $configuration): void
    {
        self::assertSame([], self::validator()->validate($identifier, $configuration));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        return ComponentSchemaTest::invalidConfigurationProvider();
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfigurationsAreRejectedAsArrays(string $identifier, string $configuration): void
    {
        $data = json_decode($configuration, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        self::assertNotSame([], self::validator()->validate($identifier, $data));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validConfigurationProvider(): iterable
    {
        return ComponentSchemaTest::validConfigurationProvider();
    }

    #[DataProvider('validConfigurationProvider')]
    public function testValidConfigurationsAreAcceptedAsArrays(string $identifier, string $configuration): void
    {
        $data = json_decode($configuration, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        self::assertSame([], self::validator()->validate($identifier, $data));
    }

    public function testOnlyEmptyArraysRejectedInBothReadingsAreReported(): void
    {
        self::assertEquals(
            [new ConfigurationViolation('where.uid', 'The data (array) must match the type: string, number, boolean, null; Array should have at least 1 items, 0 found')],
            self::validator()->validate('source.database@1', ['table' => 'pages', 'fields' => [], 'where' => ['uid' => []]])
        );
    }

    public function testEmptyArrayRejectedInBothReadingsIsReportedAsMapIfOnlyTheListHasTheWrongType(): void
    {
        self::assertEquals(
            [new ConfigurationViolation('values', 'Object must have at least 1 properties, 0 found')],
            self::validator()->validate('processor.set-values@1', ['values' => []])
        );
    }

    public function testEmptyOptionNameIsQuoted(): void
    {
        self::assertEquals(
            [new ConfigurationViolation('', 'Unknown option: ""')],
            self::validator()->validate('processor.set-values@1', ['values' => ['a' => 1], '' => 1])
        );
    }

    public function testSchemaIdThatIsNotRegisteredThrows(): void
    {
        $schemas = new ComponentSchemaRegistry(false);
        $schemas->setComponentSchema('processor.acme.label@1', 'urn:acme:component:missing');
        $subject = new JsonSchemaConfigurationValidator($schemas);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(JsonSchemaConfigurationValidator::INVALID_SCHEMA_EXCEPTION_CODE);

        $subject->validate('processor.acme.label@1', ['label' => 'Pages']);
    }

    public function testEmptyArrayIsAcceptedAsMap(): void
    {
        self::assertSame([], self::validator()->validate('processor.implode-array@1', ['fields' => ['keywords' => []]]));
    }

    public function testEmptyArrayIsAcceptedAsList(): void
    {
        self::assertSame([], self::validator()->validate('source.database@1', ['table' => 'pages', 'fields' => []]));
        self::assertSame([], self::validator()->validate('target.database@1', ['table' => 'pages', 'key' => []]));
    }

    public function testTopLevelNullCountsAsNotSet(): void
    {
        self::assertSame([], self::validator()->validate('source.database@1', ['table' => 'pages', 'filter' => null, 'timezone' => null, 'limit' => null]));
    }

    public function testNestedNullIsValidated(): void
    {
        self::assertSame([], self::validator()->validate('source.database@1', ['table' => 'pages', 'where' => ['deleted' => null]]));
        self::assertEquals(
            [new ConfigurationViolation('values.a', 'The data (array) must match the type: string, number, boolean, null')],
            self::validator()->validate('processor.set-values@1', ['values' => ['a' => [null]]])
        );
    }

    public function testRequiredOptionSetToNullIsMissing(): void
    {
        self::assertEquals(
            [new ConfigurationViolation('', 'The required properties (table) are missing')],
            self::validator()->validate('source.database@1', ['table' => null])
        );
    }

    public function testUnknownOptionsAreNamed(): void
    {
        self::assertEquals(
            [new ConfigurationViolation('', 'Unknown options: "valuez", "label"')],
            self::validator()->validate('processor.set-values@1', ['values' => ['a' => 1], 'valuez' => 2, 'label' => 'x'])
        );
    }

    public function testUnknownOptionsAreNamedNextToOtherErrors(): void
    {
        self::assertEquals(
            [
                new ConfigurationViolation('limit', 'Number must be greater than or equal to 1'),
                new ConfigurationViolation('', 'Unknown option: "tabel"'),
            ],
            self::validator()->validate('source.database@1', ['table' => 'pages', 'limit' => 0, 'tabel' => 'x'])
        );
    }

    public function testPathOfANestedOption(): void
    {
        $violations = self::validator()->validate('processor.value-rules@1', ['rules' => [['rule' => 'trim', 'field' => 'a', 'from' => 'b']]]);

        self::assertEquals([new ConfigurationViolation('rules.0', 'Additional object properties are not allowed: from')], $violations);
        self::assertSame('config.rules.0', $violations[0]->describePath());
    }

    public function testIdentifierWithoutSchemaIsNotValidated(): void
    {
        self::assertFalse(self::validator()->hasSchema('processor.acme.unknown@1'));
        self::assertSame([], self::validator()->validate('processor.acme.unknown@1', ['any' => 'thing']));
    }

    public function testSchemaOfAThirdPartyComponent(): void
    {
        $schemas = new ComponentSchemaRegistry(false);
        $schemas->addFile(self::FIXTURES . '/common.json');
        $schemas->addComponentSchema('processor.acme.label@1', self::FIXTURES . '/label.json');
        $subject = new JsonSchemaConfigurationValidator($schemas);

        self::assertTrue($subject->hasSchema('processor.acme.label@1'));
        self::assertSame([], $subject->validate('processor.acme.label@1', ['label' => 'Pages']));
        self::assertEquals(
            [new ConfigurationViolation('label', 'Minimum string length is 1, found 0')],
            $subject->validate('processor.acme.label@1', ['label' => ''])
        );
    }

    public function testWrapperReplacesTheSchemaOfACoreIdentifier(): void
    {
        $schemas = new ComponentSchemaRegistry();
        $schemas->addFile(self::FIXTURES . '/set-values-wrapper.json');
        $schemas->setComponentSchema('processor.set-values@1', 'urn:acme:component:processor.set-values@1');
        $subject = new JsonSchemaConfigurationValidator($schemas);

        self::assertSame([], $subject->validate('processor.set-values@1', ['values' => ['a' => 1], 'label' => 'x']));
        self::assertEquals(
            [new ConfigurationViolation('', 'Unknown option: "other"')],
            $subject->validate('processor.set-values@1', ['values' => ['a' => 1], 'other' => 'x'])
        );
    }

    public function testUnresolvableReferenceThrows(): void
    {
        $schemas = new ComponentSchemaRegistry(false);
        $schemas->addComponentSchema('processor.acme.label@1', self::FIXTURES . '/label.json');
        $subject = new JsonSchemaConfigurationValidator($schemas);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(JsonSchemaConfigurationValidator::INVALID_SCHEMA_EXCEPTION_CODE);

        $subject->validate('processor.acme.label@1', ['label' => 'Pages']);
    }

    private static function validator(): JsonSchemaConfigurationValidator
    {
        return self::$validator ??= new JsonSchemaConfigurationValidator();
    }
}
