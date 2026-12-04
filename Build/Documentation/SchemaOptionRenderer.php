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

use Symfony\Component\Yaml\Yaml;

/**
 * Renders the options and examples of a component as Markdown from its base
 * schema `components/<identifier>.base.json`, see
 * Documentation/Configuration/Schemas.md.
 *
 * Each option becomes a list item: name, type, `required` or the default,
 * the description and the allowed values. Options defined in the component
 * schema itself (inline or in its `$defs`) are expanded into nested items;
 * shared definitions of `common.v1.json` are described by their description
 * only.
 */
final class SchemaOptionRenderer
{
    private const TYPE_NAMES = [
        'array' => ['list', 'lists'],
        'boolean' => ['boolean', 'booleans'],
        'integer' => ['integer', 'integers'],
        'null' => ['null', 'null'],
        'number' => ['number', 'numbers'],
        'object' => ['map', 'maps'],
        'string' => ['string', 'strings'],
    ];

    /**
     * Schemas by `$id`.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $schemas = [];

    /**
     * Examples of the base schemas by `$id`, decoded as objects so that maps
     * stay maps.
     *
     * @var array<string, list<mixed>>
     */
    private array $examples = [];

    /**
     * Definitions of the component schema whose nested options are rendered
     * already, as `$id#pointer`.
     *
     * @var list<string>
     */
    private array $expanded = [];

    public function __construct(string $schemaDirectory)
    {
        $files = [...glob($schemaDirectory . '/*.json') ?: [], ...glob($schemaDirectory . '/components/*.json') ?: []];
        foreach ($files as $file) {
            $json = (string)file_get_contents($file);
            $schema = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($schema) || !\is_string($schema['$id'] ?? null)) {
                continue;
            }
            $this->schemas[$schema['$id']] = $schema;
            $objects = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
            if ($objects instanceof \stdClass && isset($objects->examples) && \is_array($objects->examples)) {
                $this->examples[$schema['$id']] = array_values($objects->examples);
            }
        }
    }

    public function hasSchema(string $identifier): bool
    {
        return isset($this->schemas[$this->getBaseId($identifier)]);
    }

    /**
     * The options as Markdown list, or `none.` if the component has none.
     *
     * @return list<string>
     */
    public function renderOptions(string $identifier): array
    {
        $id = $this->getBaseId($identifier);
        $schema = $this->schemas[$id] ?? throw new \OutOfBoundsException('No schema for ' . $identifier, 1795400101);
        $this->expanded = [];
        $lines = $this->renderProperties($schema, $id, '');
        if ($lines === []) {
            return ['none.'];
        }
        foreach ($this->findExclusiveGroups($schema) as $group) {
            $lines[] = '';
            $lines[] = 'Exactly one of ' . $this->joinWords(array_map(static fn (string $name): string => '`' . $name . '`', $group), 'and') . ' is required.';
        }

        return $lines;
    }

    /**
     * The examples of the base schema as YAML blocks of a component entry.
     *
     * @return list<string>
     */
    public function renderExamples(string $identifier): array
    {
        $lines = [];
        foreach ($this->examples[$this->getBaseId($identifier)] ?? [] as $example) {
            if ($lines !== []) {
                $lines[] = '';
            }
            $yaml = Yaml::dump(['component' => $identifier, 'config' => $example], 20, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
            // `-` and the first key of a map in a list on one line
            $yaml = preg_replace('/^( *)-\n\1  (?=\S)/m', '$1- ', $this->normalizeEmptyMaps($yaml)) ?? $yaml;
            $lines = [...$lines, '```yaml', ...explode("\n", rtrim($yaml)), '```'];
        }

        return $lines;
    }

    private function getBaseId(string $identifier): string
    {
        return 'urn:cpsit:import-export:component:' . $identifier . '.base';
    }

    /**
     * The properties of an object schema, its variants (`allOf` items with
     * `if` on one constant property and a `then` schema) and the alternatives
     * of `anyOf`/`oneOf` defined in the component schema.
     *
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function renderProperties(array $node, string $baseId, string $indent): array
    {
        $lines = [];
        $required = \is_array($node['required'] ?? null) ? $node['required'] : [];
        $variants = $this->findVariants($node);
        foreach (\is_array($node['properties'] ?? null) ? $node['properties'] : [] as $name => $property) {
            if (\is_array($property)) {
                $lines = [...$lines, ...$this->renderOption((string)$name, $property, \in_array($name, $required, true), $baseId, $indent)];
            }
        }
        foreach ($variants as [$name, $value, $variant]) {
            [$resolved, $variantBaseId, $references] = $this->resolve($variant, $baseId);
            $lines[] = $this->joinText($indent . '- with `' . $name . ': ' . $value . '`', [$resolved['description'] ?? null]);
            if ($this->expand($references)) {
                unset($resolved['properties'][$name]);
                $lines = [...$lines, ...$this->renderProperties($resolved, $variantBaseId, $indent . '  ')];
            }
        }
        if (isset($node['properties']) || $variants !== []) {
            return $lines;
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            foreach (\is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $branch) {
                if (!\is_array($branch)) {
                    continue;
                }
                [$resolved, $branchBaseId, $references] = $this->resolve($branch, $baseId);
                if ($references === []) {
                    continue;
                }
                $expand = $this->expand($references);
                $label = $this->describeType($resolved, $branchBaseId);
                if (\is_array($resolved['properties'] ?? null) && \is_array($resolved['required'] ?? null) && $resolved['required'] !== []) {
                    $label .= ' with ' . $this->joinWords(array_map(static fn (mixed $name): string => '`' . $name . '`', $resolved['required']), 'and');
                }
                $lines[] = $this->joinText($indent . '- ' . $label, [$resolved['description'] ?? null]);
                if ($expand) {
                    $lines = [...$lines, ...$this->renderNested($resolved, $branchBaseId, $indent . '  ')];
                }
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $property
     * @return list<string>
     */
    private function renderOption(string $name, array $property, bool $required, string $baseId, string $indent): array
    {
        [$resolved, $resolvedBaseId, $references] = $this->resolve($property, $baseId);
        $attributes = [];
        $type = $this->describeType($resolved, $resolvedBaseId);
        if ($type !== '') {
            $attributes[] = $type;
        }
        if ($required) {
            $attributes[] = 'required';
        } elseif (\array_key_exists('default', $resolved)) {
            $attributes[] = 'default ' . $this->formatValue($resolved['default']);
        }
        $attributes = [...$attributes, ...$this->describeConstraints($resolved)];
        $texts = [$resolved['description'] ?? null];
        if (\is_array($resolved['enum'] ?? null)) {
            $texts[] = 'Values: ' . implode(', ', array_map($this->formatValue(...), $resolved['enum'])) . '.';
        }
        if (\array_key_exists('const', $resolved)) {
            $texts[] = 'Value: ' . $this->formatValue($resolved['const']) . '.';
        }
        $examples = $property['examples'] ?? ($this->isShared($references) ? null : ($resolved['examples'] ?? null));
        if (\is_array($examples) && $examples !== []) {
            $texts[] = (\count($examples) > 1 ? 'Examples: ' : 'Example: ') . implode(', ', array_map($this->formatValue(...), $examples)) . '.';
        }
        $line = $indent . '- `' . $name . '`' . ($attributes !== [] ? ' (' . implode(', ', $attributes) . ')' : '');
        $lines = [$this->joinText($line, $texts)];
        if ($this->expand($references)) {
            $lines = [...$lines, ...$this->renderNested($resolved, $resolvedBaseId, $indent . '  ')];
        }

        return $lines;
    }

    /**
     * Size and range constraints: `minItems`, `maxItems`, `minProperties`,
     * `maxProperties`, `minLength`, `maxLength`, `minimum` and `maximum`. Other
     * keywords are not shown, see
     * Documentation/Developer/Components.md#documenting-options.
     *
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function describeConstraints(array $node): array
    {
        $constraints = [];
        foreach (['Items' => ['item', 'items'], 'Properties' => ['key', 'keys'], 'Length' => ['character', 'characters']] as $suffix => $units) {
            $min = \is_int($node['min' . $suffix] ?? null) && $node['min' . $suffix] > 0 ? $node['min' . $suffix] : null;
            $max = \is_int($node['max' . $suffix] ?? null) ? $node['max' . $suffix] : null;
            if ($min !== null && $min === $max) {
                $constraints[] = 'exactly ' . $min . ' ' . $units[$min === 1 ? 0 : 1];
                continue;
            }
            if ($min !== null) {
                $constraints[] = $min === 1 ? 'not empty' : 'at least ' . $min . ' ' . $units[1];
            }
            if ($max !== null) {
                $constraints[] = 'at most ' . $max . ' ' . $units[$max === 1 ? 0 : 1];
            }
        }
        foreach (['minimum', 'maximum'] as $keyword) {
            if (\is_int($node[$keyword] ?? null) || \is_float($node[$keyword] ?? null)) {
                $constraints[] = $keyword . ' ' . $node[$keyword];
            }
        }

        return array_values(array_unique($constraints));
    }

    /**
     * Nested options of the values of a map, of the items of a list and of
     * a map. If a map has both named keys and a schema for other keys, the
     * other keys get a line of their own before the named ones.
     *
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function renderNested(array $node, string $baseId, string $indent): array
    {
        $lines = [];
        foreach (['additionalProperties', 'items'] as $keyword) {
            if (!\is_array($node[$keyword] ?? null)) {
                continue;
            }
            [$resolved, $childBaseId, $references] = $this->resolve($node[$keyword], $baseId);
            $expand = $this->expand($references);
            if ($keyword === 'additionalProperties' && \is_array($node['properties'] ?? null)) {
                $type = $this->describeType($resolved, $childBaseId);
                $lines[] = $this->joinText($indent . '- any key except the ones below' . ($type !== '' ? ' (' . $type . ')' : ''), [$resolved['description'] ?? null]);
                if ($expand) {
                    $lines = [...$lines, ...$this->renderNested($resolved, $childBaseId, $indent . '  ')];
                }
            } elseif ($expand) {
                $lines = [...$lines, ...$this->renderNested($resolved, $childBaseId, $indent)];
            }
        }

        return [...$lines, ...$this->renderProperties($node, $baseId, $indent)];
    }

    /**
     * Whether the nested options of a schema reached by these references are
     * rendered: not for shared definitions of other schema files, and only
     * once per definition of the component schema.
     *
     * @param list<string> $references
     */
    private function expand(array $references): bool
    {
        if ($this->isShared($references)) {
            return false;
        }
        $new = array_diff($references, $this->expanded);
        if ($references !== [] && $new === []) {
            return false;
        }
        $this->expanded = [...$this->expanded, ...array_values($new)];

        return true;
    }

    /**
     * @param list<string> $references
     */
    private function isShared(array $references): bool
    {
        foreach ($references as $reference) {
            if (!str_starts_with($reference, 'urn:cpsit:import-export:component:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function findVariants(array $node): array
    {
        $variants = [];
        foreach (\is_array($node['allOf'] ?? null) ? $node['allOf'] : [] as $item) {
            $properties = $item['if']['properties'] ?? null;
            if (!\is_array($properties) || \count($properties) !== 1 || !\is_array($item['then'] ?? null)) {
                continue;
            }
            $name = (string)array_key_first($properties);
            if (!\is_string($properties[$name]['const'] ?? null)) {
                continue;
            }
            $variants[] = [$name, $properties[$name]['const'], $item['then']];
        }

        return $variants;
    }

    /**
     * Groups of options of which exactly one is required: `oneOf` of
     * `required` lists with one name each, also inside `allOf`.
     *
     * @param array<string, mixed> $schema
     * @return list<list<string>>
     */
    private function findExclusiveGroups(array $schema): array
    {
        $candidates = [$schema['oneOf'] ?? null];
        foreach (\is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $item) {
            $candidates[] = $item['oneOf'] ?? null;
        }
        $groups = [];
        foreach ($candidates as $oneOf) {
            if (!\is_array($oneOf)) {
                continue;
            }
            $group = [];
            foreach ($oneOf as $branch) {
                if (!\is_array($branch) || array_keys($branch) !== ['required'] || !\is_array($branch['required']) || \count($branch['required']) !== 1) {
                    continue 2;
                }
                $group[] = (string)$branch['required'][0];
            }
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * A short type, e.g. `string`, `list of strings` or `integer or string`.
     *
     * @param array<string, mixed> $node
     */
    private function describeType(array $node, string $baseId, bool $plural = false, int $depth = 0): string
    {
        $types = [];
        if (isset($node['type'])) {
            foreach ((array)$node['type'] as $type) {
                $name = self::TYPE_NAMES[$type][$plural ? 1 : 0] ?? (string)$type;
                if ($type === 'array' && \is_array($node['items'] ?? null) && $depth < 5) {
                    [$items, $itemsBaseId] = $this->resolve($node['items'], $baseId);
                    $itemType = $this->describeType($items, $itemsBaseId, true, $depth + 1);
                    $name .= $itemType !== '' ? ' of ' . $itemType : '';
                }
                $types[] = $name;
            }
        } elseif (\is_array($node['enum'] ?? null) || \array_key_exists('const', $node)) {
            foreach (\is_array($node['enum'] ?? null) ? $node['enum'] : [$node['const']] as $value) {
                $type = match (true) {
                    \is_bool($value) => 'boolean',
                    \is_int($value) => 'integer',
                    \is_float($value) => 'number',
                    \is_string($value) => 'string',
                    \is_array($value) => array_is_list($value) ? 'array' : 'object',
                    default => 'null',
                };
                $types[] = self::TYPE_NAMES[$type][$plural ? 1 : 0];
            }
        } elseif ($depth < 5) {
            foreach ([...(array)($node['anyOf'] ?? []), ...(array)($node['oneOf'] ?? [])] as $branch) {
                if (\is_array($branch)) {
                    [$resolved, $branchBaseId] = $this->resolve($branch, $baseId);
                    $types[] = $this->describeType($resolved, $branchBaseId, $plural, $depth + 1);
                }
            }
        }

        return $this->joinWords(array_values(array_unique(array_filter($types, static fn (string $type): bool => $type !== ''))), 'or');
    }

    /**
     * Follows `$ref`s. Keywords next to a `$ref` take precedence over the
     * referenced schema, e.g. a more specific `description`.
     *
     * @param array<string, mixed> $node
     * @return array{array<string, mixed>, string, list<string>} the schema, the `$id` of its file and the references followed
     */
    private function resolve(array $node, string $baseId): array
    {
        $references = [];
        while (\is_string($node['$ref'] ?? null) && \count($references) < 20) {
            [$documentId, $pointer] = array_pad(explode('#', $node['$ref'], 2), 2, '');
            $documentId = $documentId === '' ? $baseId : $documentId;
            $target = $this->schemas[$documentId] ?? null;
            foreach (array_filter(explode('/', $pointer), static fn (string $part): bool => $part !== '') as $part) {
                $target = \is_array($target) ? ($target[str_replace(['~1', '~0'], ['/', '~'], $part)] ?? null) : null;
            }
            if (!\is_array($target)) {
                throw new \UnexpectedValueException('Unresolved reference ' . $node['$ref'] . ' in ' . $baseId, 1795400102);
            }
            $references[] = $documentId . '#' . $pointer;
            unset($node['$ref']);
            $node = [...$target, ...$node];
            $baseId = $documentId;
        }

        return [$node, $baseId, $references];
    }

    private function formatValue(mixed $value): string
    {
        return '`' . $this->normalizeEmptyMaps(Yaml::dump($value, 0, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)) . '`';
    }

    /**
     * symfony/yaml before 8.0 dumps an empty map as `{  }`, later as `{}`.
     */
    private function normalizeEmptyMaps(string $yaml): string
    {
        return preg_replace('/(?<=^|[\s:,\[{-])\{  \}(?=$|[\s,\]}])/m', '{}', $yaml) ?? $yaml;
    }

    /**
     * @param list<mixed> $texts
     */
    private function joinText(string $line, array $texts): string
    {
        $texts = array_filter($texts, static fn (mixed $text): bool => \is_string($text) && $text !== '');

        return $texts === [] ? $line : $line . ': ' . implode(' ', $texts);
    }

    /**
     * Joins words with commas and a conjunction before the last one, e.g.
     * `a, b or c`; with a comma before it as well if a word contains the
     * conjunction itself.
     *
     * @param list<string> $words
     */
    private function joinWords(array $words, string $conjunction): string
    {
        if (\count($words) < 2) {
            return $words[0] ?? '';
        }
        $last = array_pop($words);
        $nested = array_filter([...$words, $last], static fn (string $word): bool => str_contains($word, ' ' . $conjunction . ' ')) !== [];

        return implode(', ', $words) . ($nested ? ', ' : ' ') . $conjunction . ' ' . $last;
    }
}
