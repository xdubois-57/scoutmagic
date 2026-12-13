<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;

/**
 * Clears a duplicated scout-year label ahead of the migration that makes
 * `scout_years.label` UNIQUE (#1509).
 *
 * `ScoutYearService::ensureYear()` used to read then insert with nothing
 * to stop two requests doing it at once, so an installation can already
 * hold two rows for the same year. Adding the key over them would fail on
 * « Duplicate entry » for ever — three identical failures and the
 * migration is abandoned — so the duplicate has to go first.
 *
 * What is done, and what is refused:
 *
 * - **A duplicate nothing points to is deleted.** « Points to » is every
 *   column that references `scout_years` — by a declared foreign key, or
 *   simply named `scout_year_id` (a module's table need not declare one).
 *   Counted explicitly, never left to the foreign key: two of those keys
 *   are `ON DELETE CASCADE`, and a DELETE that cascades would remove a
 *   year's data to tidy a label.
 * - **The row that carries data is the one kept**, whichever id it has;
 *   when none does, the oldest.
 * - **Two rows that BOTH carry data are left alone**, and a French
 *   warning says so. Merging them means choosing between two members'
 *   registrations for the same year, which is the unit's decision, not a
 *   migration's. The key is then refused by the database, exactly as
 *   before, and the Maintenance page shows why.
 */
final class ScoutYearLabelDuplicates
{
    /**
     * @return list<string> one French warning per duplicate left as it was
     */
    public static function resolve(\PDO $pdo, ?JournalService $journal = null): array
    {
        $warnings = [];
        $labels = $pdo->query('SELECT label FROM scout_years GROUP BY label HAVING COUNT(*) > 1')
            ->fetchAll(\PDO::FETCH_COLUMN);
        if ($labels === []) {
            return [];
        }

        $references = self::referencingColumns($pdo);
        foreach ($labels as $label) {
            $warning = self::resolveOne($pdo, (string) $label, $references, $journal);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    /**
     * @param list<array{0: string, 1: string}> $references
     */
    private static function resolveOne(\PDO $pdo, string $label, array $references, ?JournalService $journal): ?string
    {
        $stmt = $pdo->prepare('SELECT id FROM scout_years WHERE label = ? ORDER BY id');
        $stmt->execute([$label]);
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $used = array_values(array_filter(
            $ids,
            static fn (int $id): bool => self::isReferenced($pdo, $references, $id)
        ));
        if (count($used) > 1) {
            self::record(
                $journal,
                'error',
                'scout_year_duplicate_unmerged',
                'Année scoute en double portant des données : à fusionner à la main avant la pose de la clé unique',
                ['label' => $label, 'year_ids' => implode(',', $used)]
            );

            return sprintf(
                'L\'année scoute « %s » existe en %d exemplaires qui portent tous des données (identifiants %s) : '
                . 'à fusionner à la main avant de pouvoir y poser une clé unique.',
                $label,
                count($used),
                implode(', ', $used)
            );
        }

        $kept = $used[0] ?? $ids[0];
        foreach ($ids as $id) {
            if ($id === $kept) {
                continue;
            }
            self::repointSettings($pdo, $id, $kept);
            $pdo->prepare('DELETE FROM scout_years WHERE id = ?')->execute([$id]);
            self::record(
                $journal,
                'warning',
                'scout_year_duplicate_merged',
                'Année scoute en double supprimée avant la pose de la clé unique',
                ['kept_id' => $kept, 'removed_id' => $id]
            );
        }

        return null;
    }

    /**
     * The two settings that hold a year id as a VALUE — the year the site was
     * switched to and the one the staff were moved to. No foreign key can
     * guard them and no column carries their name, so the lookup above
     * never sees them: left alone they would dangle on the deleted row and
     * the site would silently fall back to the date-computed year.
     * Re-pointed at the row that stays.
     */
    private static function repointSettings(\PDO $pdo, int $removedId, int $keptId): void
    {
        try {
            $pdo->prepare(
                'UPDATE settings SET setting_value = ?
                 WHERE module_id IS NULL AND setting_key IN (?, ?) AND setting_value = ?'
            )->execute([
                (string) $keptId,
                ScoutYearResolver::SETTING_PUBLIC_YEAR,
                ScoutYearResolver::SETTING_STAFF_YEAR,
                (string) $removedId,
            ]);
        } catch (\PDOException) {
            // No `settings` table: nothing holds a year id there.
        }
    }

    /**
     * `warning` for what the migration settled by itself, `error` for what
     * waits for a person (JournalService::log() — the reader filtering on
     * « Erreur » must see it).
     *
     * Best-effort, like MigrationRunner::journalDrop(): `event_log` is one of
     * the tables a migration may still be creating, and a journal that
     * throws here would abort the whole migration after the duplicate was
     * already deleted — a worse outcome than one missing audit line.
     *
     * @param array<string, mixed> $context
     */
    private static function record(
        ?JournalService $journal,
        string $level,
        string $event,
        string $description,
        array $context
    ): void
    {
        try {
            $journal?->log('core', $event, $level, $description, $context);
        } catch (\Throwable) {
            // See above.
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $references
     */
    private static function isReferenced(\PDO $pdo, array $references, int $yearId): bool
    {
        foreach ($references as [$table, $column]) {
            $stmt = $pdo->prepare(sprintf('SELECT 1 FROM `%s` WHERE `%s` = ? LIMIT 1', $table, $column));
            $stmt->execute([$yearId]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every (table, column) that holds a scout-year id: those with a
     * foreign key to `scout_years`, and any other column named
     * `scout_year_id`.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function referencingColumns(\PDO $pdo): array
    {
        $rows = $pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'scout_years'
             UNION
             SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'scout_year_id'"
        )->fetchAll(\PDO::FETCH_NUM);

        return array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1]], $rows);
    }
}
