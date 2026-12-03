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

namespace CPSIT\ImportExportCore\Configuration;

use CPSIT\ImportExportCore\Exception\FileNotFoundException;
use CPSIT\ImportExportCore\Exception\ParseException;
use CPSIT\ImportExportCore\Factory\ComponentRole;

/**
 * Manages configuration from multiple sources.
 */
class ConfigurationHandler implements TransferConfigurationInterface, ConfigurationHandlerInterface
{
    /**
     * @var array<string, mixed>
     */
    private array $configuration = [];

    /**
     * Add configuration from a loader
     *
     * The new configuration is merged into the existing one: associative
     * arrays are merged recursively, scalar values and lists of the new
     * configuration replace existing ones. If a component (`source`,
     * `target` or an entry of a component list of a task) in the new
     * configuration sets `class` or `component` (not null), the other key is
     * removed from the existing component, because both name the component.
     *
     * @param ConfigurationLoaderInterface $loader
     * @param string $path Path to configuration file
     * @throws FileNotFoundException
     * @throws ParseException
     * @return self
     */
    public function addConfiguration(ConfigurationLoaderInterface $loader, string $path): self
    {
        $newConfig = $loader->load($path);
        $this->configuration = self::merge(
            self::removeReplacedComponentKeys($this->configuration, $newConfig),
            $newConfig
        );
        return $this;
    }

    /**
     * Get import/export tasks
     *
     * @return array<string, array<string, mixed>>
     */
    public function getTasks(): array
    {
        $tasks = [];

        if (isset($this->configuration['import']['tasks'])) {
            $tasks['import'] = $this->configuration['import']['tasks'];
        }

        if (isset($this->configuration['export']['tasks'])) {
            $tasks['export'] = $this->configuration['export']['tasks'];
        }

        return $tasks;
    }

    /**
     * Get import/export sets
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSets(): array
    {
        $sets = [];

        if (isset($this->configuration['import']['sets'])) {
            $sets['import'] = $this->configuration['import']['sets'];
        }

        if (isset($this->configuration['export']['sets'])) {
            $sets['export'] = $this->configuration['export']['sets'];
        }

        return $sets;
    }

    /**
     * Merges $override into $base. Associative arrays are merged recursively;
     * scalar values and lists in $override replace those in $base.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                \is_array($value)
                && isset($base[$key])
                && \is_array($base[$key])
                && !array_is_list($value)
                && !array_is_list($base[$key])
            ) {
                $base[$key] = self::merge($base[$key], $value);
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * `class` and `component` are synonyms. For each component of a task in
     * $override (`<import|export>.tasks.<task>.source` and `.target`, and
     * `<import|export>.tasks.<task>.<list key>.<position>`) that sets one of
     * them (not null) but not the other, the other key is removed from the
     * same component in $base. Other keys named `class` or `component`, e.g.
     * options in `config` or the class of the converted records of a task,
     * are not touched.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function removeReplacedComponentKeys(array $base, array $override): array
    {
        foreach (['import', 'export'] as $direction) {
            $overrideTasks = $override[$direction]['tasks'] ?? null;
            $baseTasks = $base[$direction]['tasks'] ?? null;
            if (!\is_array($overrideTasks) || !\is_array($baseTasks)) {
                continue;
            }
            foreach ($overrideTasks as $taskKey => $overrideTask) {
                if (!\is_array($overrideTask) || !isset($baseTasks[$taskKey]) || !\is_array($baseTasks[$taskKey])) {
                    continue;
                }
                $baseTask = $baseTasks[$taskKey];
                foreach (ComponentRole::cases() as $role) {
                    $key = $role->taskKey();
                    if (!isset($overrideTask[$key], $baseTask[$key]) || !\is_array($overrideTask[$key]) || !\is_array($baseTask[$key])) {
                        continue;
                    }
                    if (!$role->isList()) {
                        $baseTask[$key] = self::removeSynonym($baseTask[$key], $overrideTask[$key]);
                        continue;
                    }
                    foreach ($overrideTask[$key] as $position => $overrideComponent) {
                        if (\is_array($overrideComponent) && isset($baseTask[$key][$position]) && \is_array($baseTask[$key][$position])) {
                            $baseTask[$key][$position] = self::removeSynonym($baseTask[$key][$position], $overrideComponent);
                        }
                    }
                }
                $base[$direction]['tasks'][$taskKey] = $baseTask;
            }
        }

        return $base;
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $override
     * @return array<mixed>
     */
    private static function removeSynonym(array $base, array $override): array
    {
        foreach (['class' => 'component', 'component' => 'class'] as $key => $synonym) {
            if (isset($override[$key]) && !\array_key_exists($synonym, $override)) {
                unset($base[$synonym]);
            }
        }

        return $base;
    }

    /**
     * Get the full configuration array
     *
     * @return array<string, mixed>
     */
    public function getFullConfiguration(): array
    {
        return $this->configuration;
    }
}
