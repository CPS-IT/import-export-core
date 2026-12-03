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
use Symfony\Component\DependencyInjection\Definition;

/**
 * Registers the services tagged `import_export.component` in the component
 * registry.
 *
 * Tag attributes:
 *
 * * `identifier` (required): component identifier, e.g.
 *   `processor.acme.prefix@1`. The role is taken from its prefix.
 * * `replace` (bool, default false): register the class with
 *   `replace()` instead of `register()`. The strings `true`/`false`,
 *   `1`/`0`, `yes`/`no` and `on`/`off` are accepted, too.
 * * `deprecated` (true or identifier, default false): mark the identifier as
 *   deprecated; an identifier names the one to use instead.
 *
 * Before collecting the tags, the pass adds the tags of `#[AsComponent]` to
 * the definitions of the core components (`CoreServices::COMPONENTS`) that
 * do not have the tag yet, e.g. because they are not autoconfigured.
 *
 * The pass adds `register()`, `replace()` and `deprecate()` calls to the
 * definition of the registry. `register()` and `replace()` calls with
 * literal arguments that the definition has already are part of the checks
 * below. The container build fails if a tag has no valid identifier or
 * invalid `replace` or `deprecated` values, if the class does not implement
 * the interface of the role, if several classes are registered under the
 * same identifier without `replace`, if several classes replace the same
 * identifier, if an identifier is deprecated with different replacements,
 * or if there are tagged services but no registry. Tagging the same class
 * more than once under an identifier is allowed.
 *
 * Classes with `#[AsComponent]` get the tag if their service definition is
 * autoconfigured and `registerAttributeForAutoconfiguration()` was called
 * for the container, or by `tagFromAttributes()`.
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
    public const int MISSING_REGISTRY_EXCEPTION_CODE = 1794230056;
    public const int INVALID_DEPRECATION_EXCEPTION_CODE = 1794230057;
    public const int CONFLICTING_DEPRECATION_EXCEPTION_CODE = 1794230058;
    public const int INVALID_REPLACE_EXCEPTION_CODE = 1794230059;

    private const string REGISTRY_CALL = 'a %s() call on the registry definition "%s"';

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
                $definition->addTag($tag, self::tagAttributes($attribute));
            }
        );
    }

    /**
     * Adds the tags of the `#[AsComponent]` attributes of the classes to their
     * service definitions (service ID = class name), e.g. for definitions
     * without autoconfiguration. Definitions that have the tag already,
     * abstract definitions and classes without a definition are skipped.
     *
     * Call it after the definitions are loaded, e.g. in a compiler pass.
     * `ComponentPass` calls it for the core components.
     *
     * @param iterable<string> $classNames
     */
    public static function tagFromAttributes(ContainerBuilder $container, iterable $classNames, string $tag = self::TAG): void
    {
        foreach ($classNames as $className) {
            if (!$container->hasDefinition($className)) {
                continue;
            }
            $definition = $container->getDefinition($className);
            if ($definition->isAbstract() || $definition->hasTag($tag)) {
                continue;
            }
            $class = self::resolveClass($container, $className, $definition);
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getAttributes(AsComponent::class) as $attribute) {
                $definition->addTag($tag, self::tagAttributes($attribute->newInstance()));
            }
        }
    }

    public function process(ContainerBuilder $container): void
    {
        self::tagFromAttributes($container, CoreServices::COMPONENTS, $this->tag);

        $tagged = array_filter(
            $container->findTaggedServiceIds($this->tag),
            static fn (string $serviceId): bool => !$container->getDefinition($serviceId)->isAbstract(),
            ARRAY_FILTER_USE_KEY
        );
        if (!$container->has($this->registryId)) {
            if ($tagged === []) {
                return;
            }
            throw new InvalidArgumentException(
                \sprintf(
                    'Services are tagged "%s" (%s), but the container has no component registry "%s". '
                    . 'Define the registry service, e.g. with CoreServices::configure(), or pass its ID to ComponentPass.',
                    $this->tag,
                    implode(', ', \array_slice(array_keys($tagged), 0, 3)) . (\count($tagged) > 3 ? ', ...' : ''),
                    $this->registryId
                ),
                self::MISSING_REGISTRY_EXCEPTION_CODE
            );
        }

        $registry = $container->findDefinition($this->registryId);
        $entries = [];
        $existing = $this->collectExistingCalls($registry, $entries);
        $this->collectTags($container, $tagged, $entries);
        ksort($entries);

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
                        'Component identifier "%s" is replaced by several classes: %s. Only one class may replace an identifier; '
                        . 'remove "replace" from all but one of them.',
                        $identifier,
                        $this->describe($entry['replace'])
                    ),
                    self::DUPLICATE_REPLACEMENT_EXCEPTION_CODE
                );
            }
            foreach (['register', 'replace'] as $method) {
                foreach (array_keys($entry[$method]) as $className) {
                    if (!isset($existing[$identifier][$method][$className])) {
                        $registry->addMethodCall($method, [$interface, $identifier, $className]);
                    }
                }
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
     * @return array{identifier: string, replace: bool, deprecated: bool|string}
     */
    private static function tagAttributes(AsComponent $attribute): array
    {
        return [
            'identifier' => $attribute->identifier,
            'replace' => $attribute->replace,
            'deprecated' => $attribute->deprecated,
        ];
    }

    /**
     * The class of a definition; a child definition without own class
     * inherits the class of its parent.
     */
    private static function resolveClass(ContainerBuilder $container, string $serviceId, Definition $definition): string
    {
        $class = $definition->getClass();
        while ($class === null && $definition instanceof ChildDefinition && $container->hasDefinition($definition->getParent())) {
            $definition = $container->getDefinition($definition->getParent());
            $class = $definition->getClass();
        }
        $class = $container->getParameterBag()->resolveValue($class ?? $serviceId);

        return ltrim(\is_string($class) ? $class : $serviceId, '\\');
    }

    /**
     * Reads `register()` and `replace()` calls with literal arguments and a
     * component identifier as name.
     *
     * @param array<string, array{register: array<string, string>, replace: array<string, string>, deprecated: bool|string}> $entries
     * @return array<string, array<string, array<string, true>>> identifier => method => class name => true
     */
    private function collectExistingCalls(Definition $registry, array &$entries): array
    {
        $existing = [];
        foreach ($registry->getMethodCalls() as [$method, $arguments]) {
            if ($method !== 'register' && $method !== 'replace') {
                continue;
            }
            $arguments = array_values($arguments);
            if (\count($arguments) !== 3 || !\is_string($arguments[0]) || !\is_string($arguments[1]) || !\is_string($arguments[2])) {
                continue;
            }
            [$interface, $name, $className] = $arguments;
            $identifier = ComponentIdentifier::tryFromString($name);
            if ($identifier === null || $identifier->role->interface() !== ltrim($interface, '\\')) {
                continue;
            }
            $className = ltrim($className, '\\');
            $value = $identifier->toString();
            $entries[$value] ??= ['register' => [], 'replace' => [], 'deprecated' => false];
            $entries[$value][$method][$className] ??= \sprintf(self::REGISTRY_CALL, $method, $this->registryId);
            $existing[$value][$method][$className] = true;
        }

        return $existing;
    }

    /**
     * @param array<string, list<array<mixed>>> $tagged service ID => tags
     * @param array<string, array{register: array<string, string>, replace: array<string, string>, deprecated: bool|string}> $entries
     *                                                                                                                                identifier => class names => service IDs
     */
    private function collectTags(ContainerBuilder $container, array $tagged, array &$entries): void
    {
        foreach ($tagged as $serviceId => $tags) {
            $className = self::resolveClass($container, $serviceId, $container->getDefinition($serviceId));

            foreach ($tags as $attributes) {
                $identifier = $this->getIdentifier($serviceId, $attributes);
                $this->assertClass($serviceId, $className, $identifier);
                $value = $identifier->toString();

                $key = $this->getReplace($serviceId, $value, $attributes) ? 'replace' : 'register';
                $entries[$value] ??= ['register' => [], 'replace' => [], 'deprecated' => false];
                $entries[$value][$key][$className] ??= 'service "' . $serviceId . '"';

                $deprecated = $this->getDeprecated($serviceId, $value, $attributes);
                $current = $entries[$value]['deprecated'];
                if (\is_string($deprecated) && \is_string($current) && $deprecated !== $current) {
                    throw new InvalidArgumentException(
                        \sprintf(
                            'Component identifier "%s" is deprecated with different replacements: "%s" and "%s" (service "%s").',
                            $value,
                            $current,
                            $deprecated,
                            $serviceId
                        ),
                        self::CONFLICTING_DEPRECATION_EXCEPTION_CODE
                    );
                }
                if (\is_string($deprecated) || ($deprecated === true && $current === false)) {
                    $entries[$value]['deprecated'] = $deprecated;
                }
            }
        }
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

    /**
     * @param array<mixed> $attributes
     */
    private function getReplace(string $serviceId, string $identifier, array $attributes): bool
    {
        $value = $attributes['replace'] ?? false;
        if (\is_string($value)) {
            $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if (!\is_bool($value)) {
            throw new InvalidArgumentException(
                \sprintf('The attribute "replace" of the tag "%s" of service "%s" (component "%s") must be a boolean.', $this->tag, $serviceId, $identifier),
                self::INVALID_REPLACE_EXCEPTION_CODE
            );
        }

        return $value;
    }

    /**
     * @param array<mixed> $attributes
     */
    private function getDeprecated(string $serviceId, string $identifier, array $attributes): bool|string
    {
        $value = $attributes['deprecated'] ?? false;
        if (\is_bool($value) || (\is_string($value) && ComponentIdentifier::isValid($value))) {
            return $value;
        }

        throw new InvalidArgumentException(
            \sprintf(
                'The attribute "deprecated" of the tag "%s" of service "%s" (component "%s") must be true, false or the identifier '
                . 'of the replacement, e.g. "processor.acme.prefix@2"; got %s.',
                $this->tag,
                $serviceId,
                $identifier,
                \is_string($value) ? '"' . $value . '"' : get_debug_type($value)
            ),
            self::INVALID_DEPRECATION_EXCEPTION_CODE
        );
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
     * @param array<string, string> $classes class name => source (service or registry call)
     */
    private function describe(array $classes): string
    {
        $descriptions = [];
        foreach ($classes as $className => $source) {
            $descriptions[] = \sprintf('"%s" (%s)', $className, $source);
        }

        return implode(', ', $descriptions);
    }
}
