<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

/**
 * How a pass ends when a task has just replaced what the pass stands on
 * (issue #1440), and what becomes of the rows it claimed and has not
 * started yet.
 *
 * A pass claims its whole list at once ({@see SchedulerRepository::claimOverdue()})
 * and then works through it in one PHP process. A task that replaces the
 * code on disk or the database under that process returns normally, and
 * without this the loop went on to the next row: classes half from the
 * old version and half from the new one, or a query against a database
 * that was just restored or emptied. A handler asks for the end through
 * {@see TaskContext::endPass()}; {@see SchedulerRunner::processOverdue()}
 * stops after that task, and `public/cron.php` exits without its end of
 * pass.
 */
enum PassEnd
{
    /**
     * The database is still the one the rows were claimed from — the code
     * was replaced, or the database was put back from a copy this very
     * pass took. The rows not started go back to 'pending' for the next
     * pass, which runs them with the new code; nothing was attempted, so
     * nothing is counted against them ({@see SchedulerRepository::release()}).
     */
    case ReleaseRemaining;

    /**
     * The database was replaced by another one, or emptied. The ids the
     * pass holds in memory name rows of a database that is gone, or a row
     * of the new one that merely shares the id: none is touched. What the
     * replacing task left in the queue is what the next pass finds —
     * {@see SchedulerRepository::startCleanAfterDatabaseReplaced()} after
     * a restore, an empty table after a reset.
     */
    case AbandonRemaining;

    /**
     * The stronger of two requests: a task that first replaced the code
     * and then the database (an update rolled back from an older copy)
     * cannot have its rows handed back.
     */
    public function strongest(?self $other): self
    {
        return $this === self::AbandonRemaining || $other === self::AbandonRemaining
            ? self::AbandonRemaining
            : self::ReleaseRemaining;
    }
}
