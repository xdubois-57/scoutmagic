<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What one provider holds about a subject: its blocks, and the files that
 * go with them (capability 2). Empty is the ordinary answer of a module
 * that holds nothing about this person.
 */
final class PersonalDataExport
{
    /** @var list<PersonalDataBlock> */
    public readonly array $blocks;

    /** @var list<PersonalFile> */
    public readonly array $files;

    /**
     * @param array<PersonalDataBlock> $blocks empty blocks are dropped
     * @param array<PersonalFile> $files
     */
    public function __construct(array $blocks = [], array $files = [])
    {
        $kept = [];
        foreach ($blocks as $block) {
            if (!$block->isEmpty()) {
                $kept[] = $block;
            }
        }
        $this->blocks = $kept;
        $this->files = array_values($files);
    }

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->blocks === [] && $this->files === [];
    }
}
