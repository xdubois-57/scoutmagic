<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Repository;

use PDO;

/**
 * `llm_call_days` and `llm_call_categories` — what the installation has
 * asked its AI provider today (#1835).
 *
 * **The reservation is one statement.** Reading the counter and then writing
 * it would let two processes — a page and a scheduled task — both see
 * « 999 / 1000 » and both go. Instead the counter is raised by an UPDATE
 * that only matches while it is below the cap, so the database hands the
 * last call to exactly one of them. The statement always changes the row it
 * matches, which is why `rowCount()` means the same thing on MySQL (rows
 * changed) and SQLite (rows matched); the …OnMysqlTest holds that premise.
 *
 * Portable on purpose: the first call of a day inserts its row and a caught
 * integrity violation (a second process was first) falls back to the UPDATE,
 * with no INSERT IGNORE (SQLite spells it otherwise).
 */
class CallBudgetRepository
{
    /** Days of history kept — two months is enough to see a trend, and nothing reads further back. */
    public const RETENTION_DAYS = 62;

    public const REFUSED = 0;
    public const RESERVED = 1;
    public const FIRST_OF_THE_DAY = 2;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Takes one call of $day's budget, or reports that none is left.
     *
     * @param string $day 'Y-m-d'
     * @param int $cap strictly positive
     * @return int REFUSED, RESERVED, or FIRST_OF_THE_DAY (reserved, and it
     *             created the day's row — the one moment to tidy old days)
     */
    public function reserve(string $day, int $cap): int
    {
        $reserved = $this->raise($day, $cap);

        if (!$reserved) {
            try {
                // The day's first call. A cap is never below 1, so the first
                // call is always within it.
                $this->pdo->prepare('INSERT INTO llm_call_days (usage_day, calls_used) VALUES (?, 1)')
                    ->execute([$day]);

                return self::FIRST_OF_THE_DAY;
            } catch (\PDOException $error) {
                if ((string) $error->getCode() !== '23000') {
                    throw $error;
                }
            }

            // The row exists — it was there already, or another process
            // created it between our UPDATE and our INSERT. Decide on it.
            $reserved = $this->raise($day, $cap);
        }

        return $reserved ? self::RESERVED : self::REFUSED;
    }

    private function raise(string $day, int $cap): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE llm_call_days SET calls_used = calls_used + 1 WHERE usage_day = ? AND calls_used < ?'
        );
        $statement->execute([$day, $cap]);

        return $statement->rowCount() === 1;
    }

    public function used(string $day): int
    {
        $statement = $this->pdo->prepare('SELECT calls_used FROM llm_call_days WHERE usage_day = ?');
        $statement->execute([$day]);
        $value = $statement->fetchColumn();

        return $value === false ? 0 : (int) $value;
    }

    /**
     * Claims the day's one « cap reached » notice. True for exactly one
     * caller per day, however many are refused at once.
     */
    public function claimCapNotice(string $day, string $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE llm_call_days SET cap_notified_at = ? WHERE usage_day = ? AND cap_notified_at IS NULL'
        );
        $statement->execute([$now, $day]);

        return $statement->rowCount() === 1;
    }

    /** Statistics only: a failure here is the caller's to swallow. */
    public function countCategory(string $day, string $category): void
    {
        $sql = 'INSERT INTO llm_call_categories (usage_day, category, calls) VALUES (?, ?, 1)'
            . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? ' ON CONFLICT(usage_day, category) DO UPDATE SET calls = calls + 1'
                : ' ON DUPLICATE KEY UPDATE calls = calls + 1');

        $this->pdo->prepare($sql)->execute([$day, $category]);
    }

    /** @return array<string, int> category => calls */
    public function categoriesFor(string $day): array
    {
        $statement = $this->pdo->prepare('SELECT category, calls FROM llm_call_categories WHERE usage_day = ?');
        $statement->execute([$day]);

        $totals = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $totals[(string) $row['category']] = (int) $row['calls'];
        }

        return $totals;
    }

    /** Drops what is older than the retention window; returns the rows removed. */
    public function purgeBefore(string $day): int
    {
        $total = 0;
        foreach (
            [
                'DELETE FROM llm_call_days WHERE usage_day < ?',
                'DELETE FROM llm_call_categories WHERE usage_day < ?',
            ] as $sql
        ) {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([$day]);
            $total += $statement->rowCount();
        }

        return $total;
    }
}
