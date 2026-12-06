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

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\Dbal\ConnectionProviderInterface;
use CPSIT\ImportExportCore\Dbal\DataSourceDBAL;
use CPSIT\ImportExportCore\Dbal\DataTargetDBAL;
use CPSIT\ImportExportCore\Dbal\LookupPreProcessor;
use CPSIT\ImportExportCore\Dbal\RelationListPreProcessor;
use CPSIT\ImportExportCore\DependencyInjection\CoreServices;
use CPSIT\ImportExportCore\Persistence\DataSourceQueue;
use CPSIT\ImportExportCore\Persistence\DataTargetQueue;
use CPSIT\ImportExportCore\Queue\InMemoryQueueRepository;
use CPSIT\ImportExportCore\State\Component\ResolveReferencePreProcessor;
use CPSIT\ImportExportCore\State\Component\TargetIdPreProcessor;
use CPSIT\ImportExportCore\State\Component\UnchangedRecordFilter;
use CPSIT\ImportExportCore\State\InMemoryIdMap;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The JSON schemas in Resources/Schema: one closed and one base schema per
 * component identifier, valid JSON Schema 2020-12, and in line with
 * `isConfigurationValid()` of the components.
 */
class ComponentSchemaTest extends TestCase
{
    private const string SCHEMA_DIRECTORY = __DIR__ . '/../../../Resources/Schema';
    private const string DOCUMENTATION_DIRECTORY = __DIR__ . '/../../../Documentation/Configuration';
    private const string META_SCHEMA_DIRECTORY = __DIR__ . '/Fixtures/json-schema-2020-12';
    private const string META_SCHEMA_ID = 'https://json-schema.org/draft/2020-12/';
    private const string COMPONENT_ID_PREFIX = 'urn:cpsit:import-export:component:';
    private const string BASE_SUFFIX = '.base';

    /**
     * Keywords of JSON Schema 2020-12 used in the schemas. Anything else,
     * e.g. a misspelled keyword, is ignored by validators and the
     * meta-schema, so it is rejected here. `dependentSchemas` is not used:
     * together with `unevaluatedProperties` of the closed schemas, Ajv
     * reports every option as unevaluated when the dependent schema does not
     * apply (#203); `if`/`then` expresses the same.
     */
    private const array KEYWORDS = [
        '$schema', '$id', '$ref', '$defs', '$comment',
        'title', 'description', 'default', 'examples',
        'type', 'enum', 'const',
        'properties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'required',
        'minProperties', 'maxProperties',
        'items', 'contains', 'minItems', 'maxItems', 'uniqueItems',
        'minLength', 'maxLength', 'pattern',
        'minimum', 'maximum',
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else',
    ];

    /**
     * Keywords whose value is a map of names to schemas
     */
    private const array SCHEMA_MAPS = ['properties', '$defs'];

    /**
     * Keywords whose value is not a schema
     */
    private const array VALUES = ['default', 'examples', 'enum', 'const', 'required', 'type'];

    private static ?Validator $validator = null;

    /**
     * @var array<string, class-string>|null
     */
    private static ?array $components = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function schemaFileProvider(): iterable
    {
        foreach (self::schemaFiles() as $file) {
            yield basename($file) => [$file];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function componentProvider(): iterable
    {
        foreach (array_keys(self::components()) as $identifier) {
            yield $identifier => [$identifier];
        }
    }

    #[DataProvider('schemaFileProvider')]
    public function testSchemaIsValidAgainstTheMetaSchema(string $file): void
    {
        $schema = self::readJson($file);

        self::assertValid(self::validator()->validate($schema, self::META_SCHEMA_ID . 'schema'), basename($file));
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema->{'$schema'} ?? null);
    }

    #[DataProvider('schemaFileProvider')]
    public function testSchemaUsesOnlyKnownKeywords(string $file): void
    {
        self::assertSame([], self::unknownKeywords(self::readJson($file), '#'));
    }

    #[DataProvider('schemaFileProvider')]
    public function testReferencesResolve(string $file): void
    {
        $schema = self::readJson($file);
        $id = $schema->{'$id'};
        self::assertIsString($id);

        foreach (self::references($schema) as $reference) {
            [$documentId, $pointer] = array_pad(explode('#', $reference, 2), 2, '');
            $document = $documentId === '' ? $schema : self::schemasById()[$documentId] ?? null;
            self::assertNotNull($document, \sprintf('%s: no schema with $id "%s"', $id, $documentId));
            self::assertTrue(
                self::pointerExists($document, $pointer),
                \sprintf('%s: "%s" does not resolve', $id, $reference)
            );
        }
    }

    public function testCoreHasAttributedComponents(): void
    {
        self::assertNotEmpty(self::components());
    }

    #[DataProvider('componentProvider')]
    public function testAttributedComponentHasAClosedAndABaseSchema(string $identifier): void
    {
        foreach (['', self::BASE_SUFFIX] as $suffix) {
            self::assertFileExists(
                self::SCHEMA_DIRECTORY . '/components/' . $identifier . $suffix . '.json',
                \sprintf('#[AsComponent(\'%s\')] on %s has no schema', $identifier, self::components()[$identifier])
            );
        }
    }

    #[DataProvider('schemaFileProvider')]
    public function testSchemaBelongsToAnAttributedComponent(string $file): void
    {
        $name = substr($file, \strlen(self::SCHEMA_DIRECTORY) + 1, -5);
        if ($name === 'common.v1') {
            $this->expectNotToPerformAssertions();

            return;
        }
        self::assertStringStartsWith('components/', $name, 'schema outside of components/');
        $name = substr($name, \strlen('components/'));
        $identifier = str_ends_with($name, self::BASE_SUFFIX) ? substr($name, 0, -\strlen(self::BASE_SUFFIX)) : $name;

        self::assertArrayHasKey($identifier, self::components(), \sprintf('no class with #[AsComponent(\'%s\')] in CoreServices::COMPONENTS', $identifier));
    }

    #[DataProvider('componentProvider')]
    public function testClosedSchemaReferencesTheBaseSchemaAndAllowsNoOtherProperties(string $identifier): void
    {
        $closed = self::readJson(self::SCHEMA_DIRECTORY . '/components/' . $identifier . '.json');
        $base = self::readJson(self::SCHEMA_DIRECTORY . '/components/' . $identifier . self::BASE_SUFFIX . '.json');

        self::assertSame(self::COMPONENT_ID_PREFIX . $identifier, $closed->{'$id'});
        self::assertSame(self::COMPONENT_ID_PREFIX . $identifier . self::BASE_SUFFIX, $base->{'$id'});
        self::assertSame($base->{'$id'}, $closed->{'$ref'});
        self::assertFalse($closed->unevaluatedProperties);
        self::assertSame($base->title, $closed->title);
        self::assertSame(
            ['$schema', '$id', 'title', 'description', '$ref', 'unevaluatedProperties'],
            array_keys(get_object_vars($closed))
        );
        self::assertObjectNotHasProperty('additionalProperties', $base);
        self::assertObjectNotHasProperty('unevaluatedProperties', $base);
        self::assertIsString($base->description);
        self::assertStringContainsString('`' . self::components()[$identifier] . '`', $base->description);
    }

    #[DataProvider('componentProvider')]
    public function testExamplesAreValidForSchemaAndComponent(string $identifier): void
    {
        $examples = self::baseSchema($identifier)->examples ?? [];
        self::assertIsArray($examples);
        self::assertNotEmpty($examples);

        foreach ($examples as $example) {
            self::assertValid(self::validator()->validate($example, self::COMPONENT_ID_PREFIX . $identifier), $identifier);
            self::assertTrue(
                $this->isAcceptedByComponent($identifier, $example),
                \sprintf('%s: %s is not accepted by the component', $identifier, json_encode($example))
            );
        }
    }

    #[DataProvider('componentProvider')]
    public function testUnknownOptionIsRejectedByTheClosedSchemaOnly(string $identifier): void
    {
        $examples = self::baseSchema($identifier)->examples ?? [];
        self::assertIsArray($examples);
        $configuration = clone $examples[0];
        $configuration->unknownOption = 1;

        self::assertFalse(self::validator()->validate($configuration, self::COMPONENT_ID_PREFIX . $identifier)->isValid());
        self::assertValid(
            self::validator()->validate($configuration, self::COMPONENT_ID_PREFIX . $identifier . self::BASE_SUFFIX),
            $identifier
        );
    }

    /**
     * An application wraps the base schema, adds an option and closes its
     * wrapper.
     */
    public function testWrapperOfTheBaseSchemaCanAddOptions(): void
    {
        $wrapper = json_decode((string)json_encode([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$ref' => self::COMPONENT_ID_PREFIX . 'processor.set-values@1' . self::BASE_SUFFIX,
            'properties' => ['label' => ['type' => 'string']],
            'unevaluatedProperties' => false,
        ]));

        self::assertValid(self::validator()->validate((object)['values' => (object)['pid' => 1], 'label' => 'Pages'], $wrapper), 'wrapper');
        self::assertFalse(self::validator()->validate((object)['values' => (object)['pid' => 1], 'other' => 1], $wrapper)->isValid());
        self::assertFalse(self::validator()->validate((object)['label' => 'Pages'], $wrapper)->isValid());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        $cases = [
            'source.database@1' => [
                'without table' => '{}',
                'invalid table' => '{"table": "pages; drop"}',
                'cursorField with orderBy' => '{"table": "pages", "cursorField": "uid", "orderBy": {"uid": "ASC"}}',
                'limit 0' => '{"table": "pages", "limit": 0}',
                'empty connection' => '{"table": "pages", "connection": ""}',
                'unknown operator' => '{"table": "pages", "filter": {"field": "title", "op": "between", "value": "a"}}',
                'in without list' => '{"table": "pages", "filter": {"field": "uid", "op": "in", "value": 1}}',
                'comma-separated fields' => '{"table": "pages", "fields": "uid, title"}',
            ],
            'source.csv@1' => [
                'file and url' => '{"file": "a.csv", "url": "https://example.org/a.csv"}',
                'neither file nor url' => '{"fields": ["a"]}',
                'blank file' => '{"file": " "}',
                'two-character delimiter' => '{"file": "a.csv", "delimiter": ";;"}',
                'unknown encoding' => '{"file": "a.csv", "encoding": "UTF-16"}',
                'duplicate fields' => '{"file": "a.csv", "fields": ["a", "a"]}',
                'empty field name' => '{"file": "a.csv", "fields": "a,,b"}',
            ],
            'source.xml@1' => [
                'neither element nor expression' => '{"file": "a.xml"}',
                'element and expression' => '{"file": "a.xml", "element": "item", "expression": "//item"}',
                'invalid element' => '{"file": "a.xml", "element": "a:b:c"}',
                'empty namespace URI' => '{"file": "a.xml", "element": "item", "namespaces": {"a": ""}}',
            ],
            'source.queue@1' => [
                'without identifier' => '{}',
                'limit 0' => '{"identifier": "news", "limit": 0}',
            ],
            'filter.unchanged@1' => [
                'without sourceIdField' => '{"namespace": "news"}',
                'empty namespace' => '{"namespace": "", "sourceIdField": "uid"}',
            ],
            'filter.not-empty@1' => [
                'without fields' => '{}',
                'empty list' => '{"fields": []}',
                'only separators' => '{"fields": " , "}',
                'list of integers' => '{"fields": [1, 2]}',
                'map' => '{"fields": {"a": "b"}}',
            ],
            'processor.target-id@1' => [
                'empty targetIdField' => '{"namespace": "pages", "sourceIdField": "uid", "targetIdField": ""}',
            ],
            'processor.resolve-reference@1' => [
                'unknown onMissing' => '{"field": "pid", "namespace": "pages", "onMissing": "skip"}',
                'empty separator' => '{"field": "pid", "namespace": "pages", "separator": ""}',
            ],
            'processor.relation-list@1' => [
                'without targetField' => '{"table": "mm"}',
                'invalid sortField' => '{"table": "mm", "targetField": "ids", "sortField": "a b"}',
                'empty list in where' => '{"table": "mm", "targetField": "ids", "where": {"fieldname": []}}',
            ],
            'processor.lookup@1' => [
                'without match' => '{"table": "t", "columns": ["a"]}',
                'empty match' => '{"table": "t", "match": {}, "columns": ["a"]}',
                'empty field in match' => '{"table": "t", "match": {"a": ""}, "columns": ["a"]}',
                'list in values' => '{"table": "t", "match": {"a": "b"}, "values": {"c": [1]}, "columns": ["a"]}',
                'null in values' => '{"table": "t", "match": {"a": "b"}, "values": {"c": null}, "columns": ["a"]}',
                'empty columns' => '{"table": "t", "match": {"a": "b"}, "columns": []}',
                'duplicate columns' => '{"table": "t", "match": {"a": "b"}, "columns": ["a", "a"]}',
                'invalid column' => '{"table": "t", "match": {"a": "b"}, "columns": ["a b"]}',
                'invalid direction' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "orderBy": {"a": "up"}}',
                'unknown onMissing' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "onMissing": "empty"}',
                'unknown key in match entry' => '{"table": "t", "match": {"a": {"field": "b", "value": 1}}, "columns": ["a"]}',
                'match entry without field' => '{"table": "t", "match": {"a": {"op": "in"}}, "columns": ["a"]}',
                'unknown operator in match' => '{"table": "t", "match": {"a": {"field": "b", "op": "isNull"}}, "columns": ["a"]}',
                'keepOrder without in' => '{"table": "t", "match": {"a": {"field": "b", "keepOrder": true}}, "columns": ["a"]}',
                'unknown operator in filter' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "filter": {"field": "c", "op": "between", "value": 1}}',
                'like with number in filter' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "filter": {"field": "c", "op": "like", "value": 1}}',
                'column map without field' => '{"table": "t", "match": {"a": "b"}, "columns": [{"column": "a"}]}',
                'column map with empty field' => '{"table": "t", "match": {"a": "b"}, "columns": [{"column": "a", "field": ""}]}',
                'multiple without field' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "multiple": {"limit": 2}}',
                'multiple with limit 0' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "multiple": {"field": "rows", "limit": 0}}',
                'unknown key in multiple' => '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "multiple": {"field": "rows", "keepOrder": true}}',
            ],
            'processor.set-values@1' => [
                'empty values' => '{"values": {}}',
                'list value' => '{"values": {"a": [1]}}',
            ],
            'processor.value-rules@1' => [
                'no rules' => '{"rules": []}',
                'unknown rule' => '{"rules": [{"rule": "upper", "field": "a"}]}',
                'copy from a list' => '{"rules": [{"rule": "copy", "field": "a", "from": ["b"]}]}',
                'unknown key in rule' => '{"rules": [{"rule": "trim", "field": "a", "from": "b"}]}',
                'condition with two tests' => '{"rules": [{"rule": "trim", "field": "a", "when": {"field": "b", "equals": 1, "empty": true}}]}',
            ],
            'processor.clean@1' => [
                'field without options' => '{"fields": {"a": {}}}',
                'unknown option' => '{"fields": {"a": {"nl2br": true}}}',
                'empty search' => '{"fields": {"a": {"str_replace": {"search": "", "replace": "x"}}}}',
            ],
            'processor.unset-empty@1' => [
                'empty string' => '{"fields": ""}',
                'only separators' => '{"fields": " , "}',
                'empty list' => '{"fields": []}',
            ],
            'processor.string-to-time@1' => [
                'without fields' => '{"multipleRowFields": "dates"}',
                'empty multipleRowFields' => '{"fields": "a", "multipleRowFields": ","}',
            ],
            'processor.implode-array@1' => [
                'unknown option' => '{"fields": {"a": {"glue": ","}}}',
                'wrap not a string' => '{"fields": {"a": {"wrap": 1}}}',
            ],
            'processor.add-arrays@1' => [
                'without targetField' => '{"fields": "a, b"}',
            ],
            'processor.evaluate-expressions@1' => [
                'blank expression' => '{"fields": {"a": " "}}',
                'empty fields' => '{"fields": {}}',
            ],
            'processor.validate-xml@1' => [
                'empty identifier' => '{"fields": "content", "identifier": ""}',
                'schema without file' => '{"fields": "content", "schema": {}}',
                'schema with file and url' => '{"fields": "content", "schema": {"file": "a.xsd", "url": "https://example.org/a.xsd"}}',
                'schema with null file and url' => '{"fields": "content", "schema": {"file": null, "url": null}}',
            ],
            'processor.xml-mapper@1' => [
                'unknown rule' => '{"fields": {"a": "@text"}}',
                'empty mapTo' => '{"fields": {"a": {"mapTo": ""}}}',
                '@separateRow false' => '{"fields": {"a": {"@separateRow": false}}}',
            ],
            'target.database@1' => [
                'unknown mode' => '{"table": "pages", "mode": "insert"}',
                'targetIdField in mode upsert' => '{"table": "pages", "targetIdField": "target_uid"}',
                'empty idField in mode update-only' => '{"table": "pages", "mode": "update-only", "idField": ""}',
                'targetIdField with key' => '{"table": "pages", "mode": "update-only", "key": ["id"], "targetIdField": "target_id"}',
                'two key fields in mode update-only' => '{"table": "pages", "mode": "update-only", "key": ["id", "pid"]}',
                'invalid idField' => '{"table": "pages", "idField": "a-b"}',
            ],
            'target.csv@1' => [
                'without file' => '{"fields": ["a"]}',
                'bom not a boolean' => '{"file": "a.csv", "bom": "yes"}',
            ],
            'target.queue@1' => [
                'allowUpdate not a boolean' => '{"identifier": "news", "allowUpdate": "1"}',
            ],
            'finisher.validate-xml@1' => [
                'neither file nor url' => '{"schema": {"file": "a.xsd"}}',
                'schema with url and file' => '{"file": "a.xml", "schema": {"file": "a.xsd", "url": "https://example.org/a.xsd"}}',
            ],
        ];
        foreach ($cases as $identifier => $configurations) {
            foreach ($configurations as $name => $configuration) {
                yield $identifier . ': ' . $name => [$identifier, $configuration];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validConfigurationProvider(): iterable
    {
        yield 'processor.validate-xml@1: schema file replaced by url in a later file' => [
            'processor.validate-xml@1',
            '{"fields": "content", "schema": {"file": null, "url": "https://example.org/a.xsd"}}',
        ];
        yield 'finisher.validate-xml@1: schema url replaced by file in a later file' => [
            'finisher.validate-xml@1',
            '{"file": "a.xml", "schema": {"file": "a.xsd", "url": null}}',
        ];
        yield 'source.database@1: null in where means IS NULL' => [
            'source.database@1',
            '{"table": "pages", "where": {"deleted": null}}',
        ];
        yield 'source.database@1: like with a pattern' => [
            'source.database@1',
            '{"table": "pages", "filter": {"field": "title", "op": "notLike", "value": "a%"}}',
        ];
        yield 'processor.lookup@1: match entry as map and columns with fields' => [
            'processor.lookup@1',
            '{"table": "t", "match": {"a": {"field": "b", "prefix": "x_", "op": "in", "keepOrder": true}, "c": {"field": "d", "op": "like"}}, "columns": ["a", {"column": "b", "field": "parent"}], "prefix": "t_", "multiple": {"field": "rows", "limit": 3}, "onMissing": "remove"}',
        ];
        yield 'processor.lookup@1: filter with OR and a relative date' => [
            'processor.lookup@1',
            '{"table": "t", "match": {"a": "b"}, "columns": ["a"], "filter": {"any": [{"field": "endtime", "op": "=", "value": 0}, {"field": "endtime", "op": ">", "value": {"date": "P0D"}}]}, "timezone": "Europe/Berlin"}',
        ];
    }

    #[DataProvider('validConfigurationProvider')]
    public function testValidConfigurationIsAcceptedBySchemaAndComponent(string $identifier, string $configuration): void
    {
        $data = json_decode($configuration, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($data);

        self::assertValid(self::validator()->validate($data, self::COMPONENT_ID_PREFIX . $identifier), $identifier);
        self::assertTrue($this->isAcceptedByComponent($identifier, $data));
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfigurationIsRejectedBySchemaAndComponent(string $identifier, string $configuration): void
    {
        $data = json_decode($configuration, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($data);

        self::assertFalse(self::validator()->validate($data, self::COMPONENT_ID_PREFIX . $identifier)->isValid());
        self::assertFalse(self::validator()->validate($data, self::COMPONENT_ID_PREFIX . $identifier . self::BASE_SUFFIX)->isValid());
        self::assertFalse($this->isAcceptedByComponent($identifier, $data));
    }

    /**
     * The configurations of core components in the YAML examples of the
     * configuration guides are valid for the schema and the component. The
     * component is named by class or by identifier.
     */
    public function testConfigurationsInTheDocumentationAreValid(): void
    {
        $identifiers = array_flip(self::components());
        $checked = [];
        foreach (self::documentationExamples() as $location => $yaml) {
            foreach (self::componentEntries($yaml) as $entry) {
                $name = $entry->class ?? $entry->component ?? null;
                if (!\is_string($name)) {
                    continue;
                }
                $identifier = isset(self::components()[$name]) ? $name : $identifiers[$name] ?? null;
                if ($identifier === null) {
                    continue;
                }
                $configuration = $entry->config ?? new \stdClass();
                self::assertIsObject($configuration, $location);
                self::assertValid(
                    self::validator()->validate($configuration, self::COMPONENT_ID_PREFIX . $identifier),
                    $location . ' (' . $identifier . ')'
                );
                self::assertTrue($this->isAcceptedByComponent($identifier, $configuration), $location . ' (' . $identifier . ')');
                $checked[$identifier] = true;
            }
        }

        self::assertSame([], array_values(array_diff(array_keys(self::components()), array_keys($checked))), 'components without example in the documentation');
    }

    private function isAcceptedByComponent(string $identifier, mixed $configuration): bool
    {
        $component = match (self::components()[$identifier]) {
            DataSourceDBAL::class => new DataSourceDBAL($this->createStub(ConnectionProviderInterface::class)),
            DataTargetDBAL::class => new DataTargetDBAL($this->createStub(ConnectionProviderInterface::class)),
            RelationListPreProcessor::class => new RelationListPreProcessor($this->createStub(ConnectionProviderInterface::class)),
            LookupPreProcessor::class => new LookupPreProcessor($this->createStub(ConnectionProviderInterface::class)),
            TargetIdPreProcessor::class => new TargetIdPreProcessor(new InMemoryIdMap()),
            ResolveReferencePreProcessor::class => new ResolveReferencePreProcessor(new InMemoryIdMap()),
            UnchangedRecordFilter::class => new UnchangedRecordFilter(new InMemoryIdMap()),
            DataSourceQueue::class => new DataSourceQueue(new InMemoryQueueRepository()),
            DataTargetQueue::class => new DataTargetQueue(new InMemoryQueueRepository()),
            default => new (self::components()[$identifier])(),
        };
        if (!$component instanceof ConfigurableInterface) {
            // components without options accept any configuration
            return true;
        }
        /** @var array<string, mixed> $array */
        $array = json_decode((string)json_encode($configuration), true, 512, JSON_THROW_ON_ERROR);

        return $component->isConfigurationValid($array);
    }

    private static function assertValid(ValidationResult $result, string $message): void
    {
        $error = $result->error();
        self::assertTrue(
            $error === null,
            $message . ': ' . ($error === null ? '' : json_encode((new ErrorFormatter())->format($error), JSON_UNESCAPED_SLASHES))
        );
    }

    private static function validator(): Validator
    {
        if (self::$validator !== null) {
            return self::$validator;
        }
        // The compliant validator does not insert defaults into the data,
        // where they would count as unevaluated properties.
        $validator = new CompliantValidator();
        $validator->setMaxErrors(5);
        $resolver = $validator->resolver();
        self::assertNotNull($resolver);
        foreach (['schema', 'meta/core', 'meta/applicator', 'meta/unevaluated', 'meta/validation', 'meta/meta-data', 'meta/format-annotation', 'meta/content'] as $name) {
            $resolver->registerFile(self::META_SCHEMA_ID . $name, self::META_SCHEMA_DIRECTORY . '/' . $name . '.json');
        }
        foreach (self::schemaFiles() as $file) {
            $id = self::readJson($file)->{'$id'};
            self::assertIsString($id);
            $resolver->registerFile($id, $file);
        }

        return self::$validator = $validator;
    }

    /**
     * Identifiers declared with `#[AsComponent]` on the core components
     * (`CoreServices::COMPONENTS`), and their classes
     *
     * @return array<string, class-string>
     */
    private static function components(): array
    {
        if (self::$components !== null) {
            return self::$components;
        }
        $components = [];
        foreach (CoreServices::COMPONENTS as $className) {
            foreach ((new \ReflectionClass($className))->getAttributes(AsComponent::class) as $attribute) {
                $identifier = $attribute->newInstance()->identifier;
                if (isset($components[$identifier])) {
                    throw new \LogicException(\sprintf('duplicate identifier %s on %s and %s', $identifier, $components[$identifier], $className));
                }
                $components[$identifier] = $className;
            }
        }
        ksort($components);

        return self::$components = $components;
    }

    /**
     * @return list<string>
     */
    private static function schemaFiles(): array
    {
        $files = array_merge(
            glob(self::SCHEMA_DIRECTORY . '/*.json') ?: [],
            glob(self::SCHEMA_DIRECTORY . '/components/*.json') ?: []
        );
        sort($files);

        return $files;
    }

    /**
     * @return array<string, object>
     */
    private static function schemasById(): array
    {
        $schemas = [];
        foreach (self::schemaFiles() as $file) {
            $schema = self::readJson($file);
            $schemas[(string)$schema->{'$id'}] = $schema;
        }

        return $schemas;
    }

    private static function baseSchema(string $identifier): object
    {
        return self::readJson(self::SCHEMA_DIRECTORY . '/components/' . $identifier . self::BASE_SUFFIX . '.json');
    }

    private static function readJson(string $file): object
    {
        $data = json_decode((string)file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($data, $file);

        return $data;
    }

    /**
     * @return list<string> JSON pointers of keywords that are not in KEYWORDS
     */
    private static function unknownKeywords(mixed $schema, string $path): array
    {
        if (\is_bool($schema)) {
            return [];
        }
        if (!\is_object($schema)) {
            return [$path];
        }
        $unknown = [];
        foreach (get_object_vars($schema) as $keyword => $value) {
            $keywordPath = $path . '/' . $keyword;
            if (!\in_array($keyword, self::KEYWORDS, true)) {
                $unknown[] = $keywordPath;
                continue;
            }
            if (\in_array($keyword, self::VALUES, true) || !\is_object($value) && !\is_array($value)) {
                continue;
            }
            if (\in_array($keyword, self::SCHEMA_MAPS, true)) {
                foreach (get_object_vars($value) as $name => $subschema) {
                    array_push($unknown, ...self::unknownKeywords($subschema, $keywordPath . '/' . $name));
                }
                continue;
            }
            if (\is_array($value)) {
                foreach ($value as $index => $subschema) {
                    array_push($unknown, ...self::unknownKeywords($subschema, $keywordPath . '/' . $index));
                }
                continue;
            }
            array_push($unknown, ...self::unknownKeywords($value, $keywordPath));
        }

        return $unknown;
    }

    /**
     * @return list<string> values of all `$ref` keywords
     */
    private static function references(mixed $schema): array
    {
        if (!\is_object($schema) && !\is_array($schema)) {
            return [];
        }
        $references = [];
        foreach ((array)$schema as $key => $value) {
            if ($key === '$ref' && \is_string($value)) {
                $references[] = $value;
                continue;
            }
            if ($key !== 'examples' && $key !== 'default') {
                array_push($references, ...self::references($value));
            }
        }

        return $references;
    }

    private static function pointerExists(object $document, string $pointer): bool
    {
        $node = $document;
        foreach (array_filter(explode('/', $pointer), static fn (string $part): bool => $part !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!\is_object($node) || !property_exists($node, $part)) {
                return false;
            }
            $node = $node->{$part};
        }

        return true;
    }

    /**
     * YAML code blocks of the configuration guides that can be parsed on
     * their own; maps as objects, so that `{}` stays a map
     *
     * @return iterable<string, mixed>
     */
    private static function documentationExamples(): iterable
    {
        $directory = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DOCUMENTATION_DIRECTORY, \FilesystemIterator::SKIP_DOTS));
        foreach ($directory as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'md') {
                continue;
            }
            preg_match_all('/^```yaml\n(.*?)^```/ms', (string)file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $index => $block) {
                try {
                    $yaml = Yaml::parse($block, Yaml::PARSE_OBJECT_FOR_MAP);
                } catch (ParseException) {
                    continue;
                }
                yield substr($file->getPathname(), \strlen(self::DOCUMENTATION_DIRECTORY) + 1) . ' block ' . ($index + 1) => $yaml;
            }
        }
    }

    /**
     * Maps with a key `class` or `component`, at any level
     *
     * @return list<object>
     */
    private static function componentEntries(mixed $data): array
    {
        if (!\is_object($data) && !\is_array($data)) {
            return [];
        }
        $entries = [];
        if (\is_object($data) && (isset($data->class) || isset($data->component))) {
            $entries[] = $data;
        }
        foreach ((array)$data as $key => $value) {
            if ($key !== 'config') {
                array_push($entries, ...self::componentEntries($value));
            }
        }

        return $entries;
    }
}
