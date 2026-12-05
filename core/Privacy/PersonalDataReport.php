<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Everything the site holds about one subject, module by module — the raw
 * material of the copy IT-11 prepares and has reviewed. Only the modules
 * that hold something are listed; those that could not answer are in
 * `failures`, and a copy prepared from an incomplete report says so.
 */
final class PersonalDataReport
{
    /**
     * @param list<ModulePersonalData> $modules
     * @param list<ProviderFailure> $failures
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $failures
    ) {
    }

    public function isComplete(): bool
    {
        return $this->failures === [];
    }
}
