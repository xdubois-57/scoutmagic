<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

/**
 * One booking's row, `SELECT … FROM rental_bookings WHERE id = ? FOR UPDATE`,
 * held for one transaction: the meeting point of the gestures that decide
 * something about ONE booking and must not interleave — the answer to a
 * renter's copy (#708, IT-16), a ceiling counted then reserved in the
 * booking's thread (#1966), a change of status written with its history.
 *
 * **Lock order: inside `AssetLock`, never around it** (see there). A
 * gesture that holds only this lock never takes the asset's.
 *
 * Re-entrant: inside a transaction already open, the lock joins it and the
 * outer caller commits. SQLite, the test engine, has no `FOR UPDATE` and
 * serialises writers on its own.
 */
final class BookingLock
{
    private function __construct()
    {
    }

    /**
     * Runs `$work` holding `$bookingId`'s row, as one transaction. A failure
     * inside rolls back everything it wrote.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function run(\PDO $pdo, int $bookingId, callable $work): mixed
    {
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        try {
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lock = $pdo->prepare('SELECT id FROM rental_bookings WHERE id = ? FOR UPDATE');
                $lock->execute([$bookingId]);
                $lock->fetchAll();
            }

            $result = $work();

            if ($ownTransaction) {
                $pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
