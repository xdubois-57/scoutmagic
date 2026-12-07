<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Repository;

/**
 * What a family said about one meeting for one animé (issue #1713): the
 * excuse and the word, each with its own author and date — two parents can
 * each change either, and the screen names whoever did it last.
 *
 * Never mixed with Repository\PresenceRecord, which is the staff's:
 * nothing of that one is ever shown to the family, and everything here is
 * the family's own word.
 */
final class FamilyNote
{
    public function __construct(
        public readonly int $calendarEventId,
        public readonly int $memberId,
        public readonly bool $excused,
        public readonly ?int $excusedBy,
        public readonly ?string $excusedAt,
        public readonly ?string $comment,
        public readonly ?int $commentBy,
        public readonly ?string $commentAt
    ) {
    }
}
