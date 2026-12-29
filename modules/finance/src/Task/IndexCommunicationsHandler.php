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
 * What the installation held before a structured communication could belong
 * to one receivable only (issue #2201), caught up once in the background:
 * the communications of the existing receivables enter the registry, and the
 * bank movements already imported enter the blind index, a few hundred at a
 * time.
 *
 * Every write since does both on the spot, so this ends — and starts again
 * by itself when an older backup is restored, whose settings do not carry
 * {@see self::DONE_SETTING}.
 *
 * **It renumbers nothing.** Two receivables that already share a
 * communication are told in the journal, by their ids, for a person to
 * settle; a third can no longer take it.
 */
class IndexCommunicationsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'index_communications';
    public const REFERENCE = 'communications';

    /** Set once a run found nothing left to read: never seeded again. */
    public const DONE_SETTING = 'finance_communications_indexed_at';

    private const FIRST_RUN_SECONDS = 60;
    private const NEXT_RUN_SECONDS = 60;
    private const RETRY_SECONDS = 3600;
    private const BATCH_SIZE = 200;
    private const MAX_RUN_SECONDS = 15.0;

    /** How many shared communications one journal line names. */
    private const MAX_NAMED = 20;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $next = self::RETRY_SECONDS;
        RecurringRun::run(
            $context,
            'finance',
            self::TASK_KEY,
            function () use ($context, &$next): void {
                if (!$this->indexSome($context)) {
                    $next = self::NEXT_RUN_SECONDS;

                    return;
                }
                // Before the marker: once it is set nothing comes back here,
                // so a line that cannot be written keeps the task alive.
                $this->reportShared($context);
                try {
                    $context->settings->setInternal(self::DONE_SETTING, date('Y-m-d H:i:s'), 'finance');
                    $next = null;
                } catch (SettingException) {
                    // The manifest's settings not synchronised yet: again in
                    // an hour, with nothing left to read.
                }
            },
            static function () use ($context, &$next): void {
                /** @var ?int $next */
                if ($next !== null) {
                    SchedulerService::forPdo($context->connection->getPdo())
                        ->rearmAfter('finance', self::TASK_KEY, self::REFERENCE, $next);
                }
            }
        );
    }

    /** @return bool whether nothing is left to read */
    private function indexSome(TaskContext $context): bool
    {
        $pdo = $context->connection->getPdo();
        $receivables = new ExpectedReceivableRepository($pdo, $context->encryption);
        $transactions = new TransactionRepository($pdo, $context->encryption);

        $receivables->registerExistingCommunications();

        $deadline = microtime(true) + self::MAX_RUN_SECONDS;
        $unreadable = 0;
        do {
            $batch = $transactions->indexNextCommunications(self::BATCH_SIZE);
            $unreadable += $batch['unreadable'];
        } while ($batch['read'] === self::BATCH_SIZE && microtime(true) < $deadline);

        if ($unreadable > 0) {
            $context->journal->log(
                'finance',
                'communications_index_unreadable',
                'warning',
                "Communications structurées : {$unreadable} mouvement(s) bancaire(s) illisible(s), non indexé(s).",
                ['movements' => $unreadable],
                null
            );
        }

        return $batch['read'] < self::BATCH_SIZE;
    }

    /**
     * Once, when the task ends: what is shared does not depend on what this
     * run had to register. Every pair is named, in as many lines as needed.
     */
    private function reportShared(TaskContext $context): void
    {
        $shared = (new ExpectedReceivableRepository($context->connection->getPdo(), $context->encryption))
            ->findSharedCommunications();
        foreach (array_chunk($shared, self::MAX_NAMED) as $named) {
            $this->logShared($context, count($shared), $named);
        }
    }

    /** @param list<list<int>> $named */
    private function logShared(TaskContext $context, int $total, array $named): void
    {
        $context->journal->log(
            'finance',
            'communications_shared',
            'warning',
            'Communications structurées en double : ' . $total . ' communication(s) portée(s) par plusieurs '
            . 'demandes de paiement créées autrefois. Rien n\'a été modifié : vérifiez leurs paiements dans '
            . 'Finances › Rapprochement.',
            ['shared' => $total, 'receivable_ids' => $named],
            null
        );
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
