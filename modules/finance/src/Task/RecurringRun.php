<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Task;

use Core\Journal\JournalService;
use Core\Scheduler\TaskContext;

/**
 * Runs one occurrence of a recurring chain, then re-arms it — whether
 * the run succeeded or threw — without letting the re-arm hide why the
 * run failed (issue #1445).
 *
 * A re-arm in a bare `finally` would do the second half wrong. The re-arm
 * reads and writes `scheduled_actions`, so a run that failed because the
 * connection went is a run whose re-arm fails too; an exception thrown
 * from a `finally` REPLACES the one in flight, and the scheduler would
 * record the re-arm's error as the task's failure (`last_error`,
 * `scheduler_task_failed`) instead of the cause. That is the same trap
 * Core\Scheduler\SchedulerRunner::journalSafely() closes for the journal.
 *
 * So, after a failed run, a failed re-arm is journaled on its own line and
 * the run's own exception is what propagates. After a successful run, the
 * re-arm's failure IS the failure, and propagates: the scheduler records
 * it, and the composition root seeds the chain again on the next request
 * (SchedulerService::seed()).
 */
final class RecurringRun
{
    /**
     * @param \Closure(): void $run
     * @param \Closure(): void $rearm
     */
    public static function run(TaskContext $context, string $taskKey, \Closure $run, \Closure $rearm): void
    {
        try {
            $run();
        } catch (\Throwable $failure) {
            try {
                $rearm();
            } catch (\Throwable $rearmFailure) {
                self::journalRearmFailure($context, $taskKey, $rearmFailure);
            }

            throw $failure;
        }

        $rearm();
    }

    /**
     * Best effort: the journal shares the connection that just failed, and
     * a journal write that throws here would replace the run's exception
     * just the same. What it would have said goes to the PHP error log.
     */
    private static function journalRearmFailure(TaskContext $context, string $taskKey, \Throwable $rearmFailure): void
    {
        try {
            $context->journal->log(
                'finance',
                'task_rearm_failed',
                'error',
                'La prochaine exécution d\'une tâche planifiée des finances n\'a pas pu être inscrite après son échec.',
                ['task_key' => $taskKey, 'error_class' => $rearmFailure::class]
            );
        } catch (\Throwable $journalFailure) {
            error_log(sprintf(
                'ScoutMagic finance: could not journal task_rearm_failed for %s (%s; journal: %s: %s)',
                $taskKey,
                $rearmFailure::class,
                $journalFailure::class,
                JournalService::fit($journalFailure->getMessage(), 300)
            ));
        }
    }
}
