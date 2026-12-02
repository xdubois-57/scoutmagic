<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What `erase()` did, for the journal line of IT-04 (`privacy_erasure_done`:
 * the three counts, per module), and the files the engine deletes once the
 * transaction has committed.
 */
final class ErasureResult
{
    /** @var list<PersonalFile> */
    public readonly array $filesToDelete;

    /**
     * @param array<PersonalFile> $filesToDelete
     */
    public function __construct(
        public readonly int $deleted,
        public readonly int $anonymised,
        array $filesToDelete = []
    ) {
        if ($deleted < 0 || $anonymised < 0) {
            throw new \InvalidArgumentException('An erasure result counts rows, never a negative number.');
        }
        $this->filesToDelete = array_values($filesToDelete);
    }

    public static function nothing(): self
    {
        return new self(0, 0);
    }
}
