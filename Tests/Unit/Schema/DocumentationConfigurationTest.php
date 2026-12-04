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

use CPSIT\ImportExportCore\DependencyInjection\ContainerFactory;
use CPSIT\ImportExportCore\DependencyInjection\CoreServices;
use CPSIT\ImportExportCore\Factory\ComponentFactory;
use CPSIT\ImportExportCore\Factory\ComponentFactoryInterface;
use CPSIT\ImportExportCore\Factory\ComponentIdentifier;
use CPSIT\ImportExportCore\Factory\ComponentRole;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The component entries in the YAML examples of the documentation pass the
 * validation at runtime: read as PHP arrays, as by the configuration
 * loader, and created by the component factory with validation enabled.
 * Other errors, e.g. of components that need a database connection, are
 * not checked here.
 */
class DocumentationConfigurationTest extends TestCase
{
    private const string DOCUMENTATION_DIRECTORY = __DIR__ . '/../../../Documentation';

    public function testComponentsInTheDocumentationPassTheValidation(): void
    {
        $factory = ContainerFactory::create(CoreServices::enableConfigurationValidation(...))->get(ComponentFactoryInterface::class);
        self::assertInstanceOf(ComponentFactoryInterface::class, $factory);

        $checked = 0;
        $rejected = [];
        set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);
        try {
            foreach (self::componentEntries() as $location => [$interface, $entry]) {
                $checked++;
                try {
                    $factory->create($interface, $entry, $location);
                } catch (\Throwable $exception) {
                    if ($exception->getCode() === ComponentFactory::SCHEMA_VIOLATION_EXCEPTION_CODE) {
                        $rejected[] = $exception->getMessage();
                    }
                }
            }
        } finally {
            restore_error_handler();
        }

        self::assertGreaterThan(150, $checked);
        self::assertSame([], $rejected);
    }

    /**
     * @return iterable<string, array{class-string, array<string, mixed>}>
     */
    private static function componentEntries(): iterable
    {
        $directory = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DOCUMENTATION_DIRECTORY, \FilesystemIterator::SKIP_DOTS));
        foreach ($directory as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'md') {
                continue;
            }
            preg_match_all('/^```yaml\n(.*?)^```/ms', (string)file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $index => $block) {
                try {
                    $yaml = Yaml::parse($block);
                } catch (ParseException) {
                    continue;
                }
                $location = substr($file->getPathname(), \strlen(self::DOCUMENTATION_DIRECTORY) + 1) . ' block ' . ($index + 1);
                foreach (self::entries($yaml) as $number => $entry) {
                    $interface = self::interfaceOf($entry['component'] ?? $entry['class'] ?? null);
                    if ($interface !== null) {
                        yield $location . ' entry ' . ($number + 1) => [$interface, $entry];
                    }
                }
            }
        }
    }

    /**
     * Maps with a key `class` or `component`, at any level
     *
     * @return list<array<string, mixed>>
     */
    private static function entries(mixed $data): array
    {
        if (!\is_array($data)) {
            return [];
        }
        $entries = [];
        if (isset($data['class']) || isset($data['component'])) {
            /** @var array<string, mixed> $data */
            $entries[] = $data;
        }
        foreach ($data as $key => $value) {
            if ($key !== 'config') {
                array_push($entries, ...self::entries($value));
            }
        }

        return $entries;
    }

    /**
     * @return class-string|null
     */
    private static function interfaceOf(mixed $name): ?string
    {
        if (!\is_string($name)) {
            return null;
        }
        $identifier = ComponentIdentifier::tryFromString($name);
        if ($identifier !== null) {
            return $identifier->role->interface();
        }
        if (!class_exists($name)) {
            return null;
        }
        foreach (ComponentRole::cases() as $role) {
            if (is_a($name, $role->interface(), true)) {
                return $role->interface();
            }
        }

        return null;
    }
}
