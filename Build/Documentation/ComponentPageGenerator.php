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

namespace CPSIT\ImportExportCore\Build\Documentation;

/**
 * Fills the generated blocks of the hand-written component pages in
 * Documentation/Configuration/Components/ with the options rendered from the
 * schema of a component identifier:
 *
 *     <!-- generated:options processor.set-values@1 -->
 *     (replaced by `composer docs:reference`)
 *     <!-- /generated:options -->
 *
 * Everything outside the blocks is left as it is.
 */
final class ComponentPageGenerator
{
    private const BEGIN = '/^<!--\s*generated:options(?:\s+(\S*))?\s*-->\s*$/';
    private const END = '/^<!--\s*\/generated:options\s*-->\s*$/';
    private const FENCE = '/^ {0,3}(`{3,}|~{3,})/';

    public function __construct(
        private readonly SchemaOptionRenderer $schemas,
    ) {
    }

    /**
     * The component pages below a directory: all Markdown files except
     * `README.md`, sorted.
     *
     * @throws \UnexpectedValueException if the directory does not exist
     * @return list<string>
     */
    public function findPages(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new \UnexpectedValueException('No directory ' . $directory, 1795500105);
        }
        $pages = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'md' && $file->getFilename() !== 'README.md') {
                $pages[] = $file->getPathname();
            }
        }
        sort($pages);

        return $pages;
    }

    /**
     * The page with its blocks filled. Markers must start a line; inside
     * fenced code blocks they are text.
     *
     * @throws \UnexpectedValueException if the page has no block, a block is not closed, nested, closed without being opened or repeated, or names no or an unknown identifier
     */
    public function generate(string $content): string
    {
        $result = [];
        $identifier = null;
        $start = 0;
        $fence = null;
        $identifiers = [];
        foreach (explode("\n", $content) as $number => $line) {
            if ($identifier === null && preg_match(self::FENCE, $line, $matches) === 1) {
                $marker = $matches[1];
                if ($fence === null) {
                    $fence = $marker;
                } elseif ($marker[0] === $fence[0] && \strlen($marker) >= \strlen($fence) && trim(substr($line, (int)strpos($line, $marker) + \strlen($marker))) === '') {
                    $fence = null;
                }
                $result[] = $line;
                continue;
            }
            if ($fence !== null) {
                $result[] = $line;
                continue;
            }
            if (preg_match(self::BEGIN, $line, $matches) === 1) {
                if ($identifier !== null) {
                    throw $this->error('block in a block', $number);
                }
                $identifier = $matches[1] ?? '';
                if ($identifier === '') {
                    throw $this->error('block without identifier', $number);
                }
                if (!$this->schemas->hasSchema($identifier)) {
                    throw $this->error('no schema components/' . $identifier . '.base.json', $number);
                }
                if (\in_array($identifier, $identifiers, true)) {
                    throw $this->error('second block of ' . $identifier, $number);
                }
                $identifiers[] = $identifier;
                $start = $number;
                $result[] = '<!-- generated:options ' . $identifier . ' -->';
                continue;
            }
            if (preg_match(self::END, $line) === 1) {
                if ($identifier === null) {
                    throw $this->error('end of a block that was not opened', $number);
                }
                $options = $this->schemas->renderOptions($identifier);
                $result = [...$result, '', ...($options === ['none.'] ? ['None.'] : $options), '', '<!-- /generated:options -->'];
                $identifier = null;
                continue;
            }
            if ($identifier === null) {
                $result[] = $line;
            }
        }
        if ($identifier !== null) {
            throw $this->error('block of ' . $identifier . ' is not closed', $start);
        }
        if ($identifiers === []) {
            throw new \UnexpectedValueException('no block <!-- generated:options <identifier> -->', 1795500104);
        }

        return implode("\n", $result);
    }

    private function error(string $message, int $index): \UnexpectedValueException
    {
        return new \UnexpectedValueException('line ' . ($index + 1) . ': ' . $message, 1795500101);
    }
}
