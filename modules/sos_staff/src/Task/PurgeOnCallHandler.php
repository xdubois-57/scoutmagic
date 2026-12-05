<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Task;

use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * The duty planning kept for one year, and no longer (issue #1681).
 *
 * `OnCallService::cleanupOlderThanOneYear()` deletes the assignments (a
 * member id and a date) and the scheduled transitions older than a year —
 * but it was called from one place only, right after an administrator saved
 * a month of the planning. A unit that stopped planning kept every old duty
 * in the database for as long as nobody saved a month: a retention period
 * that depended on an unrelated human action.
 *
 * This task is the schedule that was missing: once a day, self-rearmed by
 * `handle()` itself, failed run or not (the pattern of
 * `ReconcileRedirectHandler`: a task is marked done only after `handle()`
 * returns, so `bootstrap()` would find itself pending and end the chain
 * after one run). The call after a save
 * stays — it is harmless — but is no longer the only one.
 */
final class PurgeOnCallHandler implements TaskHandlerInterface
{
    public const MODULE_ID = 'sos_staff';
    public const TASK_KEY = 'purge_oncall';
    public const REFERENCE = 'daily';
    public const INTERVAL_SECONDS = 86400;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        try {
            $deleted = SosTaskServices::build($context)->onCall->cleanupOlderThanOneYear();
            $this->journalDeletion($deleted, $context);
        } catch (\Throwable $failure) {
            // Tomorrow, not never: but an exception thrown from a `finally`
            // REPLACES the one in flight, and the re-arm shares the
            // connection that may be why the purge failed. So after a failed
            // purge a failed re-arm is logged on its own and the purge's own
            // exception is what the scheduler records (the shape of
            // Finance's RecurringRun, issue #1445 — not importable across
            // the module boundary).
            try {
                $this->rearm($context);
            } catch (\Throwable $rearmFailure) {
                error_log(sprintf(
                    'ScoutMagic sos_staff: could not re-arm the on-call purge after its failure (%s: %s)',
                    $rearmFailure::class,
                    $rearmFailure->getMessage()
                ));
            }

            throw $failure;
        }

        // After a purge that worked, a failed re-arm IS the failure: it
        // propagates, and the composition root seeds the chain again.
        $this->rearm($context);
    }

    private function rearm(TaskContext $context): void
    {
        SchedulerService::forPdo($context->connection->getPdo())
            ->rearmAfter(self::MODULE_ID, self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }

    /**
     * What the purge removed, as a count and nothing else: no member id, no
     * date. Nothing at all when nothing was due, so a quiet unit's journal
     * does not gain a line a day. A journal that cannot be written must not
     * turn a purge that worked into a failed task — the line goes to the PHP
     * error log instead.
     */
    private function journalDeletion(int $deleted, TaskContext $context): void
    {
        if ($deleted < 1) {
            return;
        }

        try {
            $context->journal->log(
                self::MODULE_ID,
                'oncall_purged',
                'info',
                $deleted . ' garde(s) de plus d\'un an supprimée(s) du planning SOS',
                ['deleted' => $deleted]
            );
        } catch (\Throwable $e) {
            error_log(sprintf(
                'ScoutMagic sos_staff: could not journal the on-call purge of %d row(s) (%s: %s)',
                $deleted,
                $e::class,
                $e->getMessage()
            ));
        }
    }

    /**
     * Called from the composition roots, so on every request — see
     * SchedulerService::seed() for why that must not be rearm().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter(self::MODULE_ID, self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
