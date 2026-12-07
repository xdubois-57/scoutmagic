<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the calendar holds on one account, for its RGPD provider
 * (docs/privacy/inventory.md, « calendar »): its personal subscription
 * token, and the events it wrote. An event's title, place or description
 * may name anybody; nothing searches them.
 */
class CalendarPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $accountIds
     * @return list<string> when each personal token was created
     */
    public function personalTokensOf(array $accountIds): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['created_at'],
            $this->rows->fetchAll(
                'SELECT created_at FROM calendar_personal_tokens WHERE user_account_id IN ({in}) ORDER BY id',
                $accountIds
            )
        );
    }

    /** @param list<int> $accountIds */
    public function deletePersonalTokensOf(array $accountIds): int
    {
        return $this->rows->execute(
            'DELETE FROM calendar_personal_tokens WHERE user_account_id IN ({in})',
            $accountIds
        );
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{title: string, start_date: string}>
     */
    public function eventsOf(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'title' => (string) $row['title'],
            'start_date' => (string) $row['start_date'],
        ], $this->rows->fetchAll(
            'SELECT title, start_date FROM calendar_events WHERE created_by IN ({in}) ORDER BY start_date, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countEventsOf(array $accountIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM calendar_events WHERE created_by IN ({in})', $accountIds);
    }

    /** @param list<int> $accountIds */
    public function unlinkEventsOf(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE calendar_events SET created_by = NULL WHERE created_by IN ({in})',
            $accountIds
        );
    }
}
