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

namespace CPSIT\ImportExportCore\Exception;

/**
 * Thrown when a finisher implementing the deprecated
 * `Component\Finisher\FinisherInterface` returns `false` from `process()`.
 * The task fails as if the finisher had thrown.
 */
class LegacyFinisherFailedException extends \RuntimeException implements ImportExportExceptionInterface
{
    public const int CODE = 1794800004;

    public static function returnedFalse(object $finisher): self
    {
        return new self(
            \sprintf('The finisher %s returned false.', $finisher::class),
            self::CODE
        );
    }
}
