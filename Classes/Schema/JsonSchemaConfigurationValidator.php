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

use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Exception\MissingClassException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;

/**
 * Validates component configurations with opis/json-schema (draft 2020-12),
 * which must be installed.
 *
 * The configuration is a PHP array, as read from YAML without objects for
 * maps. Lists become JSON arrays, other arrays JSON objects. An empty array
 * can be either: it is validated as an object first, and as a list if the
 * schema rejects an object at its place. If both are rejected, the errors
 * of the list are reported unless the list has the wrong type.
 *
 * Options at the top level set to null count as not set and are dropped
 * before validation (see Documentation/Configuration/Schemas.md).
 *
 * The schemas are loaded once per instance and kept by opis/json-schema.
 * Register schemas in the registry before the first validation.
 */
final class JsonSchemaConfigurationValidator implements ComponentConfigurationValidatorInterface
{
    public const int MISSING_LIBRARY_EXCEPTION_CODE = 1796136002;
    public const int INVALID_SCHEMA_EXCEPTION_CODE = 1796136005;

    private readonly CompliantValidator $validator;
    private readonly ErrorFormatter $formatter;

    /**
     * @var array<string, string> schema id => file registered with the resolver
     */
    private array $registered = [];

    /**
     * @var array<string, list<string>> schema id => options declared at the top level
     */
    private array $declaredOptions = [];

    /**
     * @param int $maxErrors maximum number of errors reported per configuration
     * @throws MissingClassException if opis/json-schema is not installed
     */
    public function __construct(
        private readonly ComponentSchemaRegistry $schemas = new ComponentSchemaRegistry(),
        int $maxErrors = 10,
    ) {
        if (!class_exists(CompliantValidator::class)) {
            throw new MissingClassException(
                'Validating component configurations requires the package opis/json-schema (composer require opis/json-schema).',
                self::MISSING_LIBRARY_EXCEPTION_CODE
            );
        }
        // The compliant validator does not insert default values into the
        // data, where the closed schemas would reject them.
        $this->validator = new CompliantValidator(null, max(1, $maxErrors), false);
        $this->formatter = new ErrorFormatter();
    }

    public function hasSchema(string $identifier): bool
    {
        return $this->schemas->schemaIdOf($identifier) !== null;
    }

    /**
     * @throws InvalidConfigurationException if the schema cannot be loaded or is invalid
     */
    public function validate(string $identifier, array $configuration): array
    {
        $schemaId = $this->schemas->schemaIdOf($identifier);
        if ($schemaId === null) {
            return [];
        }
        $this->registerFiles();
        if (!isset($this->registered[$schemaId])) {
            throw new InvalidConfigurationException(
                \sprintf('Schema "%s" of component "%s" is not registered.', $schemaId, $identifier),
                self::INVALID_SCHEMA_EXCEPTION_CODE
            );
        }

        $configuration = array_filter($configuration, static fn (mixed $value): bool => $value !== null);
        $emptyArrays = [];
        $error = $this->validateData($this->toJson($configuration, [], [], $emptyArrays, true), $schemaId, $identifier);
        if ($error === null) {
            return [];
        }
        $objectErrors = $this->errorsAt($error, $emptyArrays);
        if ($objectErrors === []) {
            return $this->violations($error, $schemaId);
        }

        // Empty arrays rejected as maps are tried as lists.
        $asList = array_fill_keys(array_keys($objectErrors), true);
        $ignored = [];
        $retry = $this->validateData($this->toJson($configuration, [], $asList, $ignored, true), $schemaId, $identifier);
        if ($retry === null) {
            return [];
        }
        // An empty array rejected in both readings is read as a map unless
        // only its type is wrong as a map, e.g. an empty list where a list
        // with items is required.
        $listErrors = $this->errorsAt($retry, $asList);
        $changed = false;
        foreach (array_keys($listErrors) as $path) {
            if (!$this->onlyTypeErrors($objectErrors[$path]) && $this->onlyTypeErrors($listErrors[$path])) {
                unset($asList[$path]);
                $changed = true;
            }
        }
        if ($changed) {
            $retry = $this->validateData($this->toJson($configuration, [], $asList, $ignored, true), $schemaId, $identifier);
            if ($retry === null) {
                return [];
            }
        }

        return $this->violations($retry, $schemaId);
    }

    /**
     * Leaf errors by the path of their data, for the given paths only
     *
     * @param array<string, true> $paths
     * @return array<string, list<ValidationError>>
     */
    private function errorsAt(ValidationError $error, array $paths): array
    {
        $errors = [];
        foreach ($this->leafErrors($error) as $leaf) {
            $key = $this->pathKey($leaf->data()->fullPath());
            if (isset($paths[$key])) {
                $errors[$key][] = $leaf;
            }
        }

        return $errors;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function onlyTypeErrors(array $errors): bool
    {
        foreach ($errors as $error) {
            if ($error->keyword() !== 'type') {
                return false;
            }
        }

        return true;
    }

    private function validateData(mixed $data, string $schemaId, string $identifier): ?ValidationError
    {
        try {
            return $this->validator->validate($data, $schemaId)->error();
        } catch (SchemaException $exception) {
            throw new InvalidConfigurationException(
                \sprintf('Schema "%s" of component "%s" cannot be used: %s', $schemaId, $identifier, $exception->getMessage()),
                self::INVALID_SCHEMA_EXCEPTION_CODE,
                $exception
            );
        }
    }

    private function registerFiles(): void
    {
        $resolver = $this->validator->resolver();
        if ($resolver === null) {
            return;
        }
        foreach ($this->schemas->getFiles() as $id => $file) {
            if (($this->registered[$id] ?? null) === $file) {
                continue;
            }
            $resolver->registerFile($id, $file);
            $this->registered[$id] = $file;
        }
    }

    /**
     * @param list<int|string> $path
     * @param array<string, true> $asList paths of empty arrays to convert to lists
     * @param array<string, true> $emptyArrays paths of empty arrays found
     */
    private function toJson(mixed $value, array $path, array $asList, array &$emptyArrays, bool $root = false): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if ($value === [] && !$root) {
            $key = $this->pathKey($path);
            $emptyArrays[$key] = true;

            return isset($asList[$key]) ? [] : new \stdClass();
        }
        if (!$root && array_is_list($value)) {
            $list = [];
            foreach ($value as $index => $item) {
                $list[] = $this->toJson($item, [...$path, $index], $asList, $emptyArrays);
            }

            return $list;
        }
        $object = new \stdClass();
        foreach ($value as $key => $item) {
            $object->{(string)$key} = $this->toJson($item, [...$path, (string)$key], $asList, $emptyArrays);
        }

        return $object;
    }

    /**
     * @param array<int|string> $path
     */
    private function pathKey(array $path): string
    {
        return implode("\0", array_map(strval(...), $path));
    }

    /**
     * Unknown options at the top level are reported with their names. If a
     * referenced schema fails, opis/json-schema counts all its options as
     * unevaluated, so options declared by the schema are left out then.
     *
     * @return list<ConfigurationViolation>
     */
    private function violations(ValidationError $error, string $schemaId): array
    {
        $leaves = iterator_to_array($this->leafErrors($error), false);
        $otherErrors = array_filter($leaves, static fn (ValidationError $leaf): bool => $leaf->keyword() !== 'unevaluatedProperties');
        $messages = [];
        foreach ($leaves as $leaf) {
            $path = implode('.', array_map(strval(...), $leaf->data()->fullPath()));
            if ($leaf->keyword() !== 'unevaluatedProperties') {
                $messages[$path][$this->formatter->formatErrorMessage($leaf)] = true;
                continue;
            }
            /** @var list<string> $unknown */
            $unknown = $leaf->args()['properties'] ?? [];
            if ($otherErrors !== [] && $path === '') {
                $unknown = array_values(array_diff($unknown, $this->declaredOptions($schemaId)));
            }
            if ($unknown !== []) {
                $messages[$path][\sprintf(
                    'Unknown option%s: %s',
                    \count($unknown) > 1 ? 's' : '',
                    implode(', ', array_map(static fn (string $name): string => '"' . $name . '"', $unknown))
                )] = true;
            }
        }
        $violations = [];
        foreach ($messages as $path => $pathMessages) {
            $violations[] = new ConfigurationViolation((string)$path, implode('; ', array_keys($pathMessages)));
        }

        return $violations;
    }

    /**
     * Options declared at the top level of a schema, following `$ref` and
     * the applicators
     *
     * @return list<string>
     */
    private function declaredOptions(string $schemaId): array
    {
        if (isset($this->declaredOptions[$schemaId])) {
            return $this->declaredOptions[$schemaId];
        }
        $files = $this->schemas->getFiles();
        $options = [];
        $visited = [];
        $this->collectOptions($this->readSchema($files[$schemaId] ?? null), $files, $options, $visited);

        return $this->declaredOptions[$schemaId] = array_keys($options);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, true> $options
     * @param array<string, true> $visited
     */
    private function collectOptions(mixed $schema, array $files, array &$options, array &$visited): void
    {
        if (!$schema instanceof \stdClass) {
            return;
        }
        if (isset($schema->properties) && $schema->properties instanceof \stdClass) {
            foreach (array_keys(get_object_vars($schema->properties)) as $name) {
                $options[(string)$name] = true;
            }
        }
        $reference = $schema->{'$ref'} ?? null;
        if (\is_string($reference) && !str_contains($reference, '#') && !isset($visited[$reference])) {
            $visited[$reference] = true;
            $this->collectOptions($this->readSchema($files[$reference] ?? null), $files, $options, $visited);
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (\is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [] as $subschema) {
                $this->collectOptions($subschema, $files, $options, $visited);
            }
        }
        foreach (['if', 'then', 'else'] as $keyword) {
            $this->collectOptions($schema->{$keyword} ?? null, $files, $options, $visited);
        }
        if (isset($schema->dependentSchemas) && $schema->dependentSchemas instanceof \stdClass) {
            foreach (get_object_vars($schema->dependentSchemas) as $subschema) {
                $this->collectOptions($subschema, $files, $options, $visited);
            }
        }
    }

    private function readSchema(?string $file): mixed
    {
        $content = $file !== null && is_file($file) ? file_get_contents($file) : false;

        return $content === false ? null : json_decode($content);
    }

    /**
     * @return iterable<ValidationError>
     */
    private function leafErrors(ValidationError $error): iterable
    {
        $subErrors = $error->subErrors();
        if ($subErrors === []) {
            yield $error;

            return;
        }
        foreach ($subErrors as $subError) {
            yield from $this->leafErrors($subError);
        }
    }
}
