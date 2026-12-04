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

/*
 * Writes Documentation/Configuration/Components.md from the schemas in
 * Resources/Schema/ and the class docblocks of the components, and fills the
 * blocks `<!-- generated:options <identifier> -->` of the pages in
 * Documentation/Configuration/Components/ with the options from the schemas.
 * With --check, it only tells whether the files are current.
 */

use CPSIT\ImportExportCore\Build\Documentation\ComponentPageGenerator;
use CPSIT\ImportExportCore\Build\Documentation\ConfigurationReferenceGenerator;
use CPSIT\ImportExportCore\Build\Documentation\DocblockParser;
use CPSIT\ImportExportCore\Build\Documentation\SchemaOptionRenderer;

$root = dirname(__DIR__, 2);
require $root . '/.build/vendor/autoload.php';

$check = in_array('--check', $argv, true);
$schemas = new SchemaOptionRenderer($root . '/Resources/Schema');

/** @var array<string, string> $files content by path relative to $root */
$files = [];
$errors = [];

$generator = new ConfigurationReferenceGenerator(new DocblockParser(), $schemas);
try {
    $files['Documentation/Configuration/Components.md'] = $generator->generate(
        $generator->findComponents($root . '/Classes', 'CPSIT\\ImportExportCore')
    );
} catch (UnexpectedValueException $exception) {
    $errors[] = $exception->getMessage();
}

$pages = new ComponentPageGenerator($schemas);
try {
    $pagePaths = $pages->findPages($root . '/Documentation/Configuration/Components');
} catch (UnexpectedValueException $exception) {
    $errors[] = $exception->getMessage();
    $pagePaths = [];
}
foreach ($pagePaths as $page) {
    $path = substr($page, strlen($root) + 1);
    try {
        $files[$path] = $pages->generate((string)file_get_contents($page));
    } catch (UnexpectedValueException $exception) {
        $errors[] = $path . ': ' . $exception->getMessage();
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

$stale = [];
foreach ($files as $path => $content) {
    $target = $root . '/' . $path;
    if (is_file($target) && file_get_contents($target) === $content) {
        continue;
    }
    if ($check) {
        $stale[] = $path;
        continue;
    }
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0777, true);
    }
    file_put_contents($target, $content);
    echo 'Written: ' . $path . PHP_EOL;
}

if ($stale !== []) {
    fwrite(STDERR, 'Not current, run `composer docs:reference`:' . PHP_EOL . implode(PHP_EOL, $stale) . PHP_EOL);
    exit(1);
}
