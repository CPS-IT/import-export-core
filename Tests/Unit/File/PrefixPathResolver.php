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

namespace CPSIT\ImportExportCore\Tests\Unit\File;

use CPSIT\ImportExportCore\Exception\InvalidArgumentException;
use CPSIT\ImportExportCore\Resource\PathResolver;
use CPSIT\ImportExportCore\Resource\PathResolverInterface;

/**
 * Path resolver of an application: resolves `EXT:{name}/{path}` to
 * `{name}/{path}` and absolute paths below the allowed directory with the
 * rules of `PathResolver`, and rejects all other paths.
 */
final class PrefixPathResolver implements PathResolverInterface
{
    public const int ERROR_NOT_ALLOWED = 1;

    private readonly PathResolver $pathResolver;

    public function __construct(private readonly string $directory)
    {
        $this->pathResolver = new PathResolver($directory);
    }

    public function resolve(string $path): string
    {
        if (preg_match('#^EXT:([a-z0-9_]+)/(.+)$#', $path, $matches) === 1) {
            return $this->pathResolver->resolve($matches[1] . '/' . $matches[2]);
        }
        if (str_starts_with($path, $this->directory . '/')) {
            return $this->pathResolver->resolve(substr($path, \strlen($this->directory) + 1));
        }

        throw new InvalidArgumentException(\sprintf('Path "%s" is not allowed.', $path), self::ERROR_NOT_ALLOWED);
    }
}
