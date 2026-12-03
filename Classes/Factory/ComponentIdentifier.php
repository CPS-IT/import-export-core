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

/**
 * Short, versioned name of a component, e.g. `processor.set-values@1`.
 *
 * Format: `<role>.<name>@<major>` or, for components of third parties,
 * `<role>.<vendor>.<name>@<major>`.
 *
 * * `<role>` is the prefix of a `ComponentRole`, e.g. `source` or
 *   `post-processor`.
 * * `<vendor>` and `<name>` consist of lowercase ASCII letters and digits;
 *   single hyphens may separate groups of them (`set-values`, `l10n-parent`).
 *   A segment does not start or end with a hyphen and has no two hyphens in a
 *   row.
 * * `<major>` is the major version of the configuration contract of the
 *   component: an integer from 1 to 999999999 without leading zeros. It is
 *   required.
 *
 * The two-segment form is reserved for the core library and the packages
 * maintained with it.
 */
final readonly class ComponentIdentifier implements \Stringable
{
    public const int INVALID_IDENTIFIER_EXCEPTION_CODE = 1794230041;

    private const string SEGMENT = '[a-z0-9]+(?:-[a-z0-9]+)*';

    private function __construct(
        public ComponentRole $role,
        public ?string $vendor,
        public string $name,
        public int $major,
    ) {
    }

    /**
     * @throws InvalidArgumentException if the value is not a valid identifier
     */
    public static function fromString(string $identifier): self
    {
        $parsed = self::tryFromString($identifier);
        if ($parsed === null) {
            throw new InvalidArgumentException(
                \sprintf(
                    'Invalid component identifier "%s". Expected "<role>.<name>@<major>" or "<role>.<vendor>.<name>@<major>", '
                    . 'with role one of %s, lowercase letters, digits and single hyphens in vendor and name, '
                    . 'and a major version from 1, e.g. "processor.set-values@1".',
                    $identifier,
                    implode(', ', array_map(static fn (ComponentRole $role): string => $role->prefix(), ComponentRole::cases()))
                ),
                self::INVALID_IDENTIFIER_EXCEPTION_CODE
            );
        }

        return $parsed;
    }

    public static function tryFromString(string $identifier): ?self
    {
        if (preg_match(self::pattern(), $identifier, $matches) !== 1) {
            return null;
        }

        $role = ComponentRole::from($matches[1]);
        $major = (int)$matches[4];
        if ($matches[3] !== '') {
            return new self($role, $matches[2], $matches[3], $major);
        }

        return new self($role, null, $matches[2], $major);
    }

    private static function pattern(): string
    {
        static $pattern = null;
        if ($pattern === null) {
            $roles = implode('|', array_map(
                static fn (ComponentRole $role): string => preg_quote($role->prefix(), '/'),
                ComponentRole::cases()
            ));
            $pattern = '/^(' . $roles . ')\.(' . self::SEGMENT . ')(?:\.(' . self::SEGMENT . '))?@([1-9][0-9]{0,8})$/D';
        }

        return $pattern;
    }

    public static function isValid(string $identifier): bool
    {
        return self::tryFromString($identifier) !== null;
    }

    /**
     * Tells if a value is meant as an identifier rather than as a class name
     * or a free-form short name: it contains no backslash and contains `@` or
     * starts with a role prefix followed by a dot. Such a value must be a
     * valid identifier.
     */
    public static function looksLikeIdentifier(string $value): bool
    {
        if (str_contains($value, '\\')) {
            return false;
        }
        if (str_contains($value, '@')) {
            return true;
        }
        foreach (ComponentRole::cases() as $role) {
            if (str_starts_with($value, $role->prefix() . '.')) {
                return true;
            }
        }

        return false;
    }

    public function toString(): string
    {
        return $this->role->prefix() . '.'
            . ($this->vendor !== null ? $this->vendor . '.' : '')
            . $this->name . '@' . $this->major;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
