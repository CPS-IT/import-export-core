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

use CPSIT\ImportExportCore\Build\Documentation\ComponentPageGenerator;
use CPSIT\ImportExportCore\Build\Documentation\SchemaOptionRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComponentPageGeneratorTest extends TestCase
{
    private ComponentPageGenerator $subject;

    protected function setUp(): void
    {
        $this->subject = new ComponentPageGenerator(new SchemaOptionRenderer(__DIR__ . '/Fixtures/Schema'));
    }

    public function testFindsPagesExceptReadme(): void
    {
        $directory = __DIR__ . '/Fixtures/Pages';

        self::assertSame(
            [$directory . '/First.md', $directory . '/Sub/Second.md'],
            $this->subject->findPages($directory)
        );
    }

    public function testFillsBlockAndKeepsTheRestOfThePage(): void
    {
        $page = <<<'MD'
            # Valid

            ## Options

            <!-- generated:options processor.acme.valid@2 -->
            | outdated | table |
            <!-- /generated:options -->

            Hand-written text.

            MD;

        self::assertSame(
            <<<'MD'
                # Valid

                ## Options

                <!-- generated:options processor.acme.valid@2 -->

                - `field` (string, required): The field to set.

                <!-- /generated:options -->

                Hand-written text.

                MD,
            $this->subject->generate($page)
        );
    }

    public function testFillsEmptyBlocksAndNormalizesMarkers(): void
    {
        $page = "<!--generated:options  processor.acme.valid@2-->\n<!-- /generated:options -->\n"
            . "text\n<!-- generated:options source.acme.nothing@1 -->\n<!--/generated:options-->";

        self::assertSame(
            "<!-- generated:options processor.acme.valid@2 -->\n\n- `field` (string, required): The field to set.\n\n<!-- /generated:options -->\n"
            . "text\n<!-- generated:options source.acme.nothing@1 -->\n\nNone.\n\n<!-- /generated:options -->",
            $this->subject->generate($page)
        );
    }

    public function testGeneratedPageIsCurrent(): void
    {
        $page = $this->subject->generate("# Valid\n\n<!-- generated:options processor.acme.valid@2 -->\n<!-- /generated:options -->\n");

        self::assertSame($page, $this->subject->generate($page));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPages(): array
    {
        return [
            'no block' => ["# Page\n\nText.\n", 'no block <!-- generated:options <identifier> -->'],
            'no identifier' => ["<!-- generated:options -->\n<!-- /generated:options -->\n", 'line 1: block without identifier'],
            'unknown identifier' => ["x\n<!-- generated:options processor.acme.missing@1 -->\n<!-- /generated:options -->\n", 'line 2: no schema components/processor.acme.missing@1.base.json'],
            'not closed' => ["<!-- generated:options processor.acme.valid@2 -->\nText.\n", 'block of processor.acme.valid@2 is not closed'],
            'nested' => ["<!-- generated:options processor.acme.valid@2 -->\n<!-- generated:options processor.acme.valid@2 -->\n<!-- /generated:options -->\n", 'line 2: block in a block'],
            'end without begin' => ["Text.\n<!-- /generated:options -->\n", 'line 2: end of a block that was not opened'],
        ];
    }

    #[DataProvider('invalidPages')]
    public function testRejectsInvalidPage(string $page, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        $this->subject->generate($page);
    }
}
