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

namespace CPSIT\ImportExportCore\Attribute;

/**
 * Registers a component class under a component identifier, e.g.
 * `#[AsComponent('processor.set-values@1')]`.
 *
 * The role is taken from the prefix of the identifier; the class must
 * implement the interface of that role. A class can carry the attribute
 * several times, e.g. for `@1` and `@2`.
 *
 * The attribute is evaluated when a Symfony container is built: services
 * with autoconfiguration get the tag `import_export.component`
 * (`ComponentPass::TAG`), and `ComponentPass` registers the tagged classes
 * in the `ComponentRegistry`.
 *
 * * `replace: true` replaces a class registered under the identifier by
 *   another package, e.g. a subclass of a core component. Without it, two
 *   classes with the same identifier make the container build fail.
 * * `deprecated: true` marks the identifier as deprecated; a string names the
 *   identifier to use instead.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class AsComponent
{
    public function __construct(
        public string $identifier,
        public bool $replace = false,
        public bool|string $deprecated = false,
    ) {
    }
}
