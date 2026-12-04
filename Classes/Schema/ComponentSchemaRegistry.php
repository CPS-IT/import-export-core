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

namespace CPSIT\ImportExportCore\Schema;

use CPSIT\ImportExportCore\Exception\InvalidArgumentException;

/**
 * The JSON schema files known to the validator, by their `$id`, and the
 * schema of each component identifier.
 *
 * The schemas of the core (`Resources/Schema`) are registered unless
 * `$withCoreSchemas` is false. A file whose `$id` is
 * `urn:cpsit:import-export:component:<identifier>` is the schema of that
 * identifier. For other `$id`s, `setComponentSchema()` maps an identifier to
 * a schema. A later registration of an `$id` or identifier replaces an
 * earlier one, so that an application can replace the schema of a core
 * identifier, e.g. with a wrapper of its base schema.
 *
 * Directories are read when a schema is needed for the first time.
 */
final class ComponentSchemaRegistry
{
    public const string COMPONENT_ID_PREFIX = 'urn:cpsit:import-export:component:';
    public const string BASE_SUFFIX = '.base';
    public const string CORE_SCHEMA_DIRECTORY = __DIR__ . '/../../Resources/Schema';

    public const int MISSING_DIRECTORY_EXCEPTION_CODE = 1796136003;
    public const int INVALID_SCHEMA_FILE_EXCEPTION_CODE = 1796136004;

    /**
     * Directories and files in the order of registration
     *
     * @var list<array{type: 'directory'|'file'|'component', path: string, identifier?: string}>
     */
    private array $pending = [];

    /**
     * @var array<string, string> schema id => file
     */
    private array $files = [];

    /**
     * @var array<string, string> identifier => $id
     */
    private array $components = [];

    public function __construct(bool $withCoreSchemas = true)
    {
        if ($withCoreSchemas) {
            $this->addDirectory(self::CORE_SCHEMA_DIRECTORY);
        }
    }

    /**
     * Registers all `*.json` files in the directory and its subdirectories.
     *
     * @throws InvalidArgumentException if the directory does not exist
     */
    public function addDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException(
                \sprintf('Schema directory "%s" does not exist.', $directory),
                self::MISSING_DIRECTORY_EXCEPTION_CODE
            );
        }
        $this->pending[] = ['type' => 'directory', 'path' => $directory];
    }

    /**
     * Registers a schema file under its `$id`, e.g. a schema referenced by
     * other schemas.
     */
    public function addFile(string $file): void
    {
        $this->pending[] = ['type' => 'file', 'path' => $file];
    }

    /**
     * Registers a schema file and makes it the schema of the identifier.
     */
    public function addComponentSchema(string $identifier, string $file): void
    {
        $this->pending[] = ['type' => 'component', 'path' => $file, 'identifier' => $identifier];
    }

    /**
     * Makes the schema with the `$id` the schema of the identifier. The
     * schema file must be registered as well.
     */
    public function setComponentSchema(string $identifier, string $schemaId): void
    {
        $this->load();
        $this->components[$identifier] = $schemaId;
    }

    /**
     * The `$id` of the schema of the identifier, or null
     *
     * @throws InvalidArgumentException if a registered file cannot be read or has no `$id`
     */
    public function schemaIdOf(string $identifier): ?string
    {
        $this->load();

        return $this->components[$identifier] ?? null;
    }

    /**
     * @throws InvalidArgumentException if a registered file cannot be read or has no `$id`
     * @return array<string, string> files by `$id`
     */
    public function getFiles(): array
    {
        $this->load();

        return $this->files;
    }

    private function load(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $entry) {
            if ($entry['type'] === 'directory') {
                foreach ($this->filesIn($entry['path']) as $file) {
                    $this->register($file);
                }
                continue;
            }
            $id = $this->register($entry['path']);
            if (isset($entry['identifier'])) {
                $this->components[$entry['identifier']] = $id;
            }
        }
    }

    private function register(string $file): string
    {
        $id = $this->readId($file);
        $this->files[$id] = $file;
        if (str_starts_with($id, self::COMPONENT_ID_PREFIX) && !str_ends_with($id, self::BASE_SUFFIX)) {
            $this->components[substr($id, \strlen(self::COMPONENT_ID_PREFIX))] = $id;
        }

        return $id;
    }

    /**
     * @return list<string>
     */
    private function filesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'json') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private function readId(string $file): string
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new InvalidArgumentException(
                \sprintf('Schema file "%s" cannot be read.', $file),
                self::INVALID_SCHEMA_FILE_EXCEPTION_CODE
            );
        }
        try {
            $schema = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException(
                \sprintf('Schema file "%s" is not valid JSON: %s', $file, $exception->getMessage()),
                self::INVALID_SCHEMA_FILE_EXCEPTION_CODE,
                $exception
            );
        }
        $id = \is_object($schema) ? $schema->{'$id'} ?? null : null;
        if (!\is_string($id) || $id === '') {
            throw new InvalidArgumentException(
                \sprintf('Schema file "%s" has no "$id".', $file),
                self::INVALID_SCHEMA_FILE_EXCEPTION_CODE
            );
        }

        return $id;
    }
}
