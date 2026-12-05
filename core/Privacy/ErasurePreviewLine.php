<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * One line of an erasure preview: one kind of row, what happens to it, how
 * many, and why (D4).
 *
 * - `key` — a stable English identifier, unique within the module. It is
 *   what {@see ErasurePlan} approves and what `erase()` checks before
 *   touching that kind of row: a kind the preview did not show is a kind
 *   the execution does not touch.
 * - `count` — the rows concerned, or **null when the module cannot count
 *   them** (a bank label naming a payer cannot be found by a key). The
 *   preview says « non dénombrable » rather than pretend it looked.
 * - `reason` — mandatory for what is kept (« pièce comptable »), and the
 *   date it will go anyway, `keptUntil`, when the module knows it.
 */
final class ErasurePreviewLine
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ErasureAction $action,
        public readonly ?int $count,
        public readonly ?string $reason = null,
        public readonly ?\DateTimeImmutable $keptUntil = null
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new \InvalidArgumentException('An erasure line key is a snake_case identifier: ' . $key);
        }
        if (trim($label) === '') {
            throw new \InvalidArgumentException("Erasure line {$key}: a French label is required.");
        }
        if ($count !== null && $count < 0) {
            throw new \InvalidArgumentException("Erasure line {$key}: a count is never negative.");
        }
        if ($reason !== null && trim($reason) === '') {
            throw new \InvalidArgumentException("Erasure line {$key}: an empty reason is no reason.");
        }
        if ($action === ErasureAction::Keep && $reason === null) {
            throw new \InvalidArgumentException("Erasure line {$key}: what is kept says why.");
        }
        if ($keptUntil !== null && $action !== ErasureAction::Keep) {
            throw new \InvalidArgumentException("Erasure line {$key}: only what is kept has a deadline.");
        }
    }

    /** True when the line certainly concerns nothing — a count of zero, not an unknown one. */
    public function isNothing(): bool
    {
        return $this->count === 0;
    }
}
