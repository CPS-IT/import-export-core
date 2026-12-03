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

namespace CPSIT\ImportExportCore\Factory;

use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Exception\InvalidClassException;
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyComponents;

/**
 * Names are either component identifiers (see `ComponentIdentifier`) or
 * free-form short names, e.g. `mapFields`. A name that looks like an
 * identifier (it contains `@` or starts with a role prefix and a dot) must be
 * a valid identifier whose role matches the interface it is registered for.
 *
 * Classes implementing the deprecated counterpart of a pipeline interface
 * (`CPSIT\\ImportExportCore\\Component\\`) are accepted for that interface.
 * Identifiers can only be registered for the interfaces of `ComponentRole`.
 *
 * With `$allowClassNames = false`, `resolve()` accepts only registered names
 * and the default class of a role.
 */
final class ComponentRegistry implements ComponentIdentifierRegistryInterface
{
    public const int DUPLICATE_NAME_EXCEPTION_CODE = 1794230042;
    public const int ROLE_MISMATCH_EXCEPTION_CODE = 1794230043;
    public const int NOT_REGISTERED_EXCEPTION_CODE = 1794230044;
    public const int UNKNOWN_IDENTIFIER_EXCEPTION_CODE = 1794230045;
    public const int REGISTERED_FOR_OTHER_ROLE_EXCEPTION_CODE = 1794230046;
    public const int INVALID_IDENTIFIER_EXCEPTION_CODE = 1794230047;
    public const int CLASS_NAMES_NOT_ALLOWED_EXCEPTION_CODE = 1794230048;

    /**
     * @var array<string, array<string, class-string>>
     */
    private array $classes = [];

    /**
     * @var array<string, array<string, string|null>> interface => name => replacement
     */
    private array $deprecated = [];

    /**
     * @var array<string, array<string, true>> interface => name => true
     */
    private array $replaced = [];

    /**
     * @var array<string, class-string>
     */
    private array $defaults = [];

    public function __construct(private readonly bool $allowClassNames = true)
    {
    }

    public function register(string $interface, string $name, string $className): void
    {
        $className = $this->normalizeClassName($className);
        $this->assertValidName($interface, $name);
        $this->assertImplements($interface, $className);

        if (isset($this->replaced[$interface][$name])) {
            return;
        }

        $registered = $this->classes[$interface][$name] ?? null;
        if ($registered === $className) {
            return;
        }
        if ($registered !== null) {
            throw new InvalidArgumentException(
                \sprintf(
                    'Component "%s" is already registered for %s with class "%s"; cannot register "%s". '
                    . 'Use replace() to override it.',
                    $name,
                    $this->describeRole($interface),
                    $registered,
                    $className
                ),
                self::DUPLICATE_NAME_EXCEPTION_CODE
            );
        }

        $this->classes[$interface][$name] = $className;
    }

    public function replace(string $interface, string $name, string $className): void
    {
        $className = $this->normalizeClassName($className);
        $this->assertValidName($interface, $name);
        $this->assertImplements($interface, $className);
        $this->classes[$interface][$name] = $className;
        $this->replaced[$interface][$name] = true;
    }

    public function deprecate(string $interface, string $name, ?string $replacement = null): void
    {
        if (!isset($this->classes[$interface][$name])) {
            throw new InvalidArgumentException(
                \sprintf('Component "%s" is not registered for %s and cannot be deprecated.', $name, $this->describeRole($interface)),
                self::NOT_REGISTERED_EXCEPTION_CODE
            );
        }
        $this->deprecated[$interface][$name] = $replacement;
    }

    public function setDefault(string $interface, string $className): void
    {
        $className = $this->normalizeClassName($className);
        $this->assertImplements($interface, $className);
        $this->defaults[$interface] = $className;
    }

    public function resolve(string $interface, ?string $name = null): string
    {
        if ($name === null || $name === '') {
            $className = $this->defaults[$interface] ?? null;
            if ($className === null) {
                throw new InvalidConfigurationException(
                    \sprintf('Missing class for component of type "%s" and no default is registered.', $interface),
                    1794230003
                );
            }
        } elseif (isset($this->classes[$interface][$name])) {
            $className = $this->classes[$interface][$name];
            $this->triggerDeprecation($interface, $name);
        } elseif (ComponentIdentifier::looksLikeIdentifier($name)) {
            throw $this->createUnknownIdentifierException($interface, $name);
        } elseif (!$this->allowClassNames) {
            throw new InvalidConfigurationException(
                \sprintf(
                    'Component "%s" is not registered for %s (class names are not allowed). %s',
                    $name,
                    $this->describeRole($interface),
                    $this->describeAvailable($interface, true)
                ),
                self::CLASS_NAMES_NOT_ALLOWED_EXCEPTION_CODE
            );
        } else {
            $className = $name;
        }

        if (!class_exists($className)) {
            throw new InvalidConfigurationException(
                \sprintf('Class "%s" for component of type "%s" does not exist.', $className, $interface),
                1794230004
            );
        }
        if (!LegacyComponents::isCompatible($className, $interface)) {
            throw new InvalidConfigurationException(
                \sprintf('Class "%s" must implement "%s".', $className, $interface),
                1794230005
            );
        }

        return $className;
    }

    public function getRegistered(string $interface): array
    {
        return $this->classes[$interface] ?? [];
    }

    public function identifierOf(string $interface, string $className): ?string
    {
        $className = $this->normalizeClassName($className);
        $candidates = [];
        foreach ($this->classes[$interface] ?? [] as $name => $registered) {
            $name = (string)$name;
            $identifier = ComponentIdentifier::tryFromString($name);
            if ($registered === $className && $identifier !== null) {
                $candidates[] = [
                    'name' => $name,
                    'deprecated' => \array_key_exists($name, $this->deprecated[$interface] ?? []),
                    'major' => $identifier->major,
                ];
            }
        }
        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (array $a, array $b): int => [$a['deprecated'], $b['major'], $a['name']]
            <=> [$b['deprecated'], $a['major'], $b['name']]);

        return $candidates[0]['name'];
    }

    private function assertValidName(string $interface, string $name): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('The name of a component must not be empty.', 1794230002);
        }
        if (!ComponentIdentifier::looksLikeIdentifier($name)) {
            return;
        }

        $identifier = ComponentIdentifier::fromString($name);
        $role = ComponentRole::tryFromInterface($interface);
        if ($role !== $identifier->role) {
            throw new InvalidArgumentException(
                \sprintf(
                    'Identifier "%s" has the prefix of role "%s" and cannot be registered for "%s"%s.',
                    $name,
                    $identifier->role->prefix(),
                    $interface,
                    $role !== null ? ' (role "' . $role->prefix() . '")' : ''
                ),
                self::ROLE_MISMATCH_EXCEPTION_CODE
            );
        }
    }

    private function assertImplements(string $interface, string $className): void
    {
        if (!LegacyComponents::isCompatible($className, $interface)) {
            throw new InvalidClassException(
                \sprintf('Class "%s" must implement "%s".', $className, $interface),
                1794230006
            );
        }
    }

    private function triggerDeprecation(string $interface, string $name): void
    {
        if (!\array_key_exists($name, $this->deprecated[$interface] ?? [])) {
            return;
        }
        $replacement = $this->deprecated[$interface][$name];
        trigger_error(
            \sprintf(
                'Component "%s" is deprecated%s.',
                $name,
                $replacement !== null && $replacement !== '' ? ', use "' . $replacement . '" instead' : ''
            ),
            E_USER_DEPRECATED
        );
    }

    private function createUnknownIdentifierException(string $interface, string $name): InvalidConfigurationException
    {
        $otherRoles = [];
        foreach ($this->classes as $otherInterface => $names) {
            if ($otherInterface !== $interface && isset($names[$name])) {
                $otherRoles[] = $this->describeRole($otherInterface);
            }
        }
        if ($otherRoles !== []) {
            return new InvalidConfigurationException(
                \sprintf(
                    'Component "%s" is registered for %s, not for %s.',
                    $name,
                    implode(', ', $otherRoles),
                    $this->describeRole($interface)
                ),
                self::REGISTERED_FOR_OTHER_ROLE_EXCEPTION_CODE
            );
        }

        if (!ComponentIdentifier::isValid($name)) {
            return new InvalidConfigurationException(
                \sprintf(
                    'Invalid component identifier "%s". Expected "<role>.<name>@<major>" or "<role>.<vendor>.<name>@<major>", e.g. "processor.set-values@1". %s',
                    $name,
                    $this->describeAvailable($interface)
                ),
                self::INVALID_IDENTIFIER_EXCEPTION_CODE
            );
        }

        $hint = '';
        $identifier = ComponentIdentifier::fromString($name);
        if ($identifier->role !== ComponentRole::tryFromInterface($interface)) {
            $hint = \sprintf(
                ' The prefix "%s" belongs to role "%s" (task key "%s").',
                $identifier->role->prefix(),
                $identifier->role->prefix(),
                $identifier->role->taskKey()
            );
        }

        return new InvalidConfigurationException(
            \sprintf(
                'Component "%s" is not registered for %s.%s %s',
                $name,
                $this->describeRole($interface),
                $hint,
                $this->describeAvailable($interface)
            ),
            self::UNKNOWN_IDENTIFIER_EXCEPTION_CODE
        );
    }

    private function describeAvailable(string $interface, bool $withShortNames = false): string
    {
        $identifiers = [];
        $shortNames = [];
        foreach (array_keys($this->classes[$interface] ?? []) as $name) {
            $name = (string)$name;
            if (ComponentIdentifier::isValid($name)) {
                $identifiers[] = $name;
            } else {
                $shortNames[] = $name;
            }
        }
        sort($identifiers);
        sort($shortNames);

        $description = $identifiers === []
            ? \sprintf('No identifiers are registered for %s.', $this->describeRole($interface))
            : \sprintf('Available identifiers: %s.', implode(', ', $identifiers));
        if ($withShortNames && $shortNames !== []) {
            $description .= \sprintf(' Available short names: %s.', implode(', ', $shortNames));
        }

        return $description;
    }

    /**
     * @return class-string
     */
    private function normalizeClassName(string $className): string
    {
        /** @var class-string */
        return ltrim($className, '\\');
    }

    private function describeRole(string $interface): string
    {
        $role = ComponentRole::tryFromInterface($interface);
        if ($role === null) {
            return '"' . $interface . '"';
        }

        return \sprintf('role "%s" (task key "%s")', $role->prefix(), $role->taskKey());
    }
}
