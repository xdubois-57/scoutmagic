<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Every processing the site performs right now — the core's and each
 * enabled module's — and the modules that should have said and could not.
 */
final class ProcessingOverview
{
    /**
     * @param list<ModuleProcessings> $modules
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
