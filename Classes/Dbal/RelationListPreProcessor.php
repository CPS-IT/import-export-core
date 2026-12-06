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

namespace CPSIT\ImportExportCore\Dbal;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;
use CPSIT\ImportExportCore\Pipeline\PreProcessorInterface;

/**
 * Sets the IDs related to a record, read from a relation (MM) table, e.g. the
 * categories of an event. Combine with `ResolveReferencePreProcessor` to map
 * them to target IDs. Requires the package doctrine/dbal.
 *
 * Runs one query per record. A record without ID gets an empty list (or '').
 * `localField` is compared with the ID of the record, so a configuration with
 * a condition on `localField` in `where` is not valid; column names are
 * compared case-insensitively.
 */
#[AsComponent('processor.relation-list@1')]
final class RelationListPreProcessor implements PreProcessorInterface, ConfigurableInterface, LoggingInterface
{
    use ConfigurableTrait;
    use LoggingTrait;

    /**
     * @var array<string, array<string, Conditions::COLUMN_*>> types of the columns by connection and table
     */
    private array $columnTypes = [];

    public function __construct(private readonly ConnectionProviderInterface $connectionProvider)
    {
    }

    public function isConfigurationValid(array $configuration): bool
    {
        if (!Identifier::isTable($configuration['table'] ?? null)) {
            return false;
        }
        foreach (['targetField' => null, 'idField' => 'uid', 'localField' => 'uid_local', 'foreignField' => 'uid_foreign'] as $key => $default) {
            if (!Identifier::isColumn($configuration[$key] ?? $default)) {
                return false;
            }
        }
        $sortField = $configuration['sortField'] ?? 'sorting';
        if ($sortField !== '' && !Identifier::isColumn($sortField)) {
            return false;
        }
        $connection = $configuration['connection'] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        if (!\is_string($connection) || $connection === '') {
            return false;
        }
        $where = $configuration['where'] ?? [];
        if (!\is_array($where) || !Conditions::isValid($where)) {
            return false;
        }
        $localField = (string)($configuration['localField'] ?? 'uid_local');
        foreach (array_keys($where) as $column) {
            if (strcasecmp((string)$column, $localField) === 0) {
                return false;
            }
        }

        return !isset($configuration['separator']) || (\is_string($configuration['separator']) && $configuration['separator'] !== '');
    }

    public function process(array $record): array
    {
        $configuration = $this->configuration;
        /** @var string $targetField */
        $targetField = $configuration['targetField'];
        $separator = $configuration['separator'] ?? null;
        $id = $record[(string)($configuration['idField'] ?? 'uid')] ?? null;

        $ids = \is_scalar($id) && (string)$id !== '' ? $this->fetchIds((string)$id) : [];
        $record[$targetField] = \is_string($separator) ? implode($separator, $ids) : $ids;

        return $record;
    }

    /**
     * @return list<string>
     */
    private function fetchIds(string $id): array
    {
        $configuration = $this->configuration;
        /** @var string $connectionName */
        $connectionName = $configuration['connection'] ?? ConnectionProviderInterface::DEFAULT_CONNECTION;
        $connection = $this->connectionProvider->getConnection($connectionName);
        $foreignField = Identifier::quote($connection, (string)($configuration['foreignField'] ?? 'uid_foreign'));
        $query = Queries::builder($connection)
            ->select($foreignField)
            ->from(Identifier::quote($connection, (string)$configuration['table']));
        /** @var array<string, mixed> $where */
        $where = $configuration['where'] ?? [];
        Conditions::apply(
            $query,
            $connection,
            [(string)($configuration['localField'] ?? 'uid_local') => Conditions::integerOrString($id)] + $where,
            $this->columnTypes($connectionName, (string)$configuration['table'])
        );
        $sortField = (string)($configuration['sortField'] ?? 'sorting');
        if ($sortField !== '') {
            $query->orderBy(Identifier::quote($connection, $sortField));
        }
        $query->addOrderBy($foreignField);

        return array_map(
            static fn (mixed $value): string => \is_scalar($value) ? (string)$value : '',
            $query->executeQuery()->fetchFirstColumn()
        );
    }

    /**
     * The types of the columns of the table, read once per connection and table
     *
     * @return array<string, Conditions::COLUMN_*>
     */
    private function columnTypes(string $connectionName, string $table): array
    {
        return $this->columnTypes[$connectionName . "\0" . $table]
            ??= Conditions::columnTypes($this->connectionProvider->getConnection($connectionName), $table);
    }
}
