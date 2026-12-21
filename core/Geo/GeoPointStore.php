<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Geo;

/**
 * The manual lock on a point, written once for every table that carries one.
 *
 * A table that places something on the map declares four columns under
 * these exact names — `latitude DECIMAL(9, 6) NULL`, `longitude DECIMAL(9,
 * 6) NULL`, `coordinates_are_manual BOOLEAN NOT NULL DEFAULT FALSE` and
 * `geocoded_at DATETIME NULL` — plus the `updated_at` every table has. The
 * columns stay in the consumer's own table: this repository's schema is
 * declarative and has no way to move data from one table to another, so a
 * shared core table would have cost every installation the pins its chiefs
 * placed by hand. What moved to the core is the RULE, and every write that
 * could break it goes through here.
 *
 * **The rule: a human always wins.** `coordinates_are_manual` is set the
 * moment somebody types or moves a point, and nothing AUTOMATIC ever clears
 * it. Automatic geocoding skips such a row, and the fence is in the SQL
 * itself (`AND coordinates_are_manual = 0`), so even a direct call cannot
 * overwrite a hand-placed point. Somebody who moved the pin onto the actual
 * field knows something a gazetteer does not.
 *
 * **Only that human — or another — can give it back.** `release()` is the
 * one write that clears the lock, and it is the picker's « Réinitialiser »
 * (#1678): a person abandoning their own placement for the address's. No
 * task, import or lookup calls it; a module calls it only when
 * Core\Geo\PointSubmission says the form asked for it.
 *
 * **A failed lookup is a result.** It stamps `geocoded_at` — without that,
 * an address that means nothing to Nominatim is retried on every run for
 * ever and blocks the one-at-a-time queue behind it — and it leaves any
 * point already there untouched: no answer is not an answer of « nowhere ».
 *
 * **An automatic point belongs to the address it was found for.** When the
 * address changes, `forgetGeocoding()` drops it along with the stamp: kept,
 * it would survive a failed lookup of the new address and stay on the map,
 * stamped as done, at a place the row no longer describes.
 *
 * **…even for an answer already on its way (#1701).** A background task reads
 * a row, then waits up to ten seconds for the gazetteer; an address saved in
 * between would have its stamp and point overwritten by the answer for the
 * OLD address, and the row — stamped — would leave the queue for good. The
 * task therefore passes the `updated_at` it read, and `recordGeocoding()`
 * writes nothing when the row has been written since. Every write that
 * changes what a row means (the module's own update, `forgetGeocoding()`,
 * `release()`, `setManual()`, `copy()`) moves `updated_at`, so the fence is
 * in the statement and not in a caller's discipline.
 *
 * **…even within the same second (#1911).** `updated_at` is a `DATETIME`
 * to the second, so a write landing in the second the task read the row in
 * would store the very value the task holds, and the fence would let the
 * old answer through. Each of those writes therefore moves `updated_at`
 * STRICTLY forward — to `$at`, or one second past the stored value when
 * that is not already behind it (`movedUpdatedAt()`). The stamp can run a
 * second ahead of the clock for a moment; nothing reads it as a time, only
 * as a token that has to change. The text of the address is not compared
 * instead: camps keep theirs encrypted, and a counter would need a column
 * in every table that carries a point.
 *
 * The table name is a constant of the calling repository, checked here
 * against a strict pattern before it is ever written into a statement;
 * every VALUE is bound.
 */
final class GeoPointStore
{
    private readonly string $table;

    public function __construct(private \PDO $pdo, string $table)
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException('Not a table name: ' . $table);
        }
        $this->table = $table;
    }

    /**
     * The result of a geocoding attempt. A found point replaces an
     * automatic one; no point leaves whatever was there. Either way the
     * attempt is stamped, and a manual row is not touched at all.
     *
     * A caller that looked an address up for a row it had READ earlier — the
     * background tasks — passes that row's `updated_at` as
     * `$ifUnchangedSince`: if the row was written in the meantime the answer
     * belongs to an address it no longer has, so nothing is recorded, the row
     * keeps waiting in the queue, and the next pass looks up its current
     * address (#1701). A form saving the point it has just found does not
     * pass it: it is the one writing the row.
     *
     * @return bool Whether the answer was recorded. False for a manual row,
     *              a row gone, or a row changed since it was read. (A
     *              recorded answer always changes the row: the queue only
     *              ever hands over rows whose `geocoded_at` is empty.)
     */
    public function recordGeocoding(
        int $id,
        ?GeoPoint $point,
        \DateTimeImmutable $at,
        ?string $ifUnchangedSince = null
    ): bool {
        $params = [$point?->latitude, $point?->longitude, $at->format('Y-m-d H:i:s'), $id];
        $fence = '';
        if ($ifUnchangedSince !== null) {
            $fence = ' AND updated_at = ?';
            $params[] = $ifUnchangedSince;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET latitude = COALESCE(?, latitude),
                    longitude = COALESCE(?, longitude),
                    geocoded_at = ?
              WHERE id = ? AND coordinates_are_manual = 0{$fence}"
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /**
     * Puts an automatically-placed row back in the geocoding queue — for an
     * address that changed. `geocoded_at` means « we have tried this
     * address », so it has to be cleared when the address is a different
     * one, and the point found for the old address goes with it. A manual
     * row keeps its point and stays out of the queue.
     */
    public function forgetGeocoding(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET latitude = NULL, longitude = NULL, geocoded_at = NULL, updated_at = {$this->movedUpdatedAt()}
              WHERE id = ? AND coordinates_are_manual = 0"
        );
        $stamp = date('Y-m-d H:i:s');
        $stmt->execute([$stamp, $stamp, $id]);
    }

    /**
     * Puts back in the queue every automatic row whose last attempt found
     * no point — a one-off reprise for issue #1491, and nothing else.
     *
     * Until then GeocodingService could not tell « this address is
     * unknown » from « the service did not answer », and both were stamped:
     * a ten-minute outage marked every row a task reached during it as
     * tried, for good. The stamp cannot tell those rows from genuinely
     * unknown ones (the journal line was the same too), so all of them go
     * back, once: an unknown address costs one more request at the task's
     * pace and is stamped again. A row with a point, or a manual row, is
     * not touched.
     */
    public function requeuePointless(): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET geocoded_at = NULL
              WHERE coordinates_are_manual = 0
                AND geocoded_at IS NOT NULL
                AND latitude IS NULL"
        );
        $stmt->execute();
    }

    /**
     * A point a human typed or dragged. Locks the row as manual, until a
     * human releases it. (Null still locks an empty row — the « no point »
     * that « Retirer » wrote before #1678 — and nothing posts it any more.)
     */
    public function setManual(int $id, ?GeoPoint $point, \DateTimeImmutable $at): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET latitude = ?, longitude = ?, coordinates_are_manual = 1, updated_at = {$this->movedUpdatedAt()}
              WHERE id = ?"
        );
        $stamp = $at->format('Y-m-d H:i:s');
        $stmt->execute([$point?->latitude, $point?->longitude, $stamp, $stamp, $id]);
    }

    /**
     * « Réinitialiser » (#1678): a human gives the point back to the
     * address. The lock is lifted, and the row holds what the address gave
     * — the point the form's own lookup found for the address being saved,
     * stamped as tried, or nothing, unstamped, so that the module's
     * geocoding task looks the address up. Never a point a human placed:
     * a module passes only the form's automatic point here.
     */
    public function release(int $id, ?GeoPoint $found, \DateTimeImmutable $at): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET latitude = ?, longitude = ?, coordinates_are_manual = 0, geocoded_at = ?,
                    updated_at = {$this->movedUpdatedAt()}
              WHERE id = ?"
        );
        $stamp = $at->format('Y-m-d H:i:s');
        $stmt->execute([$found?->latitude, $found?->longitude, $found !== null ? $stamp : null, $stamp, $stamp, $id]);
    }

    /**
     * Another row's point, carrying over whether a human placed it — a
     * manual pin that became automatic on the way over would be
     * re-geocoded by the next run, silently undoing the correction. Never
     * turns a manual row back into an automatic one.
     */
    public function copy(int $id, GeoPoint $point, bool $manual, \DateTimeImmutable $at): void
    {
        $lock = $manual ? ', coordinates_are_manual = 1' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET latitude = ?, longitude = ?{$lock}, updated_at = {$this->movedUpdatedAt()}
              WHERE id = ?"
        );
        $stamp = $at->format('Y-m-d H:i:s');
        $stmt->execute([$point->latitude, $point->longitude, $stamp, $stamp, $id]);
    }

    /**
     * The `updated_at` a write that changes what the row means must leave
     * behind: the stamp it was given, unless the stored value is already
     * that or later — then one second past the stored value. The result
     * therefore always DIFFERS from the value a task read before the write
     * (#1911), which `$at` alone does not guarantee when both fall in the
     * same second. Takes the stamp twice, as bound parameters.
     */
    private function movedUpdatedAt(): string
    {
        $next = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "datetime(updated_at, '+1 second')"
            : 'updated_at + INTERVAL 1 SECOND';

        return "CASE WHEN updated_at >= ? THEN {$next} ELSE ? END";
    }
}
