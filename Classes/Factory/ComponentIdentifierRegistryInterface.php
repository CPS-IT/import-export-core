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

use CPSIT\ImportExportCore\Component\ComponentInterface;
use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Exception\InvalidClassException;

/**
 * A registry that manages component identifiers (see `ComponentIdentifier`):
 * explicit replacement, deprecation and reverse lookup.
 *
 * Separate from `ComponentRegistryInterface`, so that existing
 * implementations of that interface keep working.
 */
interface ComponentIdentifierRegistryInterface extends ComponentRegistryInterface
{
    /**
     * Registers a name like `register()`, but replaces a class that is
     * already registered under the name instead of throwing. The class only
     * has to implement the role's interface; it does not have to extend the
     * class it replaces. A replacement should accept all options of the
     * replaced component, because configurations using the identifier expect
     * them. A deprecation of the name is kept.
     *
     * The order of the calls does not matter: a later `register()` of a
     * replaced name validates the name and the class, but keeps the
     * replacement. If `replace()` is called several times for a name, the
     * last call wins.
     *
     * @param class-string<ComponentInterface> $interface
     * @param class-string $className
     * @throws InvalidClassException if the class does not implement the interface
     * @throws InvalidArgumentException if the name is not accepted (empty, invalid identifier, identifier of another role)
     */
    public function replace(string $interface, string $name, string $className): void;

    /**
     * Marks a registered name as deprecated. Resolving it triggers an
     * `E_USER_DEPRECATED` error that names the replacement, if given.
     *
     * @param class-string<ComponentInterface> $interface
     * @throws InvalidArgumentException if the name is not registered
     */
    public function deprecate(string $interface, string $name, ?string $replacement = null): void;

    /**
     * Returns the identifier registered for a class in a role, or null.
     *
     * Only names in the format of `ComponentIdentifier` are considered. If a
     * class is registered under several identifiers, a not deprecated one is
     * preferred, then the highest major version.
     *
     * @param class-string<ComponentInterface> $interface
     */
    public function identifierOf(string $interface, string $className): ?string;
}
