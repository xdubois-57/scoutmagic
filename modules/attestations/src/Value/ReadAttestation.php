<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

/**
 * One certificate as it was READ out of the deposited PDF — a page range, a
 * name, and the members that name resolves to. Nothing here has been
 * written anywhere yet, and nothing here is a decision: the verification
 * screen turns it into one.
 *
 * `$memberIds` carries every candidate rather than a single answer,
 * because the count IS the state (see MatchState): none, one, or several.
 * Collapsing several to one here would move the silent-wrong-family choice
 * from the old site's parser into this one.
 *
 * `$mixedNames` is the other way a line is not a match: the certificate's own
 * pages name two different members (issue #1931), which is what a split that
 * swallowed a neighbour's page looks like. `$memberIds` is then every member
 * named, `$readName` every name read, and the state is MatchState::Conflict.
 *
 * `$check` is why a line whose member is known is still not ticked in advance
 * (issue #2036), with the page of its own cut PDF it points at.
 *
 * `$section` is the section its pages name (issue #2156). It chooses the
 * function shown, never the member.
 */
final class ReadAttestation
{
    /**
     * @param int          $firstPage 1-based, inclusive
     * @param int          $lastPage  1-based, inclusive
     * @param string|null  $readName  the text field that matched a member,
     *                                or the page's best candidate line when
     *                                none did — null when the page carries
     *                                no usable text at all
     * @param list<int>    $memberIds every members.id this name resolves
     *                                to, ascending, without duplicates
     * @param bool         $mixedNames true when the pages name different
     *                                members; never pre-ticked, never matched
     */
    public function __construct(
        public readonly int $firstPage,
        public readonly int $lastPage,
        public readonly ?string $readName,
        public readonly array $memberIds,
        public readonly bool $mixedNames = false,
        public readonly ?LineCheck $check = null,
        public readonly ?int $checkPage = null,
        public readonly ?SectionMention $section = null
    ) {
    }

    public function state(): MatchState
    {
        if ($this->mixedNames) {
            return MatchState::Conflict;
        }

        return match (count($this->memberIds)) {
            0 => MatchState::Unmatched,
            1 => MatchState::Matched,
            default => MatchState::Ambiguous,
        };
    }

    /** The same reading, to be looked at by a person before it is distributed. */
    public function toCheck(LineCheck $check, ?int $page): self
    {
        return new self(
            $this->firstPage,
            $this->lastPage,
            $this->readName,
            $this->memberIds,
            $this->mixedNames,
            $check,
            $page,
            $this->section
        );
    }

    /** The same reading, with the section its pages name. */
    public function withSection(SectionMention $section): self
    {
        return new self(
            $this->firstPage,
            $this->lastPage,
            $this->readName,
            $this->memberIds,
            $this->mixedNames,
            $this->check,
            $this->checkPage,
            $section
        );
    }

    /** The single matched member, or null when there is not exactly one. */
    public function matchedMemberId(): ?int
    {
        return !$this->mixedNames && count($this->memberIds) === 1 ? $this->memberIds[0] : null;
    }

    public function pageCount(): int
    {
        return $this->lastPage - $this->firstPage + 1;
    }

    /** « 1–2 », or « 3 » for a one-page certificate. */
    public function pageRangeLabel(): string
    {
        return $this->firstPage === $this->lastPage
            ? (string) $this->firstPage
            : $this->firstPage . '–' . $this->lastPage;
    }
}
