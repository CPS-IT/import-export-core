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

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\DataTargetInterface;
use CPSIT\ImportExportCore\Pipeline\ConverterInterface;
use CPSIT\ImportExportCore\Pipeline\FilterInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\InitializerInterface;
use CPSIT\ImportExportCore\Pipeline\PostProcessorInterface;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Generates the configuration reference of the components (Markdown): the
 * options and examples from the schemas in Resources/Schema/, the description
 * of the behaviour from the class docblocks, see
 * Documentation/Decisions/0001-documentation.md.
 */
final class ConfigurationReferenceGenerator
{
    /**
     * Component types in the order of processing, with their key in the task
     * configuration.
     */
    private const TYPES = [
        InitializerInterface::class => ['Initializers', 'initializers'],
        DataSourceInterface::class => ['Data sources', 'source'],
        PreProcessorInterface::class => ['Pre-processors', 'preProcessors'],
        FilterInterface::class => ['Filters', 'filters'],
        ConverterInterface::class => ['Converters', 'converters'],
        PostProcessorInterface::class => ['Post-processors', 'postProcessors'],
        DataTargetInterface::class => ['Data targets', 'target'],
        FinisherInterface::class => ['Finishers', 'finishers'],
    ];

    /**
     * Namespaces whose classes are not configured by users.
     */
    private const EXCLUDED_NAMESPACES = [
        'CPSIT\\ImportExportCore\\Pipeline\\Legacy\\',
    ];

    private readonly SchemaOptionRenderer $schemas;

    public function __construct(
        private readonly DocblockParser $parser = new DocblockParser(),
        ?SchemaOptionRenderer $schemas = null,
    ) {
        $this->schemas = $schemas ?? new SchemaOptionRenderer(\dirname(__DIR__, 2) . '/Resources/Schema');
    }

    /**
     * Finds the components among the PHP classes below a PSR-4 directory.
     *
     * @return list<class-string>
     */
    public function findComponents(string $directory, string $namespace): array
    {
        $components = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relativePath = substr($file->getPathname(), \strlen(rtrim($directory, '/')) + 1, -4);
            $className = rtrim($namespace, '\\') . '\\' . str_replace('/', '\\', $relativePath);
            if (class_exists($className) && $this->isComponent($className)) {
                $components[] = $className;
            }
        }
        sort($components);

        return $components;
    }

    /**
     * @param class-string $className
     */
    public function isComponent(string $className): bool
    {
        foreach (self::EXCLUDED_NAMESPACES as $namespace) {
            if (str_starts_with($className, $namespace)) {
                return false;
            }
        }
        if (!(new \ReflectionClass($className))->isInstantiable()) {
            return false;
        }

        return $this->getType($className) !== null;
    }

    /**
     * @param list<class-string> $classNames
     * @throws \UnexpectedValueException if a component has no identifier or no schema, or documents its options in the docblock
     */
    public function generate(array $classNames): string
    {
        $sections = [];
        $errors = [];
        foreach ($classNames as $className) {
            $type = $this->getType($className);
            if ($type === null) {
                continue;
            }
            $docComment = (new \ReflectionClass($className))->getDocComment();
            $documentation = $this->parser->parse($docComment === false ? '' : $docComment);
            if ($documentation['configuration'] !== null) {
                $errors[] = $className . ': configuration section in the docblock, describe the options in the schema';
            }
            $identifier = $this->getSchemaIdentifier($className);
            if ($identifier === null) {
                $errors[] = $className . ': no #[AsComponent] attribute';
                continue;
            }
            if (!$this->schemas->hasSchema($identifier)) {
                $errors[] = $className . ': no schema components/' . $identifier . '.base.json';
                continue;
            }
            $sections[$type][$className] = ['summary' => $documentation['summary'], 'identifier' => $identifier];
        }
        if ($errors !== []) {
            throw new \UnexpectedValueException(
                'Invalid component documentation:' . \PHP_EOL . implode(\PHP_EOL, $errors),
                1795017601
            );
        }

        return $this->render($sections);
    }

    /**
     * The identifier whose schema documents the options: the first one that
     * is not deprecated, otherwise the first one.
     *
     * @param class-string $className
     */
    private function getSchemaIdentifier(string $className): ?string
    {
        $first = null;
        foreach ((new \ReflectionClass($className))->getAttributes(AsComponent::class) as $attribute) {
            $component = $attribute->newInstance();
            $first ??= $component->identifier;
            if ($component->deprecated === false || $component->deprecated === '') {
                return $component->identifier;
            }
        }

        return $first;
    }

    /**
     * @return ?class-string
     */
    private function getType(string $className): ?string
    {
        foreach (array_keys(self::TYPES) as $interface) {
            if (is_subclass_of($className, $interface)) {
                return $interface;
            }
        }

        return null;
    }

    /**
     * Identifiers declared with `#[AsComponent]`, as Markdown, with a note on
     * deprecated ones.
     *
     * @param class-string $className
     * @return list<string>
     */
    private function getIdentifiers(string $className): array
    {
        $identifiers = [];
        foreach ((new \ReflectionClass($className))->getAttributes(AsComponent::class) as $attribute) {
            $component = $attribute->newInstance();
            $identifier = '`' . $component->identifier . '`';
            if (\is_string($component->deprecated) && $component->deprecated !== '') {
                $identifier .= ' (deprecated, use `' . $component->deprecated . '`)';
            } elseif ($component->deprecated === true) {
                $identifier .= ' (deprecated)';
            }
            $identifiers[] = $identifier;
        }

        return $identifiers;
    }

    /**
     * @param array<class-string, array<class-string, array{summary: string, identifier: string}>> $sections
     */
    private function render(array $sections): string
    {
        $lines = [
            '# Configuration of components',
            '',
            '<!-- Generated by `composer docs:reference` from the schemas in Resources/Schema/ and the class docblocks. Do not edit. -->',
            '',
            'Components are configured in a task by `component` (component identifier,',
            'registered short name or class name; `class` is a synonym) and `config` (the',
            'options listed here). The options are described by the JSON schema of the',
            'component identifier, see [JSON schemas of the components](Schemas.md):',
            '',
            '```yaml',
            'preProcessors:',
            '  10:',
            '    component: processor.set-values@1',
            '    config:',
            '      values:',
            '        pid: 12',
            '```',
            '',
            'Initializers, filters, processors, converters and finishers also accept the',
            'option `disable`: `true`, or a condition with `expression` or',
            '`if.result.hasMessage`. Data sources are never disabled, data targets only if',
            'they implement `DisableableInterface`. See',
            '[Configuration of tasks and sets](README.md#disabling-components).',
        ];
        foreach (self::TYPES as $interface => [$title, $key]) {
            if (!isset($sections[$interface])) {
                continue;
            }
            $lines[] = '';
            $lines[] = '## ' . $title;
            $lines[] = '';
            $lines[] = 'Key in the task: `' . $key . '`';
            foreach ($sections[$interface] as $className => $documentation) {
                $lines[] = '';
                $lines[] = '### ' . substr($className, (int)strrpos($className, '\\') + 1);
                $lines[] = '';
                $lines[] = '`' . $className . '`';
                $identifiers = $this->getIdentifiers($className);
                if ($identifiers !== []) {
                    $lines[] = '';
                    $lines[] = (\count($identifiers) > 1 ? 'Identifiers: ' : 'Identifier: ') . implode(', ', $identifiers);
                }
                if ($documentation['summary'] !== '') {
                    $lines[] = '';
                    $lines[] = $documentation['summary'];
                }
                $lines[] = '';
                $lines[] = 'Options (schema `' . $documentation['identifier'] . '`):';
                $lines[] = '';
                $lines = [...$lines, ...$this->schemas->renderOptions($documentation['identifier'])];
                $examples = $this->schemas->renderExamples($documentation['identifier']);
                if ($examples !== []) {
                    $lines[] = '';
                    $lines[] = 'Examples:';
                    $lines[] = '';
                    $lines = [...$lines, ...$examples];
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }
}
