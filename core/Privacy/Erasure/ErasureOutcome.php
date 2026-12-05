<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

/**
 * What one executed erasure did: per module, the rows deleted, anonymised
 * and kept — the three counts of `core/privacy_erasure_done` — and how
 * many files could not be deleted after the commit (noted, retried).
 */
final class ErasureOutcome
{
    /**
     * @param array<string, array{deleted: int, anonymised: int, kept: int}> $modules
     */
    public function __construct(
        public readonly array $modules,
        public readonly int $filesDeleted,
        public readonly int $filesPending
    ) {
    }

    public function deleted(): int
    {
        return array_sum(array_column($this->modules, 'deleted'));
    }

    public function anonymised(): int
    {
        return array_sum(array_column($this->modules, 'anonymised'));
    }
}
