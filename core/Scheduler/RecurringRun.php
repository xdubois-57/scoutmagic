<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

use Core\Journal\JournalService;

/**
 * Runs one occurrence of a recurring chain, then re-arms it — whether
 * the run succeeded or threw — without letting the re-arm hide why the
 * run failed (issues #1445, #1601).
 *
 * A re-arm in a bare `finally` would do the second half wrong. The re-arm
 * reads and writes `scheduled_actions`, so a run that failed because the
 * connection went is a run whose re-arm fails too; an exception thrown
 * from a `finally` REPLACES the one in flight, and the scheduler would
 * record the re-arm's error as the task's failure (`last_error`,
 * `scheduler_task_failed`) instead of the cause. That is the same trap
 * SchedulerRunner::journalSafely() closes for the journal, and
 * tests/Architecture/RearmOutsideBareFinallyTest refuses the shape in
 * every task handler.
 *
 * So, after a failed run, a failed re-arm is journaled on its own line and
 * the run's own exception is what propagates. After a successful run, the
 * re-arm's failure IS the failure, and propagates: the scheduler records
 * it, and the composition root seeds the chain again on the next request
 * (SchedulerService::seed()).
 *
 * Born in the finance module (`Modules\Finance\Task\RecurringRun`) and
 * moved here once every handler of the core and of the modules needed it.
 */
final class RecurringRun
{
    /**
     * @param string $category 'core' or the module id — where the lost re-arm is journaled
     * @param string $taskKey  the chain's task key, carried in the journal context
     * @param \Closure(): void $run
     * @param \Closure(): void $rearm
     */
    public static function run(
        TaskContext $context,
        string $category,
        string $taskKey,
        \Closure $run,
        \Closure $rearm
    ): void {
        try {
            $run();
        } catch (\Throwable $failure) {
            try {
                $rearm();
            } catch (\Throwable $rearmFailure) {
                self::journalRearmFailure($context, $category, $taskKey, $rearmFailure);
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
    private static function journalRearmFailure(
        TaskContext $context,
        string $category,
        string $taskKey,
        \Throwable $rearmFailure
    ): void {
        try {
            $context->journal->log(
                $category,
                'task_rearm_failed',
                'error',
                'La prochaine exécution d\'une tâche planifiée n\'a pas pu être inscrite après son échec.',
                ['task_key' => $taskKey, 'error_class' => $rearmFailure::class]
            );
        } catch (\Throwable $journalFailure) {
            error_log(sprintf(
                'ScoutMagic %s: could not journal task_rearm_failed for %s (%s; journal: %s: %s)',
                $category,
                $taskKey,
                $rearmFailure::class,
                $journalFailure::class,
                JournalService::fit($journalFailure->getMessage(), 300)
            ));
        }
    }
}
