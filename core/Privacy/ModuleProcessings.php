<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * One module's processing declarations, as the notice and the register read
 * them, with the name its manifest gives it.
 */
final class ModuleProcessings
{
    /**
     * @param list<ProcessingDeclaration> $declarations
     */
    public function __construct(
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly ?string $privacyDocument,
        public readonly array $declarations
    ) {
    }
}
