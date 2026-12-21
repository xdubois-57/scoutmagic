<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Modules\Rental\Mail\MessageSource;

/**
 * The renter's messages nobody of the unit has read yet (#1966, D7,
 * `rental_booking_unread_messages`) — one row per message, shared by the
 * whole team. Ids only: nothing personal lives here.
 *
 * Written as select-then-write rather than an upsert, so it behaves the
 * same on MySQL, MariaDB and the SQLite test database; a duplicate from two
 * requests at once is the same state, and is swallowed.
 */
class RentalUnreadMessageRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /** The message is unread for everybody, from now on. */
    public function markUnread(int $bookingId, MessageSource $source, int $messageId, \DateTimeImmutable $at): void
    {
        if ($this->isUnread($bookingId, $source, $messageId)) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_booking_unread_messages (booking_id, source, message_id, created_at)
             VALUES (?, ?, ?, ?)'
        );
        try {
            $stmt->execute([$bookingId, $source->value, $messageId, $at->format('Y-m-d H:i:s')]);
        } catch (\PDOException $e) {
            // Two requests marking the same message at once: the other one
            // wrote the row, which is what was asked.
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /** The message is read, for everybody. */
    public function markRead(int $bookingId, MessageSource $source, int $messageId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM rental_booking_unread_messages WHERE booking_id = ? AND source = ? AND message_id = ?'
        );
        $stmt->execute([$bookingId, $source->value, $messageId]);
    }

    /** Every message of the booking is read, for everybody. */
    public function markAllRead(int $bookingId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM rental_booking_unread_messages WHERE booking_id = ?');
        $stmt->execute([$bookingId]);
    }

    public function isUnread(int $bookingId, MessageSource $source, int $messageId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM rental_booking_unread_messages WHERE booking_id = ? AND source = ? AND message_id = ?'
        );
        $stmt->execute([$bookingId, $source->value, $messageId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The unread messages of one booking, as `source:id` keys — what the
     * thread marks as new.
     *
     * @return list<string>
     */
    public function unreadKeys(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT source, message_id FROM rental_booking_unread_messages WHERE booking_id = ?
              ORDER BY created_at, message_id'
        );
        $stmt->execute([$bookingId]);

        return array_map(
            static fn(array $row): string => (string) $row['source'] . ':' . (int) $row['message_id'],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * How many messages of one booking are unread, and when the latest of
     * them became so: when it arrived, or when somebody marked it unread
     * again.
     *
     * @return array{count: int, latest: ?\DateTimeImmutable}
     */
    public function summaryFor(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS unread, MAX(created_at) AS latest FROM rental_booking_unread_messages
              WHERE booking_id = ?'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return [
            'count' => is_array($row) ? (int) $row['unread'] : 0,
            'latest' => is_array($row) && $row['latest'] !== null
                ? \Core\Service\DateInput::fromStorage((string) $row['latest'])
                : null,
        ];
    }

    /**
     * How many unread messages each of these bookings has; a booking with
     * none is absent. One query for a whole list.
     *
     * @param int[] $bookingIds
     * @return array<int, int> booking id => count
     */
    public function countsFor(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT booking_id, COUNT(*) AS unread FROM rental_booking_unread_messages
              WHERE booking_id IN (' . $placeholders . ') GROUP BY booking_id'
        );
        $stmt->execute(array_map('intval', array_values($bookingIds)));

        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['booking_id']] = (int) $row['unread'];
        }

        return $counts;
    }
}
