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
use CPSIT\ImportExportCore\Exception\InvalidConfigurationException;
use CPSIT\ImportExportCore\IdentifiableInterface;
use CPSIT\ImportExportCore\Pipeline\Legacy\LegacyComponents;
use CPSIT\ImportExportCore\Schema\ComponentConfigurationValidatorInterface;

/**
 * Components implementing the deprecated counterpart of a pipeline interface
 * are wrapped in an adapter.
 *
 * With a configuration validator, the `config` map of a component is
 * validated against the schema of its identifier before the component is
 * created. The identifier is the name in `class`/`component` if it is a
 * valid identifier, otherwise the identifier registered for the class
 * (`ComponentIdentifierRegistryInterface::identifierOf()`). Components
 * without identifier or schema are not validated.
 */
final class ComponentFactory implements ComponentFactoryInterface
{
    public const int CLASS_AND_COMPONENT_EXCEPTION_CODE = 1794230049;
    public const int SCHEMA_VIOLATION_EXCEPTION_CODE = 1796136001;

    private readonly InstantiatorInterface $instantiator;

    public function __construct(
        private readonly ComponentRegistryInterface $registry,
        ?InstantiatorInterface $instantiator = null,
        private readonly ?ComponentConfigurationValidatorInterface $configurationValidator = null,
    ) {
        $this->instantiator = $instantiator ?? new Instantiator();
    }

    public function create(string $interface, array $settings, ?string $context = null): ComponentInterface
    {
        $class = $this->valueOrNull($settings['class'] ?? null);
        $component = $this->valueOrNull($settings['component'] ?? null);
        if ($class !== null && $component !== null) {
            throw new InvalidConfigurationException(
                \sprintf('Options "class" and "component" must not both be set%s; "component" is a synonym of "class".', $this->describe($context)),
                self::CLASS_AND_COMPONENT_EXCEPTION_CODE
            );
        }
        $key = $component !== null ? 'component' : 'class';
        $name = $component ?? $class;
        if ($name !== null && !\is_string($name)) {
            throw new InvalidConfigurationException(
                \sprintf('Option "%s" must be a string%s.', $key, $this->describe($context)),
                1794230011
            );
        }
        $configuration = $settings['config'] ?? [];
        if (!\is_array($configuration)) {
            throw new InvalidConfigurationException(
                \sprintf('Option "config" must be an array%s.', $this->describe($context)),
                1794230012
            );
        }

        try {
            $className = $this->registry->resolve($interface, $name);
        } catch (InvalidConfigurationException $exception) {
            throw new InvalidConfigurationException(
                $exception->getMessage() . ($context !== null ? ' Task: ' . $context . '.' : ''),
                $exception->getCode(),
                $exception
            );
        }

        $this->validateConfiguration($interface, $name, $className, $configuration, $context);

        $component = $this->instantiator->instantiate($className);

        if ($component instanceof IdentifiableInterface && isset($settings['identifier'])) {
            if (!\is_string($settings['identifier'])) {
                throw new InvalidConfigurationException(
                    \sprintf('Option "identifier" must be a string%s.', $this->describe($context)),
                    1794230013
                );
            }
            $component->setIdentifier($settings['identifier']);
        }

        if (method_exists($component, 'setConfiguration')) {
            /** @var array<string, mixed> $configuration */
            $component->setConfiguration($configuration);
        }

        $component = LegacyComponents::adapt($component, $interface);
        if (!$component instanceof $interface) {
            throw new InvalidConfigurationException(
                \sprintf('Class "%s" must implement "%s"%s.', $className, $interface, $this->describe($context)),
                1794230014
            );
        }

        return $component;
    }

    /**
     * @param class-string<ComponentInterface> $interface
     * @param array<array-key, mixed> $configuration
     * @throws InvalidConfigurationException if the configuration violates the schema
     */
    private function validateConfiguration(string $interface, ?string $name, string $className, array $configuration, ?string $context): void
    {
        if ($this->configurationValidator === null) {
            return;
        }
        $identifier = $name !== null && ComponentIdentifier::isValid($name) ? $name : null;
        if ($identifier === null && $this->registry instanceof ComponentIdentifierRegistryInterface) {
            $identifier = $this->registry->identifierOf($interface, $className);
        }
        if ($identifier === null || !$this->configurationValidator->hasSchema($identifier)) {
            return;
        }
        $violations = $this->configurationValidator->validate($identifier, $configuration);
        if ($violations === []) {
            return;
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = $violation->describePath() . ': ' . $violation->message;
        }
        throw new InvalidConfigurationException(
            \sprintf(
                'Invalid configuration of component "%s" (class "%s")%s: %s',
                $identifier,
                $className,
                $this->describe($context),
                implode(' ', array_map(static fn (string $message): string => rtrim($message, '.') . '.', $messages))
            ),
            self::SCHEMA_VIOLATION_EXCEPTION_CODE
        );
    }

    /**
     * `null`, `''` and `false` count as not set.
     */
    private function valueOrNull(mixed $value): mixed
    {
        return $value === null || $value === '' || $value === false ? null : $value;
    }

    private function describe(?string $context): string
    {
        return $context !== null ? ' in task "' . $context . '"' : '';
    }
}
