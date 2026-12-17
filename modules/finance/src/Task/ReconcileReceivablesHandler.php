<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Task;

use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\TreasurerScope;

/**
 * The nightly safety net under Service\ReceivableAllocationService.
 *
 * Allocations are normally written the moment they can be: after a bank
 * import, when a receivable is created, when its amount moves. This task
 * exists for what those three cannot reach — chiefly an installation that
 * had receivables and movements before allocations existed at all, whose
 * whole history has to be matched once, and any allocation a failure left
 * half-written.
 *
 * It is deliberately idempotent and cheap on a settled installation: the
 * pass writes only when a computed amount differs from the stored one, so
 * a night with nothing to do writes nothing.
 *
 * No visitor is acting here, so the account partition
 * (Service\TreasurerScope) is not narrowed against anybody — the same
 * "system caller" stance the reference-dataset builder takes. That is
 * safe because this task performs no human gesture: it only recomputes
 * automatic allocations, and never touches a row a treasurer wrote.
 */
class ReconcileReceivablesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'reconcile_receivables';
    public const REFERENCE = 'nightly';

    /** When the first run of a seeded chain is due: the next night, like every re-armed run. */
    public const NEXT_RUN = 'tomorrow 04:00';

    /**
     * Seed the chain — from the shared scheduler bootstrap, so on every
     * request and every cron pass, whether or not anybody ever opens
     * « Configuration > Finances » (issue #1445). seed() and not rearm(),
     * see SchedulerService::seed().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seed('finance', self::TASK_KEY, self::REFERENCE, self::NEXT_RUN);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        // Core\Scheduler has no first-class recurring task, so a run that
        // throws must still put the next one on the clock, or the safety
        // net is gone until somebody notices — without the re-arm hiding
        // why the run failed (RecurringRun).
        RecurringRun::run(
            $context,
            'finance',
            self::TASK_KEY,
            fn() => $this->reconcileEveryAccount($context),
            fn() => $this->scheduleNextRun($context)
        );
    }

    private function reconcileEveryAccount(TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        $accountRepository = new AccountRepository($pdo, $context->encryption);
        $service = new ReceivableAllocationService(
            new ExpectedReceivableRepository($pdo, $context->encryption),
            new ReceivableAllocationRepository($pdo),
            new TransactionRepository($pdo, $context->encryption),
            $accountRepository,
            new AccountVisibility(TreasurerScope::systemCaller())
        );

        $changed = 0;
        $accounts = 0;
        foreach ($accountRepository->findAllOrdered() as $account) {
            // One account at a time, each on its own: a receivable that
            // cannot be read on one account must not leave every account
            // after it unreconciled for the night — and, the night after,
            // for the same reason.
            try {
                $written = $service->reconcileAccount($account->id);
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                self::journalAccountFailure($context, $account->id, $e);
                continue;
            }
            if ($written > 0) {
                $changed += $written;
                $accounts++;
            }
        }

        // Only when it changed something. A settled installation writes
        // nothing on this pass by design, and a nightly line saying so
        // would be the flood rather than the answer — Configuration >
        // Actions planifiées already shows that the task ran, and the
        // scheduler journals a routine run only when it fails (issue
        // #1451). But an imputation that appeared overnight, with nobody
        // having touched anything, is exactly the thing a treasurer comes
        // asking about.
        if ($changed > 0) {
            $context->journal->log(
                'finance',
                'receivable_allocations_reconciled',
                'info',
                sprintf(
                    '%d imputation(s) recalculée(s) sur %d compte(s) par le rapprochement nocturne.',
                    $changed,
                    $accounts
                ),
                ['allocations' => $changed, 'accounts' => $accounts]
            );
        }
    }

    private function scheduleNextRun(TaskContext $context): void
    {
        $schedulerService = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));

        $existing = $schedulerService->find('finance', self::TASK_KEY, self::REFERENCE);
        if ($existing !== null && $existing['status'] === 'pending' && strtotime($existing['run_at']) > time()) {
            return;
        }

        $schedulerService->rearm(
            'finance',
            self::TASK_KEY,
            self::REFERENCE,
            new \DateTimeImmutable('tomorrow 04:00'),
        );
    }

    /**
     * Said in the journal, and never at the price of the other accounts: a
     * journal that cannot be written either — the same database trouble
     * that failed this account, often — falls back to the PHP error log
     * instead of ending the loop, as RecurringRun does for its own line.
     */
    private static function journalAccountFailure(TaskContext $context, int $accountId, \Throwable $failure): void
    {
        try {
            $context->journal->log(
                'finance',
                'receivable_reconciliation_failed',
                'error',
                'Rapprochement nocturne des créances échoué pour un compte ; les autres comptes sont traités.',
                ['account_id' => $accountId, 'error_class' => $failure::class]
            );
        } catch (\Throwable $journalFailure) {
            error_log(sprintf(
                'ScoutMagic finance: could not journal receivable_reconciliation_failed'
                    . ' for account %d (%s; journal: %s)',
                $accountId,
                $failure::class,
                $journalFailure::class
            ));
        }
    }
}
