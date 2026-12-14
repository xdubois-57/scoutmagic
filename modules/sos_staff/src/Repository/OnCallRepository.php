<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Repository;

use Core\Database\AdvisoryLock;

class OnCallRepository
{
    /**
     * One planning save at a time (issue #1520): the month a save was
     * prepared from is compared with the month as stored, then replaced,
     * and nothing may slip in between.
     */
    public const PLANNING_LOCK = 'sos_oncall_planning';

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return OnCallAssignment[]
     */
    public function findForRange(string $fromDate, string $toDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM sos_oncall_assignments WHERE assignment_date BETWEEN ? AND ? ORDER BY assignment_date ASC, '
                . 'id ASC'
        );
        $stmt->execute([$fromDate, $toDate]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @return OnCallAssignment[]
     */
    public function findForDate(string $date): array
    {
        return $this->findForRange($date, $date);
    }

    /**
     * Every assignment currently stored — bounded in practice by the >1
     * year purge (module spec §6), not by this query. Used by
     * Service\CalendarSyncService::resync(), which rebuilds every synced
     * calendar event from scratch on each call.
     *
     * @return OnCallAssignment[]
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM sos_oncall_assignments ORDER BY assignment_date ASC, id ASC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([$this, 'hydrate'], $rows);
    }

    /**
     * Replace every assignment within [fromDate, toDate] with $assignments
     * in one transaction — matches the admin page's "save the complete
     * month state" behavior (module spec §2.6): sparse storage, so a
     * member with no row for a day is simply "available".
     *
     * @param OnCallAssignment[] $assignments
     */
    public function replaceRange(string $fromDate, string $toDate, array $assignments): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('DELETE FROM sos_oncall_assignments WHERE assignment_date BETWEEN ? AND ?');
            $stmt->execute([$fromDate, $toDate]);

            $insert = $this->pdo->prepare(
                'INSERT INTO sos_oncall_assignments (member_id, assignment_date, state) VALUES (?, ?, ?)'
            );
            foreach ($assignments as $assignment) {
                $insert->execute([$assignment->memberId, $assignment->date, $assignment->state]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * replaceRange(), only if $accept agrees with the range as it is stored
     * now (issue #1520: a planning saved from a tab loaded before somebody
     * else's change). Reading, deciding and writing hold one advisory lock;
     * a save that cannot take it at once is refused like a stale one — the
     * other save is changing this very planning.
     *
     * @param OnCallAssignment[] $assignments
     * @param \Closure(OnCallAssignment[]): bool $accept
     * @return OnCallAssignment[]|null the range as it was before, null when
     *         nothing was written
     */
    public function replaceRangeIf(string $fromDate, string $toDate, array $assignments, \Closure $accept): ?array
    {
        if (!AdvisoryLock::acquire($this->pdo, self::PLANNING_LOCK)) {
            return null;
        }
        try {
            $current = $this->findForRange($fromDate, $toDate);
            if (!$accept($current)) {
                return null;
            }
            $this->replaceRange($fromDate, $toDate, $assignments);

            return $current;
        } finally {
            AdvisoryLock::release($this->pdo, self::PLANNING_LOCK);
        }
    }

    /**
     * Purge assignments older than one year (module spec §6). Returns the
     * number of rows deleted.
     */
    public function deleteOlderThan(string $cutoffDate): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM sos_oncall_assignments WHERE assignment_date < ?');
        $stmt->execute([$cutoffDate]);
        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): OnCallAssignment
    {
        return new OnCallAssignment(
            memberId: (int) $row['member_id'],
            date: (string) $row['assignment_date'],
            state: (string) $row['state']
        );
    }
}
