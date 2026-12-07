<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Repository;

use Core\Config\AppClock;

/**
 * The short codes an evening is reached by — one per (event, kind), kept.
 *
 * Two kinds, two destinations: `sheet`, the attendance sheet, in an
 * animateur's agenda; `family`, the page where a family says a child will
 * be absent, in a parent's agenda (issue #1713, D13). Every read and write
 * names its kind, so a sheet's code never leads a parent anywhere else.
 *
 * **The code is created once and reused for ever after.** An agenda
 * refreshes every few hours, so minting one per read would fill
 * `short_urls` with thousands of rows and, worse, change the link in
 * somebody's calendar every time it syncs.
 */
class PresenceEventLinkRepository
{
    public const KIND_SHEET = 'sheet';
    public const KIND_FAMILY = 'family';

    public function __construct(private \PDO $pdo)
    {
    }

    public function findCode(int $eventId, string $kind): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT short_code FROM presences_event_links WHERE calendar_event_id = ? AND kind = ?'
        );
        $stmt->execute([$eventId, $kind]);
        $code = $stmt->fetchColumn();

        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * The codes already remembered for several events, keyed by event id —
     * one query for a whole agenda rather than one per evening. An event
     * with no code of this kind is simply absent.
     *
     * @param list<int> $eventIds
     * @return array<int, string>
     */
    public function findCodes(array $eventIds, string $kind): array
    {
        if ($eventIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($eventIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT calendar_event_id, short_code FROM presences_event_links
              WHERE kind = ? AND calendar_event_id IN (' . $placeholders . ')'
        );
        $stmt->execute([$kind, ...$eventIds]);

        $codes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $codes[(int) $row['calendar_event_id']] = (string) $row['short_code'];
        }

        return $codes;
    }

    /**
     * Remember a code for an event, unless one of this kind is already
     * remembered.
     *
     * Two agendas refreshing at the same second both find no code and
     * both mint one; the UNIQUE index on (event, kind) is what settles
     * it, and the loser of that race takes the winner's code rather than
     * raising — its own freshly-minted `short_urls` row is simply never
     * pointed at, which is a wasted row and not a broken link.
     *
     * @return string the code now in force for this event and kind
     */
    public function rememberCode(int $eventId, string $code, string $kind): string
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO presences_event_links (calendar_event_id, short_code, kind, created_at)
                 VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$eventId, $code, $kind, AppClock::now()->format('Y-m-d H:i:s')]);

            return $code;
        } catch (\PDOException $e) {
            return $this->findCode($eventId, $kind) ?? throw $e;
        }
    }

    /**
     * Forget every code an event was reached by, whatever its kind, for
     * when the evening itself is deleted — see
     * `Modules\Presences\Service\PresenceEventCleanupService`.
     */
    public function forgetEvent(int $eventId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM presences_event_links WHERE calendar_event_id = ?');
        $stmt->execute([$eventId]);
    }
}
