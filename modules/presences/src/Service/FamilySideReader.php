<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Service;

use Core\Security\UserAccountRepository;
use Modules\Presences\Repository\FamilyNote;
use Modules\Presences\Repository\FamilyNoteRepository;

/**
 * Reads the family's notes for the staff's screens (#1713, lot C) and
 * names their authors in one batched lookup: « Excusé par Marie Dupont »,
 * « Écrit par Jean Dupont » (D8). The name is the account's own first and
 * last name, as the account's profile holds them.
 *
 * Callers have already decided the viewer may see the section (the sheet
 * through PresenceSheetService::resolveEvent(), the animé's page through
 * PresenceAnimeService's intersection): this class decides nothing.
 */
class FamilySideReader
{
    public function __construct(
        private FamilyNoteRepository $notes,
        private UserAccountRepository $accounts
    ) {
    }

    /**
     * One meeting, keyed by member id.
     *
     * @return array<int, FamilySide>
     */
    public function forEvent(int $eventId): array
    {
        return $this->named($this->notes->findByEvent($eventId));
    }

    /**
     * One animé across meetings, keyed by event id.
     *
     * @param list<int> $eventIds
     * @return array<int, FamilySide>
     */
    public function forMember(int $memberId, array $eventIds): array
    {
        return $this->named($this->notes->findByMemberAndEvents($memberId, $eventIds));
    }

    /**
     * Whether the family's excuse stands for one animé at one meeting, as
     * it is NOW — read back after a staff write, so a row the family
     * changed while the sheet stayed open is repainted from the server.
     */
    public function isExcused(int $eventId, int $memberId): bool
    {
        return $this->notes->find($eventId, $memberId)->excused ?? false;
    }

    /**
     * @param array<int, FamilyNote> $notes
     * @return array<int, FamilySide>
     */
    private function named(array $notes): array
    {
        $accountIds = [];
        foreach ($notes as $note) {
            $accountIds[] = $note->excusedBy;
            $accountIds[] = $note->commentBy;
        }
        $accountIds = array_values(array_filter($accountIds, static fn(?int $id): bool => $id !== null));
        $names = $accountIds !== [] ? $this->accounts->findNamesByIds($accountIds) : [];

        $sides = [];
        foreach ($notes as $key => $note) {
            $sides[$key] = new FamilySide(
                $note,
                self::nameOf($note->excused ? $note->excusedBy : null, $names),
                self::nameOf($note->comment !== null ? $note->commentBy : null, $names)
            );
        }

        return $sides;
    }

    /**
     * @param array<int, array{first_name: ?string, last_name: ?string}> $names
     */
    private static function nameOf(?int $accountId, array $names): ?string
    {
        if ($accountId === null || !isset($names[$accountId])) {
            return null;
        }
        $name = trim(($names[$accountId]['first_name'] ?? '') . ' ' . ($names[$accountId]['last_name'] ?? ''));

        return $name !== '' ? $name : null;
    }
}
