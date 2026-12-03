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
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;

/**
 * Maps component identifiers (see `ComponentIdentifier`) and free-form short
 * names to component classes.
 *
 * Names are registered per component interface (role), e.g.
 * `PreProcessorInterface::class`. The same name can be used for different
 * roles. Class names are normalised without a leading backslash.
 */
interface ComponentRegistryInterface
{
    /**
     * Registering the same class again for a name does nothing.
     *
     * Throws an `InvalidArgumentException` if the name is empty; if it is
     * already registered for the interface with another class; if it looks
     * like an identifier (contains `@` or starts with a role prefix and a
     * dot) but is not valid; or if it is an identifier whose role prefix
     * does not match the interface.
     *
     * @param class-string<ComponentInterface> $interface
     * @param class-string $className
     * @throws InvalidClassException if the class does not implement the interface
     * @throws InvalidArgumentException if the name is not accepted, see above
     */
    public function register(string $interface, string $name, string $className): void;

    /**
     * Sets the class used if a configuration does not name a class.
     *
     * @param class-string<ComponentInterface> $interface
     * @param class-string $className
     * @throws InvalidClassException if the class does not implement the interface
     */
    public function setDefault(string $interface, string $className): void;

    /**
     * Returns the class for a registered identifier or short name, or for a
     * fully qualified class name. Without a name, the default class is
     * returned. The class is checked against the interface before it is
     * returned.
     *
     * Errors (`InvalidConfigurationException`): no name and no default; a
     * value that looks like an identifier but is not registered for the role
     * (the message lists the identifiers of the role or names the role it is
     * registered for) or is not valid; a class name if the implementation
     * does not allow class names; a class that does not exist or does not
     * implement the interface.
     *
     * @template T of ComponentInterface
     * @param class-string<T> $interface
     * @throws InvalidConfigurationException if no class can be resolved
     * @return class-string<T>
     */
    public function resolve(string $interface, ?string $name = null): string;

    /**
     * @param class-string<ComponentInterface> $interface
     * @return array<string, class-string> short name => class name
     */
    public function getRegistered(string $interface): array;
}
