<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * One block of a copy of somebody's data: a title and its records.
 *
 * The same object is both halves of what capability 2 owes (roadmap IT-02):
 * **readable** — a title and rows of « libellé : valeur » a family can read
 * in the document of IT-11 — and **structured** — the same rows written as
 * CSV or JSON for portability. One source for both, so the readable copy
 * and the portable one cannot say different things.
 *
 * Every key of a record is a French column label; every value is already
 * decrypted and formatted (a date as the reader expects it, « oui »/« non »
 * rather than 1/0). A record never carries another person's data on
 * purpose; a free text that names somebody else is the review of IT-11's
 * concern, not the provider's.
 */
final class PersonalDataBlock
{
    /** @var list<array<string, string|int|float|bool|null>> */
    public readonly array $records;

    /**
     * @param string $title French — « Notes internes du staff »
     * @param array<array<string, string|int|float|bool|null>> $records
     * @param string|null $note French — what the reader should know about
     *        the block (« le texte est celui qu'a écrit le staff »)
     */
    public function __construct(
        public readonly string $title,
        array $records,
        public readonly ?string $note = null
    ) {
        if (trim($title) === '') {
            throw new \InvalidArgumentException('A personal data block needs a French title.');
        }
        $list = [];
        foreach ($records as $record) {
            foreach ($record as $label => $value) {
                if (trim($label) === '') {
                    throw new \InvalidArgumentException("Block {$title}: every value has a French label.");
                }
            }
            $list[] = $record;
        }
        $this->records = $list;
    }

    public function isEmpty(): bool
    {
        return $this->records === [];
    }
}
