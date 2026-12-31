<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

/**
 * The single declaration of every **core** scheduled task handler.
 *
 * Module handlers come from each `module.json`'s `scheduled_tasks`; core
 * handlers had no equivalent and were instead hand-registered, separately,
 * in `public/index.php` and `public/cron.php`. That duplication has already
 * caused a real production failure (ARCHITECTURE.md §8.17: `create_backup`
 * was missing from `cron.php`, so every background backup under a real
 * crontab failed with "No handler registered" and nothing said so). Both
 * entry points now iterate this list instead, so a new core task can only
 * ever be added in one place.
 *
 * It doubles as the authoritative enumeration for the support package's
 * `scheduled-tasks.xlsx` (ARCHITECTURE.md §8.48), which has to list every
 * *declared* handler — including ones that have never produced a row in
 * `scheduled_actions`.
 */
final class CoreTaskHandlers
{
    /**
     * @return array<string, class-string<TaskHandlerInterface>> task key => handler class
     */
    public static function all(): array
    {
        return [
            'create_backup' => \Core\Maintenance\Task\CreateBackupHandler::class,
            'install_update' => \Core\Maintenance\Task\InstallUpdateHandler::class,
            'reset_settings' => \Core\Maintenance\Task\ResetSettingsHandler::class,
            'full_reset' => \Core\Maintenance\Task\FullResetHandler::class,
            'restore_backup' => \Core\Maintenance\Task\RestoreBackupHandler::class,
            'auto_backup' => \Core\Maintenance\Task\AutoBackupHandler::class,
            'backup_integrity' => \Core\Maintenance\Task\VerifyBackupIntegrityHandler::class,
            \Core\Maintenance\Task\SendRemoteBackupHandler::TASK_KEY =>
                \Core\Maintenance\Task\SendRemoteBackupHandler::class,
            \Core\Maintenance\Task\FetchRemoteBackupHandler::TASK_KEY =>
                \Core\Maintenance\Task\FetchRemoteBackupHandler::class,
            \Core\Maintenance\Task\FetchRemoteBackupHandler::DISCARD_TASK_KEY =>
                \Core\Maintenance\Task\FetchRemoteBackupHandler::class,
            \Core\Storage\Location\Protection\Task\RunStorageProtectionsHandler::TASK_KEY =>
                \Core\Storage\Location\Protection\Task\RunStorageProtectionsHandler::class,
            \Core\Storage\Location\Protection\Task\RepatriateFromCopyHandler::TASK_KEY =>
                \Core\Storage\Location\Protection\Task\RepatriateFromCopyHandler::class,
            'check_stable_update' => \Core\Maintenance\Task\CheckStableUpdateHandler::class,
            'operational_checks' => \Core\Alert\Task\RunOperationalChecksHandler::class,
            // The weekly host security check (#1358): versions and advisories
            // of PHP, the database server, OpenSSL and cURL.
            \Core\Maintenance\Task\CheckHostSecurityHandler::TASK_KEY =>
                \Core\Maintenance\Task\CheckHostSecurityHandler::class,
            'compress_section_document' => \Core\Member\Task\CompressSectionDocumentHandler::class,
            'send_notifications' => \Core\Notification\Task\SendNotificationsHandler::class,
            // The security e-mail to each account a role unticked gave the
            // sign-in link back to (issue #2261, decision D9).
            \Core\Security\StrongAuthRequirementService::TASK_NOTIFY_LIFTED =>
                \Core\Security\Task\NotifyStrongAuthLiftedHandler::class,
            'send_notification_emails' => \Core\Notification\Task\SendNotificationEmailsHandler::class,
            'purge_notifications' => \Core\Notification\Task\PurgeNotificationsHandler::class,
            \Core\Notification\Task\PruneShutOutPushDevicesHandler::TASK_KEY =>
                \Core\Notification\Task\PruneShutOutPushDevicesHandler::class,
            'purge_human_check_rate_limits' => \Core\Security\HumanCheck\Task\PurgeHumanCheckRateLimitsHandler::class,
            // The application firewall's lapsed rows (#2108).
            \Core\Security\Firewall\Task\PurgeFirewallHandler::TASK_KEY =>
                \Core\Security\Firewall\Task\PurgeFirewallHandler::class,
            \Core\Security\Firewall\Task\DownloadBlocklistHandler::TASK_KEY =>
                \Core\Security\Firewall\Task\DownloadBlocklistHandler::class,
            'purge_expired_magic_links' => \Core\Security\Task\PurgeExpiredMagicLinksHandler::class,
            \Core\Security\Task\PurgeExpiredPasswordResetTokensHandler::TASK_KEY =>
                \Core\Security\Task\PurgeExpiredPasswordResetTokensHandler::class,
            // The credentials of an address no member carries any more
            // (issue #2043).
            \Core\Security\Task\RetireDetachedCredentialsHandler::TASK_KEY =>
                \Core\Security\Task\RetireDetachedCredentialsHandler::class,
            // The session directory, which PHP's own collector often never
            // empties (issue #1537).
            \Core\Security\Task\PurgeSessionFilesHandler::TASK_KEY =>
                \Core\Security\Task\PurgeSessionFilesHandler::class,
            // The RGPD retention purge (chantier #1672, IT-04): former
            // members and unused accounts past the configured duration.
            \Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY =>
                \Core\Privacy\Task\PurgeFormerMembersHandler::class,
            \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::TASK_KEY =>
                \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::class,
            // The copy of a person's data that answers a request (IT-11):
            // its encrypted archive, and the purge of the expired ones.
            \Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler::TASK_KEY =>
                \Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler::class,
            \Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler::TASK_KEY =>
                \Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler::class,
            \Core\File\Task\BackfillFilePublicIdsHandler::TASK_KEY =>
                \Core\File\Task\BackfillFilePublicIdsHandler::class,
            \Core\Help\Assistant\Task\PurgeHelpAssistantHandler::TASK_KEY =>
                \Core\Help\Assistant\Task\PurgeHelpAssistantHandler::class,
            // What the carpool map's address lookup keeps (#642).
            \Core\Geo\Task\PurgeGeocodingHandler::TASK_KEY => \Core\Geo\Task\PurgeGeocodingHandler::class,
            \Core\Statistics\Task\SendStatisticsHandler::TASK_KEY => \Core\Statistics\Task\SendStatisticsHandler::class,
            \Core\Support\Task\GenerateSupportPackageHandler::TASK_KEY =>
                \Core\Support\Task\GenerateSupportPackageHandler::class,
            // Waits for a package to exist, then joins it to the ticket
            // that asked for it (« l'archive est toujours transmise »).
            \Core\Support\Task\SendTicketArchiveHandler::TASK_KEY => \Core\Support\Task\SendTicketArchiveHandler::class,
            \Core\Support\Task\PurgeSupportPackagesHandler::TASK_KEY =>
                \Core\Support\Task\PurgeSupportPackagesHandler::class,
            \Core\Import\Task\PurgeImportsHandler::TASK_KEY => \Core\Import\Task\PurgeImportsHandler::class,
            // The data migration module's deposits, purged whether or not
            // that module is still enabled (#1259).
            \Core\File\Task\PurgeDataMigrationDepositsHandler::TASK_KEY =>
                \Core\File\Task\PurgeDataMigrationDepositsHandler::class,
            \Core\Mail\Task\PurgeSentEmailClaimsHandler::TASK_KEY =>
                \Core\Mail\Task\PurgeSentEmailClaimsHandler::class,
            \Core\Creation\Task\PurgeCreationClaimsHandler::TASK_KEY =>
                \Core\Creation\Task\PurgeCreationClaimsHandler::class,
            // The documents the installed application put aside (#502).
            \Core\File\Held\Task\PurgeHeldDocumentsHandler::TASK_KEY =>
                \Core\File\Held\Task\PurgeHeldDocumentsHandler::class,
            \Core\Mail\Transport\Task\PurgeSendCountersHandler::TASK_KEY =>
                \Core\Mail\Transport\Task\PurgeSendCountersHandler::class,
            \Core\Mail\Transport\Task\DrainDeferredMailHandler::TASK_KEY =>
                \Core\Mail\Transport\Task\DrainDeferredMailHandler::class,
            // The DMARC reports (roadmap IT-06). Core rather than a
            // module's, like the tables it purges: a site that turns
            // `inbound_mail` off stops RECEIVING reports and still has
            // the ones it already has to clear.
            \Core\Mail\Feedback\Dmarc\Task\PurgeDmarcReportsHandler::TASK_KEY =>
                \Core\Mail\Feedback\Dmarc\Task\PurgeDmarcReportsHandler::class,
            // The public names of the servers those reports list, read from
            // the DNS off the page that shows them (issue #2016).
            \Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler::TASK_KEY =>
                \Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler::class,
            // The seed copies (roadmap IT-07). Core like the two above and
            // for the same reason: the tables are core, and a site that
            // turns `inbound_mail` off stops MEASURING while still having
            // the results it already has to sweep and clear.
            \Core\Mail\Feedback\Seed\Task\PurgeSeedCopiesHandler::TASK_KEY =>
                \Core\Mail\Feedback\Seed\Task\PurgeSeedCopiesHandler::class,
            // Which provider really hosts a recipient domain, read from its
            // MX records OFF the send path (issue #422), and the retention
            // of what it found.
            \Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler::TASK_KEY =>
                \Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler::class,
        ];
    }

    /**
     * Register every core handler on a runner. Called identically from
     * `public/index.php` and `public/cron.php`.
     */
    public static function registerAll(SchedulerRunner $runner): void
    {
        foreach (self::all() as $taskKey => $handlerClass) {
            $runner->registerHandler('core', $taskKey, new $handlerClass());
        }
    }
}
