<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

/**
 * One child at one meeting, as the family page draws it (#1713, D5, D8,
 * D11): the switch, the word, and every sentence around them, already
 * written.
 *
 * The sentences are composed on the server, once, and the same object
 * serves the page and the answer to a write: after a save, or a refusal,
 * the page puts this row back exactly as a reload would draw it, so the
 * screen and the server cannot disagree about what was said or what is
 * still allowed.
 */
final class FamilyAbsenceRow
{
    public function __construct(
        public readonly int $eventId,
        public readonly int $memberId,
        public readonly string $childName,
        public readonly bool $excused,
        public readonly bool $excuseLocked,
        public readonly ?string $excuseMeta,
        public readonly ?string $hint,
        public readonly ?string $warning,
        public readonly string $comment,
        public readonly bool $commentLocked,
        public readonly ?string $commentMeta
    ) {
    }

    /**
     * The JSON shape the page's script applies. Names in snake_case, like
     * every other JSON answer of the site.
     *
     * @return array<string, bool|string|null>
     */
    public function toArray(): array
    {
        return [
            'excused' => $this->excused,
            'excuse_locked' => $this->excuseLocked,
            'excuse_meta' => $this->excuseMeta,
            'hint' => $this->hint,
            'warning' => $this->warning,
            'comment' => $this->comment,
            'comment_locked' => $this->commentLocked,
            'comment_meta' => $this->commentMeta,
        ];
    }
}
