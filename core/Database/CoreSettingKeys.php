<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

use Core\Journal\JournalService;

/**
 * Settles the core rows of `settings` once `core_setting_key` exists (#1808).
 *
 * `(module_id, setting_key)` is unique, but NULL is never equal to NULL in a
 * unique index, so a core setting (`module_id IS NULL`) was never held single:
 * two first registrations of one key could both land. The column
 * `core_setting_key`, which `SettingRepository::insert()` fills with the key
 * of a core row, carries the unique index that does hold it. Two things are
 * left for this class, both about the rows that predate the column:
 *
 * - **The duplicates go, the first row stays.** Every read of a core setting
 *   answers from its lowest id, so that is the row the application has been
 *   living with. The others are removed, never merged: every write of a core
 *   value (`updateValue()`, `replaceIfUnchanged()`) reached all of them, so a
 *   value that differs between two is not a choice anybody made. One
 *   `core_setting_duplicate_removed` warning names each key — a setting's
 *   name, never its value.
 * - **The rows are given their key**, which is what makes the unique index
 *   cover them. A row nobody filled is not wrong, only unprotected, and a core
 *   key's row exists before anyone registers it again, so the race the index
 *   guards is the first registration, not a later one.
 *
 * Called by `MigrationRunner` after the DDL of a pass, and cheap when there is
 * nothing to do: two queries, one for a core row still without its key and one
 * for a key held twice.
 */
final class CoreSettingKeys
{
    /** What the migration says when it could not give the core rows their key. */
    public const UNSETTLED = 'Des réglages du cœur n\'ont pas pu recevoir leur clé d\'unicité : '
        . 'la migration la reprendra au prochain passage.';

    /**
     * @return list<string> a French warning when the rows could not be settled: the migration counts it as a
     *                       failed step, so the pass stays open and tries again instead of caching its hash
     */
    public static function settle(\PDO $pdo, ?JournalService $journal = null): array
    {
        try {
            $unkeyed = self::hasRowWithoutKey($pdo);
        } catch (\PDOException $e) {
            // No `settings` table, or no `core_setting_key` column yet (the
            // statement that adds it failed, or this pass has none): nothing
            // can be settled, and the pass that adds it will. Only that: a
            // lock wait or a lost connection is no « nothing to settle » and
            // must keep the pass open like any other refusal. SQLite words
            // a missing table or column as a generic error, and has one
            // writer at a time, so there it is the only thing the probe can mean.
            $missing = in_array($e->errorInfo[0] ?? '', ['42S02', '42S22'], true)
                || $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';

            return $missing ? [] : [self::UNSETTLED];
        }

        // Whether or not a row lacks its key: the column and its unique index
        // are two statements, checkpointed apart, and two registrations can
        // both write the same key in the window between them — duplicates
        // that are already keyed, which the index then refuses for ever.
        try {
            self::removeDuplicates($pdo, $journal);
        } catch (\PDOException) {
            // A lock wait, a deadlock: a failed step like any other refusal,
            // not a 500 for the visitor whose request ran the migration.
            return [self::UNSETTLED];
        }

        if (!$unkeyed) {
            return [];
        }

        try {
            self::fill($pdo);
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? '') === '23000') {
                // A registration slipped in between the clean-up and the
                // fill and now holds a key a row of ours is about to take:
                // clean once more.
                try {
                    self::removeDuplicates($pdo, $journal);
                    self::fill($pdo);

                    return [];
                } catch (\PDOException) {
                    // Reported below, like any other refusal.
                }
            }

            return [self::UNSETTLED];
        }

        return [];
    }

    private static function fill(\PDO $pdo): void
    {
        $pdo->exec(
            'UPDATE settings SET core_setting_key = setting_key '
            . 'WHERE module_id IS NULL AND core_setting_key IS NULL'
        );
    }

    private static function hasRowWithoutKey(\PDO $pdo): bool
    {
        $stmt = $pdo->query('SELECT 1 FROM settings WHERE module_id IS NULL AND core_setting_key IS NULL LIMIT 1');

        return $stmt !== false && $stmt->fetchColumn() !== false;
    }

    private static function removeDuplicates(\PDO $pdo, ?JournalService $journal): void
    {
        $keys = $pdo->query(
            'SELECT setting_key FROM settings WHERE module_id IS NULL GROUP BY setting_key HAVING COUNT(*) > 1'
        )->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($keys as $key) {
            $find = $pdo->prepare('SELECT MIN(id) FROM settings WHERE module_id IS NULL AND setting_key = ?');
            $find->execute([$key]);
            $kept = (int) $find->fetchColumn();
            if ($kept <= 0) {
                // MIN() over no row is NULL, not an empty result: every row of
                // the key went away since the duplicates were listed, and
                // `id <> 0` would take whatever registered it again with them.
                continue;
            }

            $delete = $pdo->prepare('DELETE FROM settings WHERE module_id IS NULL AND setting_key = ? AND id <> ?');
            $delete->execute([$key, $kept]);

            self::record($journal, (string) $key, $delete->rowCount());
        }
    }

    /**
     * Best-effort, like `ScoutYearLabelDuplicates`: `event_log` may be a
     * table the same migration is still creating, and a journal that throws
     * must not stop the clean-up after the duplicate is already gone.
     */
    private static function record(?JournalService $journal, string $key, int $removed): void
    {
        try {
            $journal?->log(
                'core',
                'core_setting_duplicate_removed',
                'warning',
                'Réglage du cœur en double supprimé avant la pose de la clé unique',
                ['setting_key' => $key, 'removed' => $removed]
            );
        } catch (\Throwable) {
            // See above.
        }
    }
}
