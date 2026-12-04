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

use CPSIT\ImportExportCore\Build\Documentation\SchemaOptionRenderer;
use PHPUnit\Framework\TestCase;

class SchemaOptionRendererTest extends TestCase
{
    private SchemaOptionRenderer $subject;

    protected function setUp(): void
    {
        $this->subject = new SchemaOptionRenderer(__DIR__ . '/Fixtures/Schema');
    }

    public function testHasSchema(): void
    {
        self::assertTrue($this->subject->hasSchema('processor.acme.everything@1'));
        self::assertFalse($this->subject->hasSchema('processor.acme.missing@1'));
    }

    public function testRendersOptions(): void
    {
        self::assertSame(
            <<<'MD'
                - `file` (string): Location of the file.
                - `url` (string): URL of the file, e.g. over HTTPS.
                - `mode` (string, default `fast`): Speed. Values: `fast`, `slow`.
                - `limit` (integer or null, default `10`, minimum 1, maximum 100): Example: `5`.
                - `keys` (list of strings, default `[]`, at least 2 items, at most 5 items)
                - `rules` (list of maps, required): The rules.
                  - `rule` (string, required): Type of the rule. Values: `copy`, `drop`.
                  - with `rule: copy`: Copies `from` into `field`.
                    - `field` (string, required)
                    - `from` (string, required, not empty)
                    - `when` (map): A condition.
                      - map with `field` and `equals`: The field has the value.
                        - `field` (string, required)
                        - `equals` (string or number, required)
                      - map with `not`: The condition does not apply.
                        - `not` (map, required): A condition.
                  - with `rule: drop`: Removes `field`.
                    - `field` (string)
                    - `when` (map): A condition.
                - `fields` (map, not empty): Field => condition.
                - `tree` (map, exactly 2 keys): A tree of labels.
                  - any key except the ones below (string or map)
                    - string: A leaf.
                    - map: Label => node.
                  - `label` (string, at least 2 characters, at most 40 characters): Label of the tree.
                  - `code` (string, exactly 1 character)
                  - `children` (string or map): Node for every child.
                - `disable` (boolean or map): Disables the component.

                Exactly one of `file` and `url` is required.
                MD,
            implode("\n", $this->subject->renderOptions('processor.acme.everything@1'))
        );
    }

    public function testRendersNoneWithoutOptions(): void
    {
        self::assertSame(['none.'], $this->subject->renderOptions('source.acme.nothing@1'));
    }

    public function testRendersExamplesAsComponentEntries(): void
    {
        self::assertSame(
            <<<'MD'
                ```yaml
                component: processor.acme.everything@1
                config:
                  file: data.xml
                  rules:
                    - rule: copy
                      field: title
                      from: name
                  fields: {}
                ```
                MD,
            implode("\n", $this->subject->renderExamples('processor.acme.everything@1'))
        );
        self::assertSame([], $this->subject->renderExamples('source.acme.nothing@1'));
    }

    public function testThrowsExceptionForUnresolvedReference(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionCode(1795400102);

        $this->subject->renderOptions('processor.acme.broken@1');
    }

    public function testThrowsExceptionForMissingSchema(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionCode(1795400101);

        $this->subject->renderOptions('processor.acme.missing@1');
    }
}
