<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What one module would do to one subject, with its name.
 */
final class ModuleErasurePreview
{
    public function __construct(
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly ErasurePreview $preview
    ) {
    }
}
