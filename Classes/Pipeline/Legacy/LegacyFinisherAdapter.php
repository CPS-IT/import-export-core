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

namespace CPSIT\ImportExportCore\Pipeline\Legacy;

use CPSIT\ImportExportCore\Component\Finisher\FinisherInterface as LegacyFinisherInterface;
use CPSIT\ImportExportCore\Pipeline\FinisherInterface;
use CPSIT\ImportExportCore\Pipeline\TaskContext;

/**
 * The adapted finisher receives an empty list of records. Replacing the
 * result has no effect. The bool returned by `process()` is ignored: a
 * finisher returning `false` does not stop or fail the task. To fail the
 * task, the finisher has to throw an exception.
 *
 * @internal
 * @extends AbstractLegacyAdapter<LegacyFinisherInterface>
 */
final class LegacyFinisherAdapter extends AbstractLegacyAdapter implements FinisherInterface
{
    public function __construct(LegacyFinisherInterface $component)
    {
        parent::__construct($component);
    }

    public function finish(TaskContext $context): void
    {
        $records = [];
        $result = $context->result;
        $this->component->process($this->component->getConfiguration(), $records, $result);
    }
}
