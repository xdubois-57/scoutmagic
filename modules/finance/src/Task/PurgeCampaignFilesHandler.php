<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Task;

use Core\Config\ScoutYearService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\File\StoredFileNotRemovedException;
use Core\Import\ImportJournalRepository;
use Core\Import\ImportRetentionService;
use Core\Import\RosterSnapshotRepository;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;

/**
 * Forgets a campaign's source spreadsheet once its scout year has fallen
 * out of the retention window.
 *
 * **The window is the Desk import's own**, read from
 * Core\Import\ImportRetentionService — the same setting
 * (`import_retention_scout_years`, two seasons by default), the same
 * arithmetic, the same class. A second retention period to maintain is a
 * second retention period to get wrong, and the two files are the same
 * kind of thing: a roster of members a chief downloaded, kept only so
 * that somebody can later ask where a number came from.
 *
 * **What goes and what stays.** The file goes, and so does the copy of
 * its columns in finance_campaign_rows.merge_data. Audiences already
 * copied into mass_mail are correspondence and follow that module's own
 * retention policy, including its protection of active drafts. The
 * campaign, its rows, its amounts and its receivables stay: those are the
 * unit's financial history, they were never temporary, and once the file
 * is gone they name nobody but by an internal identifier.
 *
 * Runs daily and reschedules itself whether the run succeeded or threw,
 * through RecurringRun: Core\Scheduler has no first-class recurring task,
 * so a run that fails must still put the next one on the clock or the
 * purge stops for good on its first bad day — and the re-arm, which shares
 * the run's connection, must not replace the run's own error with its own,
 * which a re-arm in a bare `finally` does.
 */
class PurgeCampaignFilesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_campaign_files';
    public const REFERENCE = 'daily';
    public const INTERVAL_SECONDS = 86400;

    /**
     * Seed the chain — from the shared scheduler bootstrap, so on every
     * request and every cron pass. An RGPD promise cannot hang off a
     * superadmin opening « Configuration > Finances », which is where it
     * used to be armed (issue #1445). seed() and not rearm(), see
     * SchedulerService::seed().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('finance', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        RecurringRun::run(
            $context,
            'finance',
            self::TASK_KEY,
            fn() => $this->purge($context, $pdo),
            static function () use ($pdo): void {
                (new SchedulerService(new SchedulerRepository($pdo)))
                    ->rearmAfter('finance', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }

    private function purge(TaskContext $context, \PDO $pdo): void
    {
        $retention = new ImportRetentionService(
            $pdo,
            new ImportJournalRepository($pdo),
            new RosterSnapshotRepository($pdo),
            new FileRepository($pdo),
            new ScoutYearService($pdo),
            $context->settings,
            $context->journal,
            $context->storagePath
        );

        $expiredYears = $retention->yearsBeyondRetention();
        if ($expiredYears === []) {
            return;
        }

        $campaigns = new CampaignRepository($pdo);
        $rows = new CampaignRowRepository($pdo, $context->encryption);
        $storage = new EncryptedFileStorageService(
            new FileRepository($pdo),
            $context->encryption,
            $context->storagePath
        );

        $forgotten = 0;
        $kept = 0;
        foreach ($expiredYears as $scoutYearId) {
            foreach ($campaigns->findByScoutYear($scoutYearId) as $campaign) {
                if ($campaign->sourceFileId === null && $campaign->mergeColumns === []) {
                    continue; // already forgotten on an earlier run
                }

                if ($campaign->sourceFileId !== null) {
                    try {
                        $storage->delete($campaign->sourceFileId);
                    } catch (StoredFileNotRemovedException) {
                        // The bytes are still there: nothing about this
                        // campaign is forgotten, so the next run comes back
                        // to it (issue #1705) and the others go on.
                        $kept++;
                        continue;
                    }
                }
                $rows->forgetMergeDataForCampaign($campaign->id);
                $campaigns->forgetSourceFile($campaign->id);
                $forgotten++;
            }
        }

        if ($kept > 0) {
            $context->journal->log(
                'finance',
                'campaign_files_purge_kept',
                'warning',
                $kept . ' fichier(s) source de campagne n\'ont pas pu être supprimés du disque : '
                    . 'ils seront repris à la prochaine exécution.',
                ['campaign_count' => $kept]
            );
        }

        if ($forgotten > 0) {
            $context->journal->log(
                'finance',
                'campaign_files_purged',
                'info',
                'Fichiers sources de campagnes supprimés au terme de leur durée de conservation',
                ['campaign_count' => $forgotten, 'scout_year_count' => count($expiredYears)]
            );
        }
    }
}
