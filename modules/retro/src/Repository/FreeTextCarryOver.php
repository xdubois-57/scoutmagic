<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Repository;

use Core\Security\EncryptionService;

/**
 * One free-text column of the retrospectives, encrypted, and the retired
 * plaintext column an upgraded installation still carries, emptied as its
 * values are carried over.
 *
 * Two columns use it: a comment's text (`retro_comments.body`) and the AI
 * summary of a closed board (`retro_boards.ai_summary`). Both are free text
 * written by — or derived from — the participants, and a « mot » names
 * people as often as not (« merci à X », « Y était absent »): SECURITY.md
 * §5 wants such text encrypted at rest, as it does `member_notes.body`.
 * Neither is searched, sorted or compared in SQL, so neither has a blind
 * index.
 *
 * The same carry-over as NotifyAddressCarryOver (the board's closing
 * address), clause for clause — read
 * `Modules\Rental\Repository\RentalBookingRepository::adoptLegacyCountryColumn()`
 * for the races each one closes: a guarded per-row UPDATE that never
 * reverts a newer write, the retired column emptied in the same statement
 * as every write while it exists, a stale clear value beside an encrypted
 * one erased, a failure that records nothing and never throws, and a pass
 * inside the caller's transaction that is not counted as done. One class
 * for both columns, because they differ only by their names; its state is
 * kept per `table.column`.
 *
 * One difference in the schema, and only for `retro_comments.body`: that
 * column was `NOT NULL` without a default. Left undeclared, an upgraded
 * database would keep it `NOT NULL`, and every new comment — which no
 * longer writes it — would be refused by MySQL's strict mode. So it stays
 * declared, as a nullable legacy column that nothing writes (the same
 * expand-then-contract as `inbound_messages.consumer_id`); `ai_summary`,
 * which was nullable, is simply no longer declared, as the closing address
 * was. Either way the carry-over below empties it.
 */
final class FreeTextCarryOver
{
    /**
     * Whether carryOver() has nothing left to do in this process, per
     * `table.column`. Static because several repositories are built per
     * request and the carry-over is a property of the database.
     *
     * @var array<string, bool>
     */
    private static array $carriedOver = [];

    /**
     * Whether each retired column is still there at all: absent until a
     * probe has answered. Only this says whether a statement may still NAME
     * it.
     *
     * @var array<string, bool>
     */
    private static array $legacyColumnPresent = [];

    private function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        private string $table,
        private string $legacyColumn,
        private string $encryptedColumn
    ) {
    }

    /** `retro_comments.body` → `body_encrypted`, context `retro_comments.body`. */
    public static function commentBody(\PDO $pdo, EncryptionService $encryption): self
    {
        return new self($pdo, $encryption, 'retro_comments', 'body', 'body_encrypted');
    }

    /** `retro_boards.ai_summary` → `ai_summary_encrypted`, context `retro_boards.ai_summary`. */
    public static function boardSummary(\PDO $pdo, EncryptionService $encryption): self
    {
        return new self($pdo, $encryption, 'retro_boards', 'ai_summary', 'ai_summary_encrypted');
    }

    /** The encryption context: the retired column's own name, as for the closing address. */
    public function context(): string
    {
        return $this->table . '.' . $this->legacyColumn;
    }

    public function seal(?string $text): ?string
    {
        return $text !== null && $text !== '' ? $this->encryption->encrypt($text, $this->context()) : null;
    }

    public function open(mixed $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        return $this->encryption->decrypt((string) $encrypted, $this->context());
    }

    /**
     * The text of a row read with `SELECT *`: the encrypted one when there
     * is one, otherwise what the retired column still holds. A carry-over
     * that failed (a lock wait) or was rolled back with the caller's
     * transaction leaves the text there only, and reading it as « no text »
     * would lose it: a comment shown empty, a summary that a later close
     * thinks it never generated.
     *
     * @param array<string, mixed> $row
     */
    public function valueOf(array $row): ?string
    {
        $text = $this->open($row[$this->encryptedColumn] ?? null);
        if ($text !== null) {
            return $text;
        }

        $clear = $row[$this->legacyColumn] ?? null;

        return is_string($clear) && $clear !== '' ? $clear : null;
    }

    /**
     * Runs $write with `true` when the retired column is (or may be) still
     * there — the statement then empties it in the same write — and again
     * with `false` if the engine answers that it is gone. One statement
     * rather than two: a write that CLEARS the text leaves the new column
     * NULL, which carryOver()'s guard reads as « never carried over », and
     * a stale clear value left beside it would be restored by the next pass.
     *
     * @param \Closure(bool): void $write
     */
    public function write(\Closure $write): void
    {
        if ((self::$legacyColumnPresent[$this->context()] ?? null) === false) {
            $write(false);

            return;
        }

        try {
            $write(true);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, $this->legacyColumn)) {
                throw $e;
            }

            self::$legacyColumnPresent[$this->context()] = false;
            $write(false);
        }
    }

    /**
     * Encrypts the retired plaintext column, once per process, emptying
     * each value as it carries it: a copy that left the clear value behind
     * would report success and change nothing about the defect.
     *
     * Row by row, because the ciphertext is PHP's to produce. Each UPDATE
     * names the clear value it was told to carry and requires the new
     * column to be empty, so a concurrent carry-over or a write in between
     * makes it a no-op rather than a revert. A failure leaves the flag down
     * and the next request starts over; it never throws — carrying the
     * column over is incidental to what the caller asked for. Inside the
     * caller's transaction the flag stays down too: a rollback undoes these
     * writes, and the next read repeats them.
     *
     * The flag lives in the process, so every request pays one pass. Once
     * the rows are done that pass is ONE SELECT that finds nothing, a
     * consistent read that locks no row: the stale values are found by that
     * same SELECT and emptied by id, never by an UPDATE over the whole
     * table, which InnoDB would run as a lock on every comment — on every
     * request, beside the participants posting theirs. No durable marker:
     * one would have to be trusted against a restored backup, and the scan
     * of a few thousand short rows costs less than that question.
     */
    public function carryOver(): void
    {
        $key = $this->context();
        if (self::$carriedOver[$key] ?? false) {
            return;
        }

        $table = $this->table;
        $legacy = $this->legacyColumn;
        $encrypted = $this->encryptedColumn;

        try {
            $rows = $this->pdo->query(
                "SELECT id, {$legacy}, {$encrypted} IS NOT NULL AS stale
                   FROM {$table} WHERE {$legacy} IS NOT NULL AND {$legacy} <> ''"
            );
            if ($rows === false) {
                return;
            }
            $clearRows = $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, $legacy)) {
                // A lock wait, a lost connection: nothing was learnt about
                // the column, so nothing is recorded and the next request
                // tries again.
                return;
            }

            // A fresh install, or one already carried over and dropped.
            self::$legacyColumnPresent[$key] = false;
            self::$carriedOver[$key] = true;

            return;
        }

        self::$legacyColumnPresent[$key] = true;

        try {
            $write = $this->pdo->prepare(
                "UPDATE {$table} SET {$encrypted} = ?, {$legacy} = NULL
                  WHERE id = ? AND {$legacy} = ? AND {$encrypted} IS NULL"
            );

            // A clear value beside a text a write already encrypted is stale
            // by definition — the guard above leaves it alone so as not to
            // revert the write — and nothing reads it: it goes too, so that
            // no text stays in clear on disk.
            $erase = $this->pdo->prepare(
                "UPDATE {$table} SET {$legacy} = NULL WHERE id = ? AND {$encrypted} IS NOT NULL"
            );

            foreach ($clearRows as $row) {
                if ((bool) $row['stale']) {
                    $erase->execute([(int) $row['id']]);

                    continue;
                }
                $clear = (string) $row[$legacy];
                $write->execute([$this->seal($clear), (int) $row['id'], $clear]);
            }
        } catch (\PDOException) {
            // An error naming the NEW column (a half-applied schema) says
            // nothing about the old one: record nothing, retry next time.
            return;
        }

        if (!$this->pdo->inTransaction()) {
            self::$carriedOver[$key] = true;
        }
    }

    /**
     * Does this failure mean THIS column is not there? MySQL answers
     * SQLSTATE 42S22 (« Unknown column »), SQLite « no such column ». The
     * word boundary matters: `body` is a prefix of `body_encrypted`, and
     * `\b` does not match before `_`.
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
