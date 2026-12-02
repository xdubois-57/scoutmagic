<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What one provider would do to one subject, counted without touching
 * anything (capability 3, first half).
 *
 * Besides its lines it carries two lists the core needs and the screen
 * does not show line by line:
 *
 * - the **business references** its execution would delete, which the
 *   orchestrator hands every other provider ({@see ErasureContext});
 * - the **files** its execution would leave to delete after the commit.
 *
 * Mirrors `MemberMergeListener::mergePreview()`: the preview is what the
 * execution does, and nothing more.
 */
final class ErasurePreview
{
    /** @var list<ErasurePreviewLine> */
    public readonly array $lines;

    /** @var list<BusinessReference> */
    public readonly array $deletedReferences;

    /** @var list<PersonalFile> */
    public readonly array $files;

    /**
     * @param array<ErasurePreviewLine> $lines keys unique
     * @param array<BusinessReference> $deletedReferences
     * @param array<PersonalFile> $files
     */
    public function __construct(array $lines = [], array $deletedReferences = [], array $files = [])
    {
        $keys = [];
        foreach ($lines as $line) {
            if (isset($keys[$line->key])) {
                throw new \InvalidArgumentException("A preview line key appears twice: {$line->key}");
            }
            $keys[$line->key] = true;
        }
        $references = [];
        foreach ($deletedReferences as $reference) {
            $references[$reference->key()] = $reference;
        }

        $this->lines = array_values($lines);
        $this->deletedReferences = array_values($references);
        $this->files = array_values($files);
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * True when the provider certainly holds nothing on this subject:
     * every line counts zero (an unknown count is not nothing) and no file.
     */
    public function isNothing(): bool
    {
        foreach ($this->lines as $line) {
            if (!$line->isNothing()) {
                return false;
            }
        }

        return $this->files === [] && $this->deletedReferences === [];
    }

    /** The rows counted under $action; unknown counts are left out (see {@see hasUnknownCount()}). */
    public function countOf(ErasureAction $action): int
    {
        $total = 0;
        foreach ($this->lines as $line) {
            if ($line->action === $action && $line->count !== null) {
                $total += $line->count;
            }
        }

        return $total;
    }

    public function hasUnknownCount(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->count === null) {
                return true;
            }
        }

        return false;
    }
}
