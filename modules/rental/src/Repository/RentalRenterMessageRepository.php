<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\Rental\Mail\RenterMessage;

/**
 * The messages renters wrote from their tracking page (#1966, D4,
 * `rental_booking_renter_messages`).
 *
 * The text is encrypted here and nowhere else, like every renter field of
 * the module (SECURITY.md §5); nothing about where the message came from
 * — no IP address — is stored.
 */
class RentalRenterMessageRepository
{
    public const CTX_BODY = 'rental_booking_renter_messages.body';

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    /** @return int the new message's id */
    public function create(int $bookingId, string $body, \DateTimeImmutable $at): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_booking_renter_messages (booking_id, body_encrypted, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$bookingId, $this->encryption->encrypt($body, self::CTX_BODY), $at->format('Y-m-d H:i:s')]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * The booking's messages, oldest first.
     *
     * @return list<RenterMessage>
     */
    public function findForBooking(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM rental_booking_renter_messages WHERE booking_id = ? ORDER BY created_at ASC, id ASC'
        );
        $stmt->execute([$bookingId]);

        return array_map(fn(array $row): RenterMessage => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Whether this message is one of this booking's. */
    public function belongsTo(int $bookingId, int $messageId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM rental_booking_renter_messages WHERE id = ? AND booking_id = ?');
        $stmt->execute([$messageId, $bookingId]);

        return $stmt->fetchColumn() !== false;
    }

    /** How many the booking received since `$since` — the rate limit's counter. */
    public function countSince(int $bookingId, \DateTimeImmutable $since): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_booking_renter_messages WHERE booking_id = ? AND created_at > ?'
        );
        $stmt->execute([$bookingId, $since->format('Y-m-d H:i:s')]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): RenterMessage
    {
        return new RenterMessage(
            (int) $row['id'],
            (int) $row['booking_id'],
            $this->encryption->decrypt((string) $row['body_encrypted'], self::CTX_BODY),
            DateInput::requireFromStorage((string) $row['created_at'], 'rental_booking_renter_messages.created_at')
        );
    }
}
