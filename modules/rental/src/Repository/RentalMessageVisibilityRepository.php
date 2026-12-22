<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Modules\Rental\Mail\MessageSource;

/**
 * What a manager decided about one message on the renter's page (#1998,
 * `rental_booking_message_visibility`): shown or hidden, for the whole
 * team. No row, no decision: the rule of `Mail\BookingMailTimeline` stands.
 * Ids and a yes or a no — nothing personal lives here.
 */
class RentalMessageVisibilityRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Delete-then-write, the same on MySQL, MariaDB and SQLite: the caller
     * holds the booking's lock, so no other decision slips in between.
     */
    public function decide(
        int $bookingId,
        MessageSource $source,
        int $messageId,
        bool $visible,
        \DateTimeImmutable $at
    ): void {
        $this->forget($bookingId, $source, $messageId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_booking_message_visibility (booking_id, source, message_id, visible, decided_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$bookingId, $source->value, $messageId, $visible ? 1 : 0, $at->format('Y-m-d H:i:s')]);
    }

    /** The message is no longer this booking's: what was decided about it here is void. */
    public function forget(int $bookingId, MessageSource $source, int $messageId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM rental_booking_message_visibility WHERE booking_id = ? AND source = ? AND message_id = ?'
        );
        $stmt->execute([$bookingId, $source->value, $messageId]);
    }

    /**
     * The booking's decisions, by `source:id`.
     *
     * @return array<string, bool> true shown, false hidden
     */
    public function decisionsFor(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT source, message_id, visible FROM rental_booking_message_visibility WHERE booking_id = ?'
        );
        $stmt->execute([$bookingId]);

        $decisions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $decisions[$row['source'] . ':' . (int) $row['message_id']] = (int) $row['visible'] === 1;
        }

        return $decisions;
    }
}
