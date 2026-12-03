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

namespace CPSIT\ImportExportCore\DependencyInjection;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Factory\ComponentIdentifier;
use CPSIT\ImportExportCore\Factory\ComponentRegistry;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyComponents;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Registers the services tagged `import_export.component` in the component
 * registry.
 *
 * Tag attributes:
 *
 * * `identifier` (required): component identifier, e.g.
 *   `processor.acme.prefix@1`. The role is taken from its prefix.
 * * `replace` (bool, default false): register the class with
 *   `replace()` instead of `register()`.
 * * `deprecated` (bool or string, default false): mark the identifier as
 *   deprecated; a string names the identifier to use instead.
 *
 * The pass adds `register()`, `replace()` and `deprecate()` calls to the
 * definition of the registry. It fails while the container is built if a
 * tag has no valid identifier, if the class does not implement the
 * interface of the role, if several classes are registered under the same
 * identifier without `replace`, or if several classes replace the same
 * identifier. Tagging the same class more than once under an identifier is
 * allowed.
 *
 * Classes with `#[AsComponent]` get the tag if their service definition is
 * autoconfigured and `registerAttributeForAutoconfiguration()` was called
 * for the container.
 */
final class ComponentPass implements CompilerPassInterface
{
    public const string TAG = 'import_export.component';

    public const int MISSING_IDENTIFIER_EXCEPTION_CODE = 1794230050;
    public const int INVALID_IDENTIFIER_EXCEPTION_CODE = 1794230051;
    public const int MISSING_CLASS_EXCEPTION_CODE = 1794230052;
    public const int ROLE_MISMATCH_EXCEPTION_CODE = 1794230053;
    public const int DUPLICATE_IDENTIFIER_EXCEPTION_CODE = 1794230054;
    public const int DUPLICATE_REPLACEMENT_EXCEPTION_CODE = 1794230055;

    public function __construct(
        private readonly string $registryId = ComponentRegistry::class,
        private readonly string $tag = self::TAG,
    ) {
    }

    /**
     * Maps `#[AsComponent]` to the tag for autoconfigured services.
     */
    public static function registerAttributeForAutoconfiguration(ContainerBuilder $container, string $tag = self::TAG): void
    {
        $container->registerAttributeForAutoconfiguration(
            AsComponent::class,
            static function (ChildDefinition $definition, AsComponent $attribute) use ($tag): void {
                $definition->addTag($tag, [
                    'identifier' => $attribute->identifier,
                    'replace' => $attribute->replace,
                    'deprecated' => $attribute->deprecated,
                ]);
            }
        );
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has($this->registryId)) {
            return;
        }

        $entries = $this->collect($container);
        ksort($entries);

        $registry = $container->findDefinition($this->registryId);
        $deprecations = [];
        foreach ($entries as $identifier => $entry) {
            $interface = ComponentIdentifier::fromString($identifier)->role->interface();
            if (\count($entry['register']) > 1) {
                throw new InvalidArgumentException(
                    \sprintf(
                        'Component identifier "%s" is registered by several classes: %s. '
                        . 'Use the identifier of a single class, or set "replace: true" on the class that overrides the others.',
                        $identifier,
                        $this->describe($entry['register'])
                    ),
                    self::DUPLICATE_IDENTIFIER_EXCEPTION_CODE
                );
            }
            if (\count($entry['replace']) > 1) {
                throw new InvalidArgumentException(
                    \sprintf(
                        'Component identifier "%s" is replaced by several classes: %s. Only one class may replace an identifier.',
                        $identifier,
                        $this->describe($entry['replace'])
                    ),
                    self::DUPLICATE_REPLACEMENT_EXCEPTION_CODE
                );
            }
            foreach (array_keys($entry['register']) as $className) {
                $registry->addMethodCall('register', [$interface, $identifier, $className]);
            }
            foreach (array_keys($entry['replace']) as $className) {
                $registry->addMethodCall('replace', [$interface, $identifier, $className]);
            }
            if ($entry['deprecated'] !== false) {
                $deprecations[] = [$interface, $identifier, \is_string($entry['deprecated']) ? $entry['deprecated'] : null];
            }
        }
        foreach ($deprecations as $arguments) {
            $registry->addMethodCall('deprecate', $arguments);
        }
    }

    /**
     * @return array<string, array{register: array<string, string>, replace: array<string, string>, deprecated: bool|string}>
     *                                                                                                                        identifier => class names => service IDs
     */
    private function collect(ContainerBuilder $container): array
    {
        $entries = [];
        foreach ($container->findTaggedServiceIds($this->tag) as $serviceId => $tags) {
            $definition = $container->getDefinition($serviceId);
            if ($definition->isAbstract()) {
                continue;
            }
            $className = $container->getParameterBag()->resolveValue($definition->getClass() ?? $serviceId);
            $className = ltrim(\is_string($className) ? $className : $serviceId, '\\');

            foreach ($tags as $attributes) {
                $identifier = $this->getIdentifier($serviceId, $attributes);
                $this->assertClass($serviceId, $className, $identifier);

                $key = !empty($attributes['replace']) ? 'replace' : 'register';
                $value = $identifier->toString();
                $entries[$value] ??= ['register' => [], 'replace' => [], 'deprecated' => false];
                $entries[$value][$key][$className] ??= $serviceId;

                $deprecated = $attributes['deprecated'] ?? false;
                if (\is_string($deprecated) && $deprecated !== '') {
                    $entries[$value]['deprecated'] = $deprecated;
                } elseif ($deprecated === true && $entries[$value]['deprecated'] === false) {
                    $entries[$value]['deprecated'] = true;
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<mixed> $attributes
     */
    private function getIdentifier(string $serviceId, array $attributes): ComponentIdentifier
    {
        $value = $attributes['identifier'] ?? null;
        if (!\is_string($value) || $value === '') {
            throw new InvalidArgumentException(
                \sprintf(
                    'Service "%s" has the tag "%s" without the attribute "identifier". '
                    . 'Add an identifier, e.g. {identifier: "processor.acme.prefix@1"}.',
                    $serviceId,
                    $this->tag
                ),
                self::MISSING_IDENTIFIER_EXCEPTION_CODE
            );
        }

        $identifier = ComponentIdentifier::tryFromString($value);
        if ($identifier === null) {
            throw new InvalidArgumentException(
                \sprintf(
                    'Service "%s" has the tag "%s" with the invalid identifier "%s". '
                    . 'Expected "<role>.<name>@<major>" or "<role>.<vendor>.<name>@<major>", e.g. "processor.acme.prefix@1".',
                    $serviceId,
                    $this->tag,
                    $value
                ),
                self::INVALID_IDENTIFIER_EXCEPTION_CODE
            );
        }

        return $identifier;
    }

    private function assertClass(string $serviceId, string $className, ComponentIdentifier $identifier): void
    {
        if (!class_exists($className)) {
            throw new InvalidArgumentException(
                \sprintf('Class "%s" of service "%s" (component "%s") does not exist.', $className, $serviceId, $identifier),
                self::MISSING_CLASS_EXCEPTION_CODE
            );
        }

        $interface = $identifier->role->interface();
        if (!LegacyComponents::isCompatible($className, $interface)) {
            throw new InvalidArgumentException(
                \sprintf(
                    'Class "%s" of service "%s" cannot be registered as "%s": the prefix "%s" requires "%s".',
                    $className,
                    $serviceId,
                    $identifier,
                    $identifier->role->prefix(),
                    $interface
                ),
                self::ROLE_MISMATCH_EXCEPTION_CODE
            );
        }
    }

    /**
     * @param array<string, string> $classes class name => service ID
     */
    private function describe(array $classes): string
    {
        $descriptions = [];
        foreach ($classes as $className => $serviceId) {
            $descriptions[] = $className === $serviceId
                ? '"' . $className . '"'
                : \sprintf('"%s" (service "%s")', $className, $serviceId);
        }

        return implode(', ', $descriptions);
    }
}
