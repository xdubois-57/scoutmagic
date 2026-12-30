<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert\Task;

use Core\Alert\Check\BackupAgeCheck;
use Core\Alert\Check\BackupIntegrityCheck;
use Core\Alert\Check\DevelopmentModeCheck;
use Core\Alert\Check\DiskUsageCheck;
use Core\Alert\Check\AuthenticationLaneCheck;
use Core\Alert\Check\DeferredMailBacklogCheck;
use Core\Alert\Check\UnsentMailCheck;
use Core\Alert\Check\MailDnsRecordsCheck;
use Core\Alert\Check\MailDeliveryCheck;
use Core\Alert\Check\PortableBackupLingerCheck;
use Core\Alert\Check\RemoteBackupAgeCheck;
use Core\Alert\Check\RemotePassphraseNotedCheck;
use Core\Alert\Check\RemoteQuotaCheck;
use Core\Alert\Check\WebServerRulesCheck;
use Core\Alert\Check\WebServerSelfCheckCheck;
use Core\Alert\OperationalCheck;
use Core\Alert\WebServerRulesProbe;
use Core\Maintenance\Remote\RemoteBackupDestination;
use Core\Maintenance\Remote\RemotePassphrase;
use Core\Storage\Location\Backend\QuotaReportingBackend;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocationRepository;
use Core\Alert\OperationalAlertRepository;
use Core\Alert\OperationalAlertService;
use Core\Journal\JournalRepository;
use Core\Maintenance\BackupRepository;
use Core\Mail\DkimManager;
use Core\Mail\DnsVerifier;
use Core\Mail\Transport\DeferredMailRepository;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\SendCounterRepository;
use Core\Security\SecretManager;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\DiskBudget;

/**
 * The daily operational pass: disk, backup age, backup integrity, e-mail
 * delivery, and whether development mode has been left on.
 *
 * Self-reschedules at the end of every run rather than being a first-class
 * recurring task, because `Core\Scheduler` has no such concept — the same
 * shape as `Task\AutoBackupHandler` and
 * `Core\Notification\Task\PurgeNotificationsHandler`.
 *
 * **Two checks are deliberately absent from this list**, and both for the
 * same kind of reason. `CronSilenceCheck` cannot live here: if the cron
 * has stopped, this task never runs, and an alert about the cron that
 * lives inside the cron never fires. `HttpsCheck` cannot either: a scheme
 * belongs to a request, and this runs on the CLI where there is none. Both
 * are evaluated on an ordinary web request instead, in `public/index.php`.
 *
 * Daily, not hourly. Every one of these is a slow-moving fact — a disk
 * fills over weeks, a backup ages by a day per day — and the notification
 * only ever goes out on a transition, so a faster pass would buy nothing
 * and would walk `storage/` twenty-four times as often.
 */
class RunOperationalChecksHandler implements TaskHandlerInterface
{
    public const REFERENCE = 'daily';

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        $service = new OperationalAlertService(
            new OperationalAlertRepository($pdo),
            $context->notifications,
            $context->journal
        );

        $service->run([
            new DiskUsageCheck(new DiskBudget($context->storagePath, $context->settings)),
            new BackupAgeCheck(new BackupRepository($pdo)),
            // Counts what Core\Maintenance\Task\VerifyBackupIntegrityHandler
            // wrote; it re-reads nothing itself, which is what keeps this
            // pass as cheap as its own docblock claims.
            new BackupIntegrityCheck(new BackupRepository($pdo)),
            // Fires on a backup that SUCCEEDED and was never taken away:
            // the archive holds the master key, so a copy left in
            // storage/ is the site's encryption sitting next to what it
            // protects (Core\Alert\Check\PortableBackupLingerCheck).
            new PortableBackupLingerCheck(new BackupRepository($pdo), null, $context->storagePath),
            // « Could we get the site back if the hosting account itself
            // were gone » — a different question from BackupAgeCheck's,
            // and one a site backing up perfectly to its own disk fails
            // completely (Core\Alert\Check\RemoteBackupAgeCheck).
            new RemoteBackupAgeCheck($this->remoteDestination($context), $context->settings),
            // « Et pourra-t-on les ouvrir » — the third question the
            // off-site backup raises, and the only one whose answer is
            // fixed for ever on the day the server disappears
            // (Core\Alert\Check\RemotePassphraseNotedCheck).
            new RemotePassphraseNotedCheck(
                $this->remoteDestination($context),
                new RemotePassphrase($context->settings, $this->secrets($context))
            ),
            $this->remoteQuotaCheck($context),
            new MailDeliveryCheck(new JournalRepository($pdo)),
            // The two the outbound chantier adds (D9, ARCHITECTURE.md
            // §8.106). Both are built here rather than inside the check,
            // the same reason RemoteQuotaCheck's backend is: a check has to
            // stay something a test can hand a double to.
            new AuthenticationLaneCheck(
                new LaneChainRepository($pdo),
                new MailProviderDirectory(
                    new MailProviderRepository($pdo),
                    new ProviderConnections($this->mailSecrets($context)),
                    $context->settings
                ),
                new SendCounterRepository($pdo)
            ),
            new DeferredMailBacklogCheck(new DeferredMailRepository($pdo, $context->encryption)),
            // What the queue gave up on without anybody seeing it (#2188).
            new UnsentMailCheck(new DeferredMailRepository($pdo, $context->encryption)),
            // The DNS records outgoing mail depends on (#718 § C point 15):
            // the second network read of this pass, and the reason the
            // check probes the resolver before believing an empty answer.
            new MailDnsRecordsCheck(
                $context->settings,
                new DnsVerifier(),
                new DkimManager($context->storagePath . '/keys'),
                new LaneChainRepository($pdo),
                new MailProviderDirectory(
                    new MailProviderRepository($pdo),
                    new ProviderConnections($this->mailSecrets($context)),
                    $context->settings
                ),
                // Unlike the lane check, an unreadable secrets file must not
                // read as « no relay »: SPF would then have nothing to look
                // for, and the reading would re-arm the alert and overwrite
                // the stored one with a verdict nobody took.
                relayHostsReadable: $this->secretsAreReadable($context)
            ),
            new DevelopmentModeCheck($context->settings),
            // The installer's acceptance gate, asked again every day at the
            // site's own address (issue #2104): the third network read of
            // this pass, shared by its two checks.
            ...$this->webServerChecks($context),
        ]);

        $this->scheduleNext($context);
    }

    /**
     * The two checks of the web server's rules, reading one probe.
     *
     * @return list<OperationalCheck>
     */
    protected function webServerChecks(TaskContext $context): array
    {
        $probe = new WebServerRulesProbe($context->settings, dirname(rtrim($context->storagePath, '/')));

        return [new WebServerRulesCheck($probe), new WebServerSelfCheckCheck($probe)];
    }

    /**
     * Which location the off-site backup sends to, for the two checks
     * that measure it.
     *
     * Built here rather than inside a check so that the check itself
     * stays a thing a test can hand a double to, and so the ONE network
     * call this daily pass makes is visible at the place the pass is
     * assembled.
     */
    private function remoteDestination(TaskContext $context): RemoteBackupDestination
    {
        $repository = new StorageLocationRepository($context->connection->getPdo(), $context->encryption);

        return new RemoteBackupDestination(
            $context->settings,
            $repository,
            new StorageBackendFactory($repository, $context->storagePath)
        );
    }

    /**
     * The free-space check, told which of three situations this site is
     * in.
     *
     * **A backend, « nothing to measure », and « I could not measure »
     * are three answers, and only the last two look alike.** A null
     * backend re-arms the alert, which is « all clear » — the right
     * answer for a site with no destination chosen, and for one whose
     * destination simply cannot say (a bucket, a folder on this server's
     * own disk). The capability decides that, so a backend that gains or
     * loses the aptitude changes one declaration and this follows.
     *
     * A destination that is chosen and cannot be BUILT is neither. « All
     * clear » there would drop a standing alert about an account nobody
     * measured, on the very site whose destination has just broken, so it
     * is handed back as unreadable and the check calls it inconclusive.
     */
    private function remoteQuotaCheck(TaskContext $context): RemoteQuotaCheck
    {
        try {
            $backend = $this->remoteDestination($context)->backend();
        } catch (\Throwable) {
            // **Not null.** A destination that is chosen and cannot be
            // built is the one case where « nothing to measure » would be
            // a lie: null re-arms, and re-arming drops a standing alert
            // about an account that may well be full — on the site whose
            // destination has just stopped working, which is where the
            // alert is worth most. The failure itself is not reported
            // here; the send that fails says it once, in the operator's
            // own terms.
            return RemoteQuotaCheck::unreadable();
        }

        return new RemoteQuotaCheck($backend instanceof QuotaReportingBackend ? $backend : null);
    }

    /**
     * The connection values the relays live in, or none.
     *
     * Read defensively because this pass must survive an installation
     * that has no `secrets.enc` yet — a fresh checkout, or a restore in
     * progress. Without secrets every relay resolves to an empty host and
     * so counts as unusable, which is the honest reading: nothing can be
     * reached through a relay whose address nobody can read.
     *
     * @return array<string, mixed>
     */
    private function mailSecrets(TaskContext $context): array
    {
        try {
            return $this->secrets($context)->readSecrets();
        } catch (\Throwable) {
            return [];
        }
    }

    private function secretsAreReadable(TaskContext $context): bool
    {
        try {
            $this->secrets($context)->readSecrets();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function secrets(TaskContext $context): SecretManager
    {
        return new SecretManager(
            $context->storagePath . '/keys/master.key',
            $context->storagePath . '/config/secrets.enc'
        );
    }

    /**
     * Tomorrow, at a jittered hour.
     *
     * The jitter is the same reasoning as `Task\CheckStableUpdateHandler`'s:
     * without it every installation on earth would run its pass at the same
     * second. Here nothing outbound depends on it, so the spread is a
     * courtesy to shared hosting rather than to an API — but the cost is a
     * single `random_int()` and the habit is worth keeping.
     *
     * Re-checks for an already-pending occurrence before scheduling, so a
     * run that overlaps one never leaves two due at once — the same guard
     * every self-rescheduling handler here carries.
     */
    private function scheduleNext(TaskContext $context): void
    {
        $schedulerService = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));

        $existing = $schedulerService->find('core', 'operational_checks', self::REFERENCE);
        if ($existing !== null && $existing['status'] === 'pending' && strtotime($existing['run_at']) > time()) {
            return;
        }

        $next = (new \DateTimeImmutable('tomorrow 04:00'))->modify('+' . random_int(0, 3600) . ' seconds');
        $schedulerService->rearm('core', 'operational_checks', self::REFERENCE, $next);
    }
}
