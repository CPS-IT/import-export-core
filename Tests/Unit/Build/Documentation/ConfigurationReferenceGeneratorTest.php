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

namespace CPSIT\ImportExportCore\Tests\Unit\Build\Documentation;

use CPSIT\ImportExportCore\Build\Documentation\ConfigurationReferenceGenerator;
use CPSIT\ImportExportCore\Build\Documentation\DocblockParser;
use CPSIT\ImportExportCore\Build\Documentation\SchemaOptionRenderer;
use CPSIT\ImportExportCore\Dbal\DataSourceDBAL;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyPreProcessorAdapter;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\AbstractPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\InvalidPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\NoComponent;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\Sub\SourceWithoutOptions;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\UndocumentedPreProcessor;
use CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\ValidPreProcessor;
use PHPUnit\Framework\TestCase;

class ConfigurationReferenceGeneratorTest extends TestCase
{
    private ConfigurationReferenceGenerator $subject;

    protected function setUp(): void
    {
        $this->subject = new ConfigurationReferenceGenerator(
            new DocblockParser(),
            new SchemaOptionRenderer(__DIR__ . '/Fixtures/Schema'),
        );
    }

    public function testFindsInstantiableComponents(): void
    {
        self::assertSame(
            [
                InvalidPreProcessor::class,
                SourceWithoutOptions::class,
                UndocumentedPreProcessor::class,
                ValidPreProcessor::class,
            ],
            $this->subject->findComponents(__DIR__ . '/Fixtures', 'CPSIT\\ImportExportCore\\Tests\\Unit\\Build\\Documentation\\Fixtures')
        );
    }

    public function testIsComponent(): void
    {
        self::assertTrue($this->subject->isComponent(DataSourceDBAL::class));
        self::assertFalse($this->subject->isComponent(AbstractPreProcessor::class));
        self::assertFalse($this->subject->isComponent(NoComponent::class));
        self::assertFalse($this->subject->isComponent(LegacyPreProcessorAdapter::class));
    }

    public function testGeneratesSectionsInOrderOfProcessing(): void
    {
        $reference = $this->subject->generate([ValidPreProcessor::class, NoComponent::class, SourceWithoutOptions::class]);

        self::assertStringStartsWith("# Configuration of components\n", $reference);
        self::assertStringContainsString(
            <<<'MD'
                ## Data sources

                Key in the task: `source`

                ### SourceWithoutOptions

                `CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\Sub\SourceWithoutOptions`

                Identifier: `source.acme.nothing@1` (deprecated)

                Reads nothing.

                Options (schema `source.acme.nothing@1`):

                none.

                ## Pre-processors

                Key in the task: `preProcessors`

                ### ValidPreProcessor

                `CPSIT\ImportExportCore\Tests\Unit\Build\Documentation\Fixtures\ValidPreProcessor`

                Identifiers: `processor.acme.valid@1` (deprecated, use `processor.acme.valid@2`), `processor.acme.valid@2`

                Sets a value.

                Options (schema `processor.acme.valid@2`):

                - `field` (string, required): The field to set.

                Examples:

                ```yaml
                component: processor.acme.valid@2
                config:
                  field: title
                ```

                MD,
            $reference
        );
        self::assertStringNotContainsString('NoComponent', $reference);
    }

    public function testTakesOptionsFromFirstIdentifierThatIsNotDeprecated(): void
    {
        self::assertStringContainsString(
            'Options (schema `processor.acme.valid@2`):',
            $this->subject->generate([ValidPreProcessor::class])
        );
    }

    public function testTakesOptionsFromFirstIdentifierIfAllAreDeprecated(): void
    {
        self::assertStringContainsString(
            'Options (schema `source.acme.nothing@1`):',
            $this->subject->generate([SourceWithoutOptions::class])
        );
    }

    public function testThrowsExceptionForInvalidComponents(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1795017601);
        $this->expectExceptionMessage(
            InvalidPreProcessor::class . ': configuration section in the docblock, describe the options in the schema' . \PHP_EOL
            . InvalidPreProcessor::class . ': no #[AsComponent] attribute' . \PHP_EOL
            . UndocumentedPreProcessor::class . ': no schema components/processor.acme.undocumented@1.base.json'
        );

        $this->subject->generate([InvalidPreProcessor::class, ValidPreProcessor::class, UndocumentedPreProcessor::class]);
    }
}
