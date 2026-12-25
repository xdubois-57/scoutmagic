<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Task;

use Core\Config\SettingException;
use Core\Config\SettingService;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\TransactionRepository;

/**
 * The movements imported under a key made up from the line's text
 * (`bnp-…`), deleted once after the update that stopped writing them, then
 * never again (issue #2073, the maintainer's decision).
 *
 * A BNP line is identified by the bank's own reference and nothing else.
 * One of these rows would come back beside itself the day the same line is
 * exported with its reference, so it goes: its receipts are pending again
 * (their files untouched), what it paid is owed again, and the balances,
 * computed from the movements that remain, follow by themselves. The
 * journal says how many, account by account, and nothing when there was
 * none.
 *
 * Under the locks the monthly purge takes, in its order — the account's
 * receivables, then the movements — so a gesture on one of these payments
 * waits, finds the movement gone and writes nothing (ARCHITECTURE.md §8.81).
 * One transaction per account: a run that stops halfway leaves whole
 * accounts, and the next one takes the others.
 */
class RemoveFallbackKeyMovementsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'remove_fallback_key_movements';
    public const REFERENCE = 'fallback-keys';

    /** Set once a run went through every account: never seeded again. */
    public const DONE_SETTING = 'finance_fallback_key_movements_removed_at';

    private const FIRST_RUN_SECONDS = 60;
    private const RETRY_SECONDS = 3600;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        // Kept here rather than read back from the settings: a re-arm that
        // depends on what just failed would lose the chain.
        $done = false;
        RecurringRun::run(
            $context,
            'finance',
            self::TASK_KEY,
            function () use ($context, &$done): void {
                $this->removeAll($context);
                try {
                    $context->settings->setInternal(self::DONE_SETTING, date('Y-m-d H:i:s'), 'finance');
                    $done = true;
                } catch (SettingException) {
                    // The manifest's settings not synchronised yet: again in
                    // an hour, with nothing left to delete.
                }
            },
            static function () use ($context, &$done): void {
                /** @var bool $done */
                if (!$done) {
                    SchedulerService::forPdo($context->connection->getPdo())
                        ->rearmAfter('finance', self::TASK_KEY, self::REFERENCE, self::RETRY_SECONDS);
                }
            }
        );
    }

    private function removeAll(TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $transactions = new TransactionRepository($pdo, $context->encryption);
        $receivables = new ExpectedReceivableRepository($pdo, $context->encryption);

        foreach ($transactions->accountIdsWithFallbackKeys() as $accountId) {
            $receivables->withAccountReceivablesLocked(
                $accountId,
                static function () use ($context, $transactions, $accountId): void {
                    $ids = $transactions->lockFallbackKeyIds($accountId);
                    array_walk($ids, $transactions->delete(...));

                    // Emptied by hand since the accounts were listed.
                    $deleted = count($ids);
                    if ($deleted === 0) {
                        return;
                    }

                    // Before the commit, unlike a gesture's line: nothing
                    // would say afterwards how many there were, so a line
                    // that cannot be written keeps the movements for the
                    // next run.
                    $context->journal->log(
                        'finance',
                        'fallback_key_movements_removed',
                        'info',
                        "Mouvements importés sans référence de la banque : {$deleted} supprimé(s) sur un compte. "
                        . 'Leurs reçus sont de nouveau en attente.',
                        ['account_id' => $accountId, 'movements' => $deleted],
                        null
                    );
                }
            );
        }
    }

    /**
     * Seeded from the shared scheduler bootstrap until it is done — on every
     * request, hence seed() and not rearm(), see SchedulerService::seed().
     */
    public static function bootstrap(SchedulerService $scheduler, SettingService $settings): void
    {
        if ((string) $settings->get(self::DONE_SETTING, 'finance', '') !== '') {
            return;
        }

        $scheduler->seedAfter('finance', self::TASK_KEY, self::REFERENCE, self::FIRST_RUN_SECONDS);
    }
}
