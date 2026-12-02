<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * The part of a preview that was approved for one module — what `erase()`
 * may do, and all it may do (roadmap IT-02, « La capacité 3 ne décide pas
 * seule. Elle exécute ce que l'aperçu a montré, et rien de plus »).
 *
 * Built by the core from the preview a superadmin saw (or the retention
 * purge confirmed, IT-04), never by a module. A provider asks
 * {@see covers()} before touching each kind of row; a kind whose line is
 * absent, or whose line was a `keep`, is left alone.
 *
 * It approves kinds of rows, not row ids: whether the rows changed between
 * the preview and the execution is the engine's to detect, by previewing
 * again inside its transaction (IT-04).
 */
final class ErasurePlan
{
    /** @var array<string, ErasurePreviewLine> */
    private array $lines = [];

    /**
     * @internal built by the core's erasure engine and by tests
     *
     * @param array<ErasurePreviewLine> $approvedLines
     */
    public function __construct(
        public readonly string $moduleId,
        array $approvedLines
    ) {
        foreach ($approvedLines as $line) {
            $this->lines[$line->key] = $line;
        }
    }

    /** Every line of $preview approved as shown. */
    public static function approve(string $moduleId, ErasurePreview $preview): self
    {
        return new self($moduleId, $preview->lines);
    }

    /**
     * Whether `erase()` may act on the rows behind $key: the line was shown,
     * approved, and its action is not `keep`.
     */
    public function covers(string $key): bool
    {
        $line = $this->lines[$key] ?? null;

        return $line !== null && $line->action !== ErasureAction::Keep;
    }

    public function line(string $key): ?ErasurePreviewLine
    {
        return $this->lines[$key] ?? null;
    }

    /** @return list<ErasurePreviewLine> */
    public function lines(): array
    {
        return array_values($this->lines);
    }
}
