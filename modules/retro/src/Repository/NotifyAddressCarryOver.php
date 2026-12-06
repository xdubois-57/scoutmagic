<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Repository;

use Core\Security\EncryptionService;

/**
 * The closing address of a board, encrypted, and the retired plaintext
 * column an upgraded installation still carries, emptied as its values are
 * carried over.
 *
 * `retro_boards.close_notify_email` was a clear `VARCHAR(255)` holding an
 * e-mail address — personal data, which SECURITY.md §5 wants encrypted at
 * rest. It is now `close_notify_email_encrypted` with a blind index. The
 * old column no longer appears in schema.sql, so MigrationRunner leaves it
 * on an upgraded database (its data-loss safety net), and drops.sql does
 * not drop it either, because doing both in one release would race this
 * carry-over.
 *
 * The same carry-over as
 * `Modules\Rental\Repository\RentalBookingRepository::adoptLegacyCountryColumn()`,
 * step for step, and for the same reasons — read its docblock for the races
 * each clause closes. A class of its own rather than a method of
 * BoardRepository because TWO repositories read the address:
 * BoardRepository for the board itself, and RetroPrivacyRepository for the
 * RGPD copy and erasure, which must neither miss a value still in clear nor
 * leave one behind when it erases.
 */
final class NotifyAddressCarryOver
{
    public const ENCRYPTION_CONTEXT = 'retro_boards.close_notify_email';

    /**
     * Blind-index purpose. Shared with nothing else: an address indexed for
     * one feature must never match the same address indexed for another,
     * or the two become linkable.
     */
    public const BLIND_INDEX_PURPOSE = 'retro_board_close_notify_email';

    /** The retired plaintext column. */
    public const LEGACY_COLUMN = 'close_notify_email';

    /**
     * Whether carryOver() has nothing left to do in this process. Static
     * because several repositories are built per request and the carry-over
     * is a property of the database, not of any one of them.
     */
    private static bool $carriedOver = false;

    /**
     * Whether the retired column is still there at all: null until a probe
     * has answered. Only this says whether a statement may still NAME it.
     */
    private static ?bool $legacyColumnPresent = null;

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    /**
     * The address as stored: ciphertext and blind index, or two nulls.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function seal(?string $address): array
    {
        $address = $address !== null ? trim($address) : null;
        if ($address === null || $address === '') {
            return [null, null];
        }

        return [
            $this->encryption->encrypt($address, self::ENCRYPTION_CONTEXT),
            $this->blindIndex($address),
        ];
    }

    public function blindIndex(string $address): string
    {
        return $this->encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex($address),
            self::BLIND_INDEX_PURPOSE
        );
    }

    public function open(mixed $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        return $this->encryption->decrypt((string) $encrypted, self::ENCRYPTION_CONTEXT);
    }

    /**
     * The address of a `retro_boards` row read with `SELECT *`: the
     * encrypted one when there is one, otherwise what the retired column
     * still holds. A carry-over that failed (a lock wait) or was rolled back
     * with the caller's transaction leaves the address there only; reading
     * it as « no address » would show an empty field on the board's
     * settings, and the next save would erase the address for good.
     *
     * @param array<string, mixed> $row
     */
    public function addressOf(array $row): ?string
    {
        $address = $this->open($row['close_notify_email_encrypted'] ?? null);
        if ($address !== null) {
            return $address;
        }

        $clear = $row[self::LEGACY_COLUMN] ?? null;
        $clear = is_string($clear) ? trim($clear) : '';

        return $clear !== '' ? $clear : null;
    }

    /**
     * Runs $write with `true` when the retired column is (or may be) still
     * there — the statement then empties it in the same write — and again
     * with `false` if the engine answers that it is gone.
     *
     * One statement rather than two, as in RentalBookingRepository::
     * writeBillingIdentity(): a chief who CLEARS the address leaves the new
     * column NULL, which is what carryOver()'s guard reads as « never
     * carried over »; a stale clear value left beside it would be restored
     * by the next pass.
     *
     * @param \Closure(bool): void $write
     */
    public function write(\Closure $write): void
    {
        if (self::$legacyColumnPresent === false) {
            $write(false);

            return;
        }

        try {
            $write(true);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, self::LEGACY_COLUMN)) {
                throw $e;
            }

            self::$legacyColumnPresent = false;
            $write(false);
        }
    }

    /**
     * Runs $read, a statement naming the retired column, unless the column
     * is known to be gone, and answers [] if the engine says it is gone.
     *
     * An unknown state — the probe failed this time, a lock wait — is not
     * an absence: the read is tried, and any other failure reaches the
     * caller, so that an RGPD copy or erasure fails visibly rather than
     * reporting an incomplete answer as a complete one.
     *
     * @template T
     * @param \Closure(): list<T> $read
     * @return list<T>
     */
    public function readLegacy(\Closure $read): array
    {
        $this->carryOver();
        if (self::$legacyColumnPresent === false) {
            return [];
        }

        try {
            return $read();
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, self::LEGACY_COLUMN)) {
                throw $e;
            }

            self::$legacyColumnPresent = false;

            return [];
        }
    }

    /**
     * Encrypts the retired plaintext column, once per process, emptying
     * each value as it carries it: a copy that left the clear value behind
     * would report success and change nothing about the defect.
     *
     * Row by row, because the ciphertext is PHP's to produce. Each UPDATE
     * names the clear value it was told to carry and requires the new
     * column to be empty, so a concurrent carry-over or a chief's save in
     * between makes it a no-op rather than a revert. A failure leaves the
     * flag down and the next request starts over; it never throws —
     * carrying the column over is incidental to what the caller asked for.
     *
     * Inside the caller's transaction the flag stays down too: a rollback
     * (a refused purge) undoes these writes, and a flag raised before the
     * commit would skip the carry-over for the rest of the process. The
     * next read repeats it, which costs one SELECT once the rows are done.
     */
    public function carryOver(): void
    {
        if (self::$carriedOver) {
            return;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT id, close_notify_email FROM retro_boards
                 WHERE close_notify_email IS NOT NULL AND close_notify_email <> \'\''
            );
            if ($rows === false) {
                return;
            }
            $legacy = $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, self::LEGACY_COLUMN)) {
                // A lock wait, a lost connection: nothing was learnt about
                // the column, so nothing is recorded and the next request
                // tries again.
                return;
            }

            // A fresh install, or one already carried over and dropped.
            self::$legacyColumnPresent = false;
            self::$carriedOver = true;

            return;
        }

        self::$legacyColumnPresent = true;

        try {
            $write = $this->pdo->prepare(
                'UPDATE retro_boards
                    SET close_notify_email_encrypted = ?, close_notify_email_blind_index = ?,
                        close_notify_email = NULL
                  WHERE id = ? AND close_notify_email = ?
                    AND close_notify_email_encrypted IS NULL'
            );

            foreach ($legacy as $row) {
                $clear = (string) $row['close_notify_email'];
                [$encrypted, $index] = $this->seal($clear);
                $write->execute([$encrypted, $index, (int) $row['id'], $clear]);
            }

            // A clear value beside an address a save already wrote is stale
            // by definition — the guard above leaves it alone so as not to
            // revert the save — and nothing reads it: it goes too, so that
            // no address stays in clear on disk.
            $this->pdo->exec(
                'UPDATE retro_boards SET close_notify_email = NULL
                  WHERE close_notify_email IS NOT NULL AND close_notify_email_encrypted IS NOT NULL'
            );
        } catch (\PDOException) {
            // An error naming the NEW columns (a half-applied schema) says
            // nothing about the old one: record nothing, retry next time.
            return;
        }

        if (!$this->pdo->inTransaction()) {
            self::$carriedOver = true;
        }
    }

    /**
     * Does this failure mean THIS column is not there? MySQL answers
     * SQLSTATE 42S22 (« Unknown column »), SQLite « no such column ». The
     * word boundary matters: `close_notify_email` is a prefix of
     * `close_notify_email_encrypted`, and `\b` does not match before `_`.
     */
    private static function saysTheColumnIsGone(\PDOException $failure, string $column): bool
    {
        $message = $failure->getMessage();

        $missing = $failure->getCode() === '42S22'
            || stripos($message, 'no such column') !== false
            || stripos($message, 'unknown column') !== false;

        return $missing && preg_match('/\b' . preg_quote($column, '/') . '\b/i', $message) === 1;
    }
}
