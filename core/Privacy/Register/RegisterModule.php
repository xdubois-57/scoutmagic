<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

/**
 * The processings of the core or of one enabled module, in the register.
 */
final class RegisterModule
{
    /**
     * @param string|null $documentUrl its PRIVACY.md at the installed version
     * @param list<RegisterProcessing> $processings
     */
    public function __construct(
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly ?string $documentUrl,
        public readonly array $processings
    ) {
    }
}
