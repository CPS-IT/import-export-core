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

namespace CPSIT\ImportExportCore\Tests\Unit\Dbal\Fixtures;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;

/**
 * Records the parameters of the last query and counts the schema managers created.
 */
class RecordingConnection extends Connection
{
    /**
     * @var list<mixed>
     */
    public array $lastParameters = [];

    /**
     * @var list<mixed>
     */
    public array $lastTypes = [];

    public int $schemaManagers = 0;

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $this->lastParameters = array_values($params);
        $this->lastTypes = array_values($types);

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function createSchemaManager(): AbstractSchemaManager
    {
        ++$this->schemaManagers;

        return parent::createSchemaManager();
    }
}
