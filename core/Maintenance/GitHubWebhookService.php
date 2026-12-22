<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Config\AppClock;
use Core\Config\SettingService;
use Core\Database\AdvisoryLock;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerService;

/**
 * Handles the two GitHub webhook events (Core\Http\Controller\
 * WebhookController::github()) that replace the old daily-polling
 * Task\CheckUpdateHandler: a published release (stable update path,
 * schedules Task\InstallUpdateHandler at the admin's configured weekly
 * slot, gated by the allowed version-bump level) and a push (development
 * mode only — installs immediately from the CI-built artifact attached to
 * the rolling `dev-latest` prerelease, ignoring both the level gate and the
 * weekly slot).
 *
 * Signature verification (verifySignature()) is a separate, pure method
 * with no dependencies, deliberately kept out of both event handlers —
 * Http\Controller\WebhookController checks it once, before either handler
 * ever runs.
 */
class GitHubWebhookService
{
    /** @var array<string, array<int, string>> allowed version-bump types per configured level */
    private const LEVEL_ALLOWS = [
        'patch' => ['patch'],
        'minor' => ['patch', 'minor'],
        'major' => ['patch', 'minor', 'major'],
    ];

    /** @var array<string, int> ISO-8601 day-of-week number (1=Monday) */
    private const DAY_ISO = [
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
        'friday' => 5, 'saturday' => 6, 'sunday' => 7,
    ];

    // Public: MaintenanceController::saveAutoUpdatePreferences() must be
    // able to find/reconcile the exact pending install this service
    // scheduled when the admin changes the preferences that produced it.
    public const SCHEDULED_INSTALL_REFERENCE = 'scheduled_install';
    private const PUSH_INSTALL_REFERENCE = 'push_install';

    /**
     * The rolling PRERELEASE .github/workflows/dev-build.yml publishes the
     * development channel's artifact under, and the asset name it uses
     * ("scoutmagic-dev-{7-char sha}.zip"). A prerelease is invisible to
     * `GET /releases/latest`, which is the stable channel's only source —
     * that is what keeps the two channels from ever seeing each other's
     * builds, and it is a property of the workflow, restated here so the
     * two halves of the contract are readable together.
     */
    // 'dev-latest', not the original 'dev-build': that name was used by a
    // release published while this repository had GitHub's release
    // immutability enabled, and a tag name once used by an immutable
    // release is reserved FOREVER — republishing under it answers
    // "tag_name was used by an immutable release" even after the release
    // is deleted and the setting disabled (measured, three attempts).
    // If this tag ever has to change again, the deployed sites' copies of
    // this constant still point at the old one: plan the bridge first.
    public const DEV_BUILD_TAG = 'dev-latest';

    /**
     * How long Task\InstallUpdateHandler may keep waiting for that
     * artifact to appear before giving up (seconds). The webhook fires the
     * instant the push lands, so the install is scheduled immediately,
     * finds nothing, and reschedules itself until either the asset shows up
     * or this deadline passes.
     *
     * **The wait is dominated by GitHub's runner queue, not by the build**
     * (issue #683). Ten minutes here was set against « CI needs 1-3 minutes
     * to resolve dependencies, zip the tree and upload the asset », which
     * is still true of the build itself and says nothing about how long a
     * job waits to start. Two measured pushes on the dev channel:
     *
     * - `dev-ac883d4`, pushed 20:39:09 UTC — job started 20:57:17, 18 min
     *   of queue, then a 30 s build;
     * - `dev-f6104c8`, pushed 22:50 UTC — job started 23:10:18, 20 min of
     *   queue, then a 40 s build.
     *
     * Both archives were published, 8 to 10 minutes AFTER the site had
     * already given up and written « Échouée » against a build that never
     * failed. That evening the repository queued 8 full CI runs on `main`,
     * 5 PR runs, 5 Claude reviews, 16 triage passes and 8 archive builds:
     * the queue is a property of how busy the repository is, so it will
     * happen again.
     *
     * 45 minutes is twice the worst queue measured. The cost of raising it
     * is only that a build which genuinely fails is reported later; the
     * cost of leaving it at ten was a false accusation on a healthy build,
     * and a site left on its previous version until the next push.
     */
    public const ARTIFACT_WAIT_SECONDS = 2700;

    // Wall-clock timezone the admin's auto_update_day/auto_update_time are
    // expressed in: the application clock, named explicitly rather than
    // taken from date_default_timezone_get(), so a CLI pass launched with a
    // different ambient zone cannot silently move the slot by hours. An
    // admin typing "03:00" means 3 o'clock at night locally, not 04:00.
    //
    // nextOccurrence() below converts into this zone and back out into
    // $now's — now that the two are normally the same zone that round trip
    // is an identity rather than a shift, which is exactly what it must be:
    // it corrects a mismatch when there is one and does nothing when there
    // isn't. It must never become a second, unconditional correction.
    public const SCHEDULE_TIMEZONE = AppClock::TIMEZONE;

    /**
     * The deliveries isRepeatedDelivery() remembers (issue #1873): far more
     * than GitHub ever retries, and a replay of anything older resolves to
     * the head already installed or queued.
     */
    public const RECENT_DELIVERIES_KEY = 'github_webhook_recent_deliveries';
    private const RECENT_DELIVERIES_KEPT = 50;
    /**
     * How long a delivery reserved but not confirmed still counts as being
     * handled (#1878): longer than any request, so a retry racing the first
     * attempt is still answered as a repeat, short enough that a delivery
     * whose clean-up failed is acted on when GitHub sends it again.
     */
    public const DELIVERY_RESERVATION_SECONDS = 120;
    private const DELIVERY_LOCK_NAME = 'scoutmagic_webhook_delivery';

    /** Built on first use from collaborators the constructor already holds. */
    private ?UpdateRequestGuard $updateRequestGuard = null;

    public function __construct(
        private SettingService $settings,
        private SchedulerService $schedulerService,
        private UpdateHistoryRepository $updateHistoryRepository,
        private JournalService $journalService,
        private string $basePath,
        private ?GitHubReleaseClientInterface $releaseClient = null
    ) {
    }

    /**
     * Whether the signed delivery $deliveryId (GitHub's `X-GitHub-Delivery`
     * header) was already handled — and, when it was not, RESERVES it
     * (issues #1873, #1878).
     *
     * Answering the same delivery twice is never right — GitHub's own
     * automatic retries and its « Redeliver » button both resend an event
     * already acted on, under the same identifier.
     *
     * The record is made in two steps. The identifier is reserved here, before
     * the event is acted on, and confirmed by confirmDelivery() once it was;
     * forgetDelivery() takes the reservation back when acting failed. A
     * reservation nobody confirmed or took back — the request died, or the
     * clean-up itself failed because the database was still down — counts as a
     * repeat for DELIVERY_RESERVATION_SECONDS only: past that, the delivery is
     * acted on again, instead of being answered `duplicate_delivery` for ever
     * and leaving the site behind its branch (#1878). A confirmed delivery
     * stays a repeat for as long as it is remembered.
     *
     * **This is not the replay defence, and must not be mistaken for one.**
     * The signature covers the body only: the header is not signed, so
     * whoever replays a captured body can send it under a fresh identifier
     * and pass here. What makes a replay harmless is that the push path
     * installs the branch's head as GitHub reports it, not the payload's
     * commit, and the release path compares versions with the one
     * installed: an old push, or a release not newer than the installed one,
     * is answered with « nothing to do ». A release still newer than the
     * installed one is queued again, even over a newer one already queued
     * (issue #1897).
     *
     * Fails open: no identifier (an older GitHub Enterprise, a manual test),
     * a lock not had within two seconds or an unregistered setting all
     * answer « not a repeat », and the event is handled as before.
     */
    public function isRepeatedDelivery(string $deliveryId): bool
    {
        $deliveryId = strtolower(trim($deliveryId));
        if ($deliveryId === '' || preg_match('/^[0-9a-f-]{1,64}$/', $deliveryId) !== 1) {
            return false;
        }

        $pdo = $this->updateHistoryRepository->connection();
        if (!AdvisoryLock::acquire($pdo, self::DELIVERY_LOCK_NAME, 2)) {
            return false;
        }

        try {
            $now = time();
            $kept = [];
            foreach ($this->readDeliveries() as $entry) {
                if ($entry['id'] !== $deliveryId) {
                    $kept[] = $entry;
                    continue;
                }
                if ($entry['at'] === null || $now - $entry['at'] < self::DELIVERY_RESERVATION_SECONDS) {
                    return true;
                }
                // An expired reservation: nobody confirmed this delivery.
            }

            $kept[] = ['id' => $deliveryId, 'at' => $now];
            try {
                $this->writeDeliveries(array_slice($kept, -self::RECENT_DELIVERIES_KEPT));
            } catch (\Throwable) {
                // An install predating the setting: handled, just not remembered.
            }

            return false;
        } finally {
            AdvisoryLock::release($pdo, self::DELIVERY_LOCK_NAME);
        }
    }

    /**
     * Confirms a delivery isRepeatedDelivery() reserved: the event was acted
     * on, so from now on it is a repeat for good (#1878). Best effort — when
     * this fails the reservation simply lapses, and a redelivery after that
     * is acted on once more: a push resolves to the head already installed or
     * queued, a release is queued again (ARCHITECTURE.md, « The branch's head »).
     */
    public function confirmDelivery(string $deliveryId): void
    {
        $deliveryId = strtolower(trim($deliveryId));
        if ($deliveryId === '') {
            return;
        }

        $this->underDeliveryLock(function () use ($deliveryId): void {
            $entries = $this->readDeliveries();
            foreach ($entries as $index => $entry) {
                if ($entry['id'] === $deliveryId && $entry['at'] !== null) {
                    $entries[$index]['at'] = null;
                    $this->writeDeliveries($entries);

                    return;
                }
            }
        });
    }

    /**
     * Takes back a delivery isRepeatedDelivery() just reserved, when acting
     * on it failed (#1877 review): the request then answers 500, GitHub
     * retries it, and that retry must be acted on rather than refused as a
     * repeat. Best effort, like the recording itself — and when it fails, the
     * reservation lapses by itself after DELIVERY_RESERVATION_SECONDS (#1878).
     */
    public function forgetDelivery(string $deliveryId): void
    {
        $deliveryId = strtolower(trim($deliveryId));
        if ($deliveryId === '') {
            return;
        }

        $this->underDeliveryLock(function () use ($deliveryId): void {
            $entries = $this->readDeliveries();
            $kept = array_values(array_filter(
                $entries,
                static fn(array $entry): bool => $entry['id'] !== $deliveryId
            ));
            if (count($kept) !== count($entries)) {
                $this->writeDeliveries($kept);
            }
        });
    }

    /**
     * Runs $work under the deliveries lock, swallowing everything: the
     * failure being reported matters more than this clean-up.
     */
    private function underDeliveryLock(callable $work): void
    {
        $pdo = $this->updateHistoryRepository->connection();
        try {
            if (!AdvisoryLock::acquire($pdo, self::DELIVERY_LOCK_NAME, 2)) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        try {
            $work();
        } catch (\Throwable) {
            // See above.
        } finally {
            AdvisoryLock::release($pdo, self::DELIVERY_LOCK_NAME);
        }
    }

    /**
     * The remembered deliveries, oldest first: `at` is null for a confirmed
     * one, the reservation's Unix time for one nobody confirmed yet. Read
     * again from the store each time — the settings cache was loaded when
     * this process booted, before the lock; another process may have written
     * the list since, and a stale read written back would drop its identifier
     * (#1877 review). A list written before #1878 holds plain identifiers,
     * which read as confirmed.
     *
     * @return list<array{id: string, at: ?int}>
     */
    private function readDeliveries(): array
    {
        $this->settings->clearCache();
        $stored = json_decode((string) ($this->settings->get(self::RECENT_DELIVERIES_KEY) ?: ''), true);
        $entries = [];
        foreach (is_array($stored) ? $stored : [] as $item) {
            if (is_string($item)) {
                $entries[] = ['id' => $item, 'at' => null];
            } elseif (is_array($item) && is_string($item['id'] ?? null) && is_int($item['at'] ?? null)) {
                $entries[] = ['id' => $item['id'], 'at' => $item['at']];
            }
        }

        return $entries;
    }

    /**
     * @param list<array{id: string, at: ?int}> $entries
     */
    private function writeDeliveries(array $entries): void
    {
        $stored = array_map(
            static fn(array $entry): string|array => $entry['at'] === null ? $entry['id'] : $entry,
            $entries
        );
        $this->settings->setInternal(self::RECENT_DELIVERIES_KEY, (string) json_encode($stored));
    }

    /**
     * GitHub signs the raw request body with the shared secret
     * (HMAC-SHA256, hex-encoded, prefixed "sha256=") — constant-time
     * comparison so response timing can't leak how much of the signature
     * matched.
     */
    public function verifySignature(string $rawBody, string $signatureHeader, string $secret): bool
    {
        if ($secret === '' || $signatureHeader === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: string, reason?: string}
     */
    public function handleReleaseEvent(array $payload): array
    {
        if (($payload['action'] ?? '') !== 'published') {
            return ['status' => 'ignored', 'reason' => 'action_not_published'];
        }

        $release = $payload['release'] ?? null;
        if (!is_array($release) || empty($release['tag_name'])) {
            return ['status' => 'ignored', 'reason' => 'invalid_payload'];
        }

        // The event must be for the repository this site is configured to
        // update from. Without this a signed event for any attacker-owned
        // repo would install that repo's code.
        if (!$this->isConfiguredRepository($payload)) {
            return ['status' => 'ignored', 'reason' => 'repository_mismatch'];
        }

        // What the polling path never sees, `/releases/latest` leaving both
        // out: every push to the default branch publishes the `dev-latest`
        // prerelease, and GitHub announces it here like any release (issue
        // #1919). Neither the cache nor the queue may move for it.
        if (!$this->followsDevChannel() && (!empty($release['draft']) || !empty($release['prerelease']))) {
            return ['status' => 'ignored', 'reason' => 'not_a_stable_release'];
        }

        return $this->processRelease(
            (string) $release['tag_name'],
            (string) ($release['body'] ?? ''),
            (string) ($release['html_url'] ?? ''),
            $this->resolveReleaseDownloadUrl($release),
            true
        );
    }

    /**
     * Daily fallback for the stable channel (Task\CheckStableUpdateHandler)
     * — the webhook is the primary detection mechanism, but a missed or
     * misconfigured delivery would otherwise leave patch/minor/major sites
     * unaware of a new release until an admin manually checks. Shares
     * processRelease() with handleReleaseEvent() so both paths schedule
     * installs identically; the only difference is where the release comes
     * from (a webhook payload vs. a live API call here).
     *
     * @return array{status: string, reason?: string}
     */
    public function checkForNewRelease(): array
    {
        $release = $this->releaseClient()->getLatestRelease();
        if ($release === null) {
            return ['status' => 'ignored', 'reason' => 'no_release_found'];
        }

        return $this->processRelease($release->tagName, $release->body, $release->htmlUrl, $release->downloadUrl);
    }

    /**
     * @return array{status: string, reason?: string}
     */
    private function processRelease(
        string $tagName,
        string $body,
        string $htmlUrl,
        ?string $downloadUrl,
        bool $fromDelivery = false
    ): array {
        $latestVersion = ltrim($tagName, 'vV');

        // The flag is set by hand when a release is published; the number is
        // the second word. version_compare() ranks « 3.0.0-rc1 » above every
        // 2.x, so an unflagged candidate would be installed on its own.
        if (!$this->followsDevChannel() && preg_match('/^\d+(\.\d+)*$/D', $latestVersion) !== 1) {
            return ['status' => 'ignored', 'reason' => 'not_a_stable_release'];
        }

        // A release older than the one already waiting for its slot — the
        // manual « Redeliver » of an old delivery whose id the site no longer
        // remembers — is not news: it would take the place of the newer
        // install and rewrite the version cache with the older release
        // (issue #1897). Nothing is touched, the cache included — which is why
        // the decision and the cache writes share one lock. A delivery is also
        // held to the cache itself: the install it belongs to is only queued
        // further down, and an older one passing in between must not
        // overwrite what the newer one has just written.
        $cached = $this->requestGuard()->serialized(function () use (
            $latestVersion,
            $body,
            $htmlUrl,
            $fromDelivery
        ): string {
            if ($this->queuedReleaseIsNewerThan($latestVersion)) {
                return 'not_newer_than_queued';
            }
            if ($fromDelivery && $this->cachedReleaseIsNewerThan($latestVersion)) {
                return 'not_newer_than_cached';
            }

            // Same cache Task\CheckUpdateHandler used to populate — kept in
            // sync regardless of whether this specific release ends up
            // auto-installed, so the admin always sees the true latest
            // version on the Maintenance page.
            $this->settings->setInternal('update_checked_at', (new \DateTimeImmutable())->format('Y-m-d H:i:s'));
            $this->settings->setInternal('update_latest_version', $latestVersion);
            $this->settings->setInternal('update_release_notes', $body);
            $this->settings->setInternal('update_release_html_url', $htmlUrl);

            return '';
        });
        if ($cached === null) {
            return $this->requestBusy(['version_to' => $latestVersion]);
        }
        if ($cached !== '') {
            return ['status' => 'ignored', 'reason' => $cached];
        }

        $installedVersion = VersionFile::read($this->basePath);
        $level = (string) ($this->settings->get('auto_update_level') ?: 'minor');
        if (!VersionFile::isNewerThan($latestVersion, $installedVersion, $level === 'dev')) {
            // A release we won't install needs no download URL — the version
            // cache above is still refreshed so the Maintenance page shows the
            // true latest version, but nothing about the artifact is trusted.
            $this->settings->setInternal('update_dependencies_changed', '0');
            return ['status' => 'ignored', 'reason' => 'not_newer'];
        }

        // Newer — the download URL is about to be trusted (cached for the
        // manual "Installer maintenant" button and, if allowed, scheduled for
        // an automatic install), so it must be validated first. It used to be
        // cached before any gate straight from the webhook JSON, so a signed
        // event could point the updater at an arbitrary host; it is now
        // refused outright unless it is a GitHub https URL, and not just any
        // GitHub URL: it must be inside the repository the SETTINGS name.
        // The payload's own repository.full_name proves nothing about where
        // its download link points — whoever signs the event writes both.
        if ($downloadUrl === null) {
            $this->settings->setInternal('update_download_url', '');
            return ['status' => 'ignored', 'reason' => 'no_download_url'];
        }
        if (!GitHubUrlValidator::isAllowedForRepository(
            $downloadUrl,
            (string) ($this->settings->get('update_github_owner') ?: ''),
            (string) ($this->settings->get('update_github_repo') ?: ''),
            $tagName
        )) {
            // The version cache above has already moved on to this release.
            // The address cached for the previous one must not stay behind:
            // « Installer maintenant » would pair the new version with the
            // old archive, and write the new number over older code.
            $this->settings->setInternal('update_download_url', '');
            return ['status' => 'ignored', 'reason' => 'download_url_refused'];
        }
        $this->settings->setInternal('update_download_url', $downloadUrl);

        $dependenciesChanged = $this->composerLockChanged($installedVersion, $tagName);
        $this->settings->setInternal('update_dependencies_changed', $dependenciesChanged ? '1' : '0');

        if (!(bool) ((int) ($this->settings->get('auto_update_enabled') ?: '0'))) {
            return ['status' => 'ignored', 'reason' => 'auto_update_disabled'];
        }

        if ($level === 'dev') {
            // Development mode takes over the install path entirely — a
            // stable release arriving while it's active is deliberately
            // never auto-installed (module spec).
            return ['status' => 'ignored', 'reason' => 'dev_mode_active'];
        }

        if (!self::isBumpAllowed($installedVersion, $latestVersion, $level)) {
            return ['status' => 'ignored', 'reason' => 'version_type_not_allowed'];
        }

        $day = (string) ($this->settings->get('auto_update_day') ?: 'monday');
        $time = (string) ($this->settings->get('auto_update_time') ?: '03:00');
        $runAt = self::nextOccurrence($day, $time, new \DateTimeImmutable());

        // A release already queued or running at this version — a
        // redelivered webhook, the daily stable check finding what the
        // webhook already scheduled, or an administrator's « Installer
        // maintenant » — is that attempt, not a second one (issue #1869).
        return $this->requestGuard()->serialized(function () use (
            $installedVersion,
            $latestVersion,
            $downloadUrl,
            $dependenciesChanged,
            $runAt
        ): array {
            if ($this->requestGuard()->liveAttempt($latestVersion, $downloadUrl) !== null) {
                return ['status' => 'ignored', 'reason' => 'already_scheduled'];
            }

            // Read again under the lock: a newer release may have been queued
            // between the check above and this point.
            if ($this->queuedReleaseIsNewerThan($latestVersion)) {
                return ['status' => 'ignored', 'reason' => 'not_newer_than_queued'];
            }

            $historyId = $this->updateHistoryRepository->create(
                $installedVersion,
                $latestVersion,
                $dependenciesChanged,
                null
            );

            // A later release arriving before the previous one's slot fires
            // replaces it — only the newest known release should ever be
            // pending for the weekly slot.
            $this->supersedeQueuedInstall(
                self::SCHEDULED_INSTALL_REFERENCE,
                'Installation planifiée remplacée : une release plus récente est arrivée avant son créneau.'
            );
            $this->schedulerService->schedule(
                'core',
                'install_update',
                $runAt,
                ['history_id' => $historyId, 'download_url' => $downloadUrl, 'source_type' => 'release'],
                self::SCHEDULED_INSTALL_REFERENCE
            );

            $this->journalService->log(
                'core',
                'auto_update_scheduled',
                'info',
                'Installation automatique planifiée suite à une nouvelle release GitHub',
                [
                    'version_from' => $installedVersion,
                    'version_to' => $latestVersion,
                    'run_at' => $runAt->format('Y-m-d H:i:s')
                ]
            );

            return ['status' => 'ok'];
        }) ?? $this->requestBusy(['version_to' => $latestVersion]);
    }

    private function followsDevChannel(): bool
    {
        return (string) $this->settings->get('auto_update_level') === 'dev';
    }

    /**
     * Another request held the install-request lock past its wait (issue
     * #1869). Ignored rather than queued unguarded: that request is queuing
     * an install itself, and the next push, release check or « Installer
     * maintenant » picks up whatever is then current — the same reasoning
     * that already lets a push arriving during an install go.
     *
     * @param array<string, mixed> $context
     * @return array{status: string, reason: string}
     */
    private function requestBusy(array $context): array
    {
        $this->journalService->log(
            'core',
            'auto_update_skipped',
            'warning',
            'Événement de mise à jour ignoré : une autre demande d\'installation était en cours de traitement',
            $context
        );

        return ['status' => 'ignored', 'reason' => 'request_busy'];
    }

    private function requestGuard(): UpdateRequestGuard
    {
        return $this->updateRequestGuard ??= new UpdateRequestGuard(
            $this->updateHistoryRepository,
            $this->schedulerService
        );
    }

    /**
     * Records what became of the push, then answers exactly as before.
     *
     * The decision itself is untouched in processPushEvent() below; this
     * wrapper exists only so the site remembers the outcome. Without it
     * the reason is written into the HTTP response and immediately
     * forgotten — and since an ignored push still answers 200 (an ignore
     * is an ordinary result: a push to another branch is one), GitHub's
     * delivery log shows success either way. That left Configuration >
     * Maintenance able to say the channel had gone quiet but never why,
     * which is the half of the diagnosis an administrator actually needs.
     *
     * @param array<string, mixed> $payload
     * @return array{status: string, reason?: string}
     */
    public function handlePushEvent(array $payload): array
    {
        /** @var array{status: string, reason?: string} $result */
        $result = $this->processPushEvent($payload);
        $this->recordPushOutcome($result);

        return $result;
    }

    /**
     * @param array{status: string, reason?: string} $result
     */
    private function recordPushOutcome(array $result): void
    {
        $reason = (string) ($result['reason'] ?? '');

        // `branch_mismatch` is the one outcome that is not a symptom of
        // anything: GitHub sends a push event for every ref, so every
        // feature branch and every tag lands here and is rightly dropped.
        // Recording it would overwrite the last meaningful outcome within
        // minutes and leave the page reporting noise as the diagnosis.
        if ($reason === 'branch_mismatch') {
            return;
        }

        try {
            $this->settings->setInternal(
                'auto_update_last_push_at',
                (new \DateTimeImmutable())->format('Y-m-d H:i:s')
            );
            $this->settings->setInternal(
                'auto_update_last_push_result',
                $reason !== '' ? $reason : (string) $result['status']
            );
        } catch (\Throwable) {
            // Bookkeeping must never turn a working install into a failed
            // webhook: an unregistered setting (an install predating this
            // feature, before its migration has run) would otherwise throw
            // out of a request that had already done its real work.
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: string, reason?: string}
     */
    private function processPushEvent(array $payload): array
    {
        $enabled = (bool) ((int) ($this->settings->get('auto_update_enabled') ?: '0'));
        $level = (string) ($this->settings->get('auto_update_level') ?: 'minor');
        if (!$enabled || $level !== 'dev') {
            return ['status' => 'ignored', 'reason' => 'dev_mode_disabled'];
        }

        $ref = (string) ($payload['ref'] ?? '');
        $pushedBranch = str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : $ref;
        $configuredBranch = (string) ($this->settings->get('dev_update_branch') ?: 'main');

        if ($pushedBranch === '' || $pushedBranch !== $configuredBranch) {
            return ['status' => 'ignored', 'reason' => 'branch_mismatch'];
        }

        $sha = (string) ($payload['after'] ?? '');
        $repoFullName = (string) ($payload['repository']['full_name'] ?? '');
        if ($sha === '' || $repoFullName === '') {
            return ['status' => 'ignored', 'reason' => 'invalid_payload'];
        }

        // A branch deletion is a push too, carrying the all-zero SHA: there
        // is no head to install, nor to record as seen (#1869 review).
        if (($payload['deleted'] ?? false) === true || preg_match('/^0+$/', $sha) === 1) {
            return ['status' => 'ignored', 'reason' => 'branch_deleted'];
        }

        // The artifact URL below is built from $repoFullName; it must be the
        // repository this site is configured to update from, or a signed
        // push event could install any attacker-owned repo's code.
        if (!$this->isConfiguredRepository($payload)) {
            return ['status' => 'ignored', 'reason' => 'repository_mismatch'];
        }

        // The payload says WHICH branch moved; it no longer says where to
        // (issue #1873). GitHub neither orders nor de-duplicates its
        // deliveries, and its delivery log lets anyone holding a signed body
        // send it again: an older push arriving after a newer one used to
        // supersede the newer install, mark it « Ignorée », then wait 45
        // minutes for an artifact dev-build.yml had already deleted. The
        // branch's head, read from GitHub now, is the same answer whichever
        // event asks — so an old, repeated or replayed one resolves to what is
        // already installed or queued, and does nothing.
        return $this->queueDevBranchHead($pushedBranch, $repoFullName, 'push');
    }

    /**
     * The catch-up after a development install (issue #1873): a push that
     * arrived while the install ran was ignored (`update_in_progress`), and
     * nothing else would ever come back for it — the branch's last push of
     * the day stayed uninstalled until the next one. Called once by
     * Task\InstallUpdateHandler when a development build finishes; the head
     * it reads is either what was just installed (nothing to do) or newer.
     *
     * @return array{status: string, reason?: string}
     */
    public function catchUpDevBranch(): array
    {
        $enabled = (bool) ((int) ($this->settings->get('auto_update_enabled') ?: '0'));
        $level = (string) ($this->settings->get('auto_update_level') ?: 'minor');
        if (!$enabled || $level !== 'dev') {
            return ['status' => 'ignored', 'reason' => 'dev_mode_disabled'];
        }

        $owner = trim((string) ($this->settings->get('update_github_owner') ?: ''));
        $repo = trim((string) ($this->settings->get('update_github_repo') ?: ''));
        if ($owner === '' || $repo === '') {
            return ['status' => 'ignored', 'reason' => 'repository_mismatch'];
        }

        $branch = (string) ($this->settings->get('dev_update_branch') ?: 'main');

        return $this->queueDevBranchHead($branch, $owner . '/' . $repo, 'catch_up');
    }

    /**
     * Queues the install of $branch's head as GitHub reports it now —
     * unless it is already installed, already queued, or an install is
     * running (the catch-up comes back for it when that one finishes).
     *
     * @param 'push'|'catch_up' $trigger
     * @return array{status: string, reason?: string}
     */
    private function queueDevBranchHead(string $branch, string $repoFullName, string $trigger): array
    {
        $subject = $trigger === 'push' ? 'Push ignoré' : 'Rattrapage de la branche ignoré';

        // Never the payload's commit as a fallback: trusting it whenever
        // GitHub is slow to answer would reopen the very ordering this reads
        // the head to close. The next push, or the catch-up, reads again.
        $head = $this->readBranchHead($branch);
        if ($head === null) {
            $this->journalService->log(
                'core',
                'auto_update_skipped',
                'warning',
                $subject . ' : la tête de la branche n\'a pas pu être lue sur GitHub',
                ['branch' => $branch]
            );
            return ['status' => 'ignored', 'reason' => 'head_unavailable'];
        }

        // A head read from GitHub IS a fresh look at the branch: the page's
        // « Dernière vérification » on the development channel reads this
        // pair (issue #1869), so it never needs to ask GitHub itself. The
        // caller matched the repository against the settings (the push path
        // through isConfiguredRepository(), the catch-up by reading them), so
        // the tracked source is the one read.
        DevBranchObservation::record(
            $this->settings,
            $head->shortVersion(),
            DevBranchObservation::currentSource($this->settings)
        );

        // Never start a second automatic install while one is already
        // running — two pushes close together used to both schedule an
        // immediate install (supersedeQueuedInstall() below only dedupes a
        // still-*queued* one, never one already claimed and executing), and
        // running two installs at once has, in practice, corrupted an
        // in-progress one. Only a manual "Installer maintenant"
        // (MaintenanceController::installUpdate()/installDevBranchUpdate())
        // is allowed to force a new attempt regardless — that path never
        // calls this method. The ignored push is not lost: the running
        // install calls catchUpDevBranch() when it finishes (issue #1873).
        if ($this->updateHistoryRepository->findInProgress() !== null) {
            $this->journalService->log(
                'core',
                'auto_update_skipped',
                'info',
                $subject . ' : une mise à jour est déjà en cours d\'installation',
                ['branch' => $branch, 'version_to' => $head->shortVersion()]
            );
            return ['status' => 'ignored', 'reason' => 'update_in_progress'];
        }

        $installedVersion = VersionFile::read($this->basePath);
        // The fast answer to a late or repeated push — only when nothing of
        // the push chain waits: a queued install of ANOTHER commit while the
        // head is back on the installed one (a branch reset) must be closed,
        // and that is done under the lock below (#1877 review).
        if ($head->shortVersion() === $installedVersion && $this->queuedPushInstallVersion() === null) {
            return ['status' => 'ignored', 'reason' => 'up_to_date'];
        }

        // Used to be hardcoded false, which made the "dépendances mises à
        // jour" column of the update history a constant "non" on the dev
        // channel regardless of the truth. It is computed the same way the
        // release path computes it — except that a failed compare degrades
        // to false here rather than to "assume changed": the artifact now
        // carries vendor/ itself, so this flag is a statement about what
        // happened, not a precondition for installing, and it must never
        // be the reason a push does not install.
        $dependenciesChanged = $this->composerLockChanged($installedVersion, $head->sha, false);

        // Same target already alive (issue #1869) — typically an
        // « Installer maintenant » clicked for this very commit while it
        // waits for its artifact. The check and the creation share one lock
        // with the manual entry points, so they cannot interleave either.
        return $this->requestGuard()->serialized(function () use (
            $installedVersion,
            $head,
            $dependenciesChanged,
            $branch,
            $repoFullName,
            $trigger,
            $subject
        ): array {
            // Asked again under the lock (#1877 review): between the check
            // above and this point — a compare call to GitHub, up to five
            // seconds of waiting for the lock — another push's install can
            // have been claimed and started. It is not « queued » any more,
            // so the test below would miss it and this request would queue a
            // second install beside the running one, possibly of an older
            // commit. The catch-up reads the head again when it finishes.
            if ($this->updateHistoryRepository->findInProgress() !== null) {
                $this->journalService->log(
                    'core',
                    'auto_update_skipped',
                    'info',
                    $subject . ' : une mise à jour est déjà en cours d\'installation',
                    ['branch' => $branch, 'version_to' => $head->shortVersion()]
                );
                return ['status' => 'ignored', 'reason' => 'update_in_progress'];
            }

            // Two pushes seconds apart each read the head before taking the
            // lock; the one that read first may get it second, and would then
            // replace the newer install with the older one (issue #1873).
            // Only when another push install is queued for a DIFFERENT commit
            // is the order in doubt, and only then is the head read again —
            // GitHub is not called under the lock otherwise. A failed second
            // read keeps the first: it is seconds old and came from GitHub.
            $queuedVersion = $this->queuedPushInstallVersion();
            if ($queuedVersion !== null && $queuedVersion !== $head->shortVersion()) {
                $current = $this->readBranchHead($branch);
                // Unsure which is newer: leave the queued one alone rather
                // than replace it with a head that may be the older of the
                // two (#1877 review).
                if ($current === null) {
                    return ['status' => 'ignored', 'reason' => 'head_unavailable'];
                }
                if ($current->sha !== $head->sha) {
                    $head = $current;
                    DevBranchObservation::record(
                        $this->settings,
                        $head->shortVersion(),
                        DevBranchObservation::currentSource($this->settings)
                    );
                    $dependenciesChanged = $this->composerLockChanged($installedVersion, $head->sha, false);
                }
            }

            // The branch's head is the installed version: nothing to install,
            // and an install of another commit still waiting would now go
            // AGAINST the branch (it was reset) — it is closed, never one
            // already started (supersedeQueuedInstall() only skips a row
            // still pending).
            if ($head->shortVersion() === $installedVersion) {
                $this->supersedeQueuedInstall(
                    self::PUSH_INSTALL_REFERENCE,
                    'Installation annulée : la branche est revenue à la version installée avant qu\'elle ne démarre.'
                );
                return ['status' => 'ignored', 'reason' => 'up_to_date'];
            }

            $versionTo = $head->shortVersion();

            // The CI-built artifact, NOT GitHub's zipball of the commit.
            //
            // The zipball is the git tree: it has no vendor/ (gitignored) and
            // it does have tests/, .github/, bootstrap/ and scripts/, all of
            // which used to be copied onto a production webroot. Worse,
            // Task\InstallUpdateHandler::installFiles() copies additively — so
            // the live vendor/ was never replaced while composer.lock on disk
            // was, and a site could run months-old dependencies against
            // months-newer code with nothing to show for it. Measured on
            // scoutmagic.be: vendor/'s mtime never moved off the original
            // install date across roughly 40 dev updates.
            //
            // .github/workflows/dev-build.yml publishes the same artifact
            // scripts/release.sh builds (both call scripts/build-artifact.sh),
            // as an asset of the rolling `dev-latest` prerelease. It is FLAT,
            // exactly like a release artifact — no wrapping
            // "{owner}-{repo}-{sha}/" directory — which is why source_type is
            // 'release' and not 'branch': resolveBranchArchiveRoot() exists
            // for the zipball's shape and must never be applied to this one.
            $downloadUrl = self::devArtifactUrl($repoFullName, $head->sha);

            if ($this->requestGuard()->liveAttempt($versionTo, $downloadUrl) !== null) {
                $this->journalService->log(
                    'core',
                    'auto_update_skipped',
                    'info',
                    $subject . ' : une installation de cette même version est déjà prévue ou en cours',
                    ['branch' => $branch, 'version_to' => $versionTo]
                );
                return ['status' => 'ignored', 'reason' => 'already_scheduled'];
            }

            $historyId = $this->updateHistoryRepository
                ->create($installedVersion, $versionTo, $dependenciesChanged, null);

            // A push arriving while a previous push's install is still merely
            // *queued* (not yet claimed/running — supersedeQueuedInstall()
            // only ever touches a still-'pending' row, never a 'processing' one)
            // replaces it, exactly like processRelease()'s own dedup above:
            // only the newest commit should ever be waiting to install. Without
            // this, two pushes seconds apart queue two separate install_update
            // tasks that could both become due at once — Repository\
            // SchedulerRepository::claimOverdue() now claims each row
            // atomically so two concurrent requests can no longer BOTH run the
            // same row's InstallUpdateHandler, but two *different* rows can
            // still legitimately both be due and would then both copy an
            // extracted archive over the live install directory around the
            // same time. This dedup avoids ever creating that situation in the
            // first place. What replaces it is the branch's head as GitHub
            // reported it under this lock, so « plus récente » is now true
            // rather than assumed from the order events arrived in (#1873).
            $this->supersedeQueuedInstall(
                self::PUSH_INSTALL_REFERENCE,
                'Installation remplacée : une version plus récente de la branche est arrivée avant qu\'elle ne démarre.'
            );
            $this->schedulerService->scheduleAfter(
                'core',
                'install_update',
                0,
                [
                    'history_id' => $historyId,
                    'download_url' => $downloadUrl,
                    'source_type' => 'release',
                    // The webhook fires the instant the push lands; the
                    // artifact only exists once CI has built and uploaded it,
                    // a minute or three later. This deadline is what
                    // Task\InstallUpdateHandler waits against: absent artifact
                    // and time left → reschedule itself and stay 'pending';
                    // absent artifact past the deadline → fail, and say so.
                    // It never falls back to the zipball, which would quietly
                    // reintroduce the vendor drift this whole channel exists
                    // to remove.
                    'wait_for_artifact_until' => time() + self::ARTIFACT_WAIT_SECONDS,
                    // Carried explicitly because a scheduled task is not told
                    // its own reference: the handler reschedules under this
                    // same one, so a newer push still supersedes an install
                    // that is only waiting for its artifact
                    // (supersedeQueuedInstall() finds the queued task by
                    // reference). Without it the retry would be invisible to
                    // that dedup and two installs could become due at once.
                    'reference' => self::PUSH_INSTALL_REFERENCE,
                ],
                self::PUSH_INSTALL_REFERENCE
            );

            $this->journalService->log(
                'core',
                'auto_update_scheduled',
                'info',
                $trigger === 'push'
                    ? 'Installation immédiate planifiée suite à un push sur la branche de développement'
                    : 'Installation planifiée : la branche de développement a avancé pendant la mise à jour précédente',
                ['branch' => $branch, 'version_from' => $installedVersion, 'version_to' => $versionTo]
            );

            return ['status' => 'ok'];
        }) ?? $this->requestBusy(['branch' => $branch, 'version_to' => $head->shortVersion()]);
    }

    /**
     * The branch's head as GitHub reports it now, or null when it cannot be
     * read (unreachable, refused, branch gone).
     */
    private function readBranchHead(string $branch): ?CommitInfo
    {
        try {
            return $this->releaseClient()->getLatestCommit($branch);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The version the push chain's still-unstarted install is waiting to
     * install, if there is one.
     */
    private function queuedPushInstallVersion(): ?string
    {
        $queued = $this->schedulerService->findLive('core', 'install_update', self::PUSH_INSTALL_REFERENCE);
        if ($queued === null) {
            return null;
        }

        $payload = json_decode((string) ($queued['payload'] ?? ''), true);
        $historyId = is_array($payload) ? (int) ($payload['history_id'] ?? 0) : 0;
        $history = $historyId > 0 ? $this->updateHistoryRepository->findById($historyId) : null;

        return $history !== null && $history->status === 'pending' ? $history->versionTo : null;
    }

    /**
     * Whether the release cache already holds a version strictly newer than
     * $version. A delivery is the one source that can arrive late and out of
     * order — the daily poll asks GitHub itself and is the current truth, so
     * it is never held to this. It closes the window between the cache write
     * and the queueing of the install it belongs to (issue #1897).
     */
    private function cachedReleaseIsNewerThan(string $version): bool
    {
        // Read from the database, not from the cache this process loaded at
        // its bootstrap: another request may have written the value while
        // this one waited for the lock.
        $this->settings->clearCache();
        $cached = (string) ($this->settings->get('update_latest_version') ?: '');

        return $cached !== '' && !VersionFile::isDevBuild($cached) && version_compare($cached, $version, '>');
    }

    /**
     * Whether any install already queued or running targets a release strictly
     * newer than $version — the one a late redelivery must not replace.
     */
    private function queuedReleaseIsNewerThan(string $version): bool
    {
        foreach ($this->requestGuard()->liveAttempts() as $live) {
            // A development build is named by its commit, not by a version
            // number: there is nothing to compare it with.
            $target = $live->history->versionTo;
            if (!VersionFile::isDevBuild($target) && version_compare($target, $version, '>')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cancel the install still merely queued under $reference AND close the
     * update_history row it was going to install.
     *
     * Cancelling the scheduled action alone — which is all this used to do —
     * leaves that row at 'pending' with nothing left that could ever move
     * it: `markOtherInProgressAsFailed()` and `findInProgress()` both
     * deliberately exclude 'pending' (a queued install has not touched the
     * site, so it must not gate visitors), and the 15-minute staleness net
     * only looks at rows already running. The row therefore reads "En cours
     * (pending)" in the update history forever — observed on scoutmagic.be
     * with two pushes two minutes apart, where it looked exactly like two
     * updates migrating in parallel from the same version.
     *
     * Controller\MaintenanceController::reconcilePendingScheduledInstall()
     * already does this on the "save preferences" path, for the same stated
     * reason; the webhook's own two supersede points did not.
     */
    private function supersedeQueuedInstall(string $reference, string $reason): void
    {
        // `findLive()` and NOT `find()`: the latter answers about a `pending`
        // row only, and SchedulerRepository::claimOverdue() flips the row to
        // `processing` before Task\InstallUpdateHandler runs. A push landing
        // while that handler probed GitHub for its artifact therefore
        // superseded NOTHING — the older install kept its `pending` history
        // row, the newer one queued itself under the same reference, and the
        // older commit could install after the newer (issue #689). The wait
        // is 45 minutes since #683, so there are ~30 probes per install to
        // land inside instead of ~6.
        $queued = $this->schedulerService->findLive('core', 'install_update', $reference);
        if ($queued === null) {
            return;
        }

        // A claimed row is executing: cancelling it would only delete the
        // bookkeeping of a process already running, which is why this is a
        // status check and not a second cancel. Marking the history row below
        // is what stops it, in two places rather than one — the handler
        // re-reads the row when it stops waiting for its artifact, and its
        // first write is a guarded « pending → backing_up » claim
        // ({@see UpdateHistoryRepository::claimPendingForBackup()}) that the
        // « Ignorée » written here makes fail. The read alone left the lock,
        // markOtherInProgressAsFailed() and a disk walk uncovered.
        if ((string) ($queued['status'] ?? '') !== 'processing') {
            $this->schedulerService->cancel((int) $queued['id']);
        }

        $payload = json_decode((string) ($queued['payload'] ?? ''), true);
        $historyId = is_array($payload) ? (int) ($payload['history_id'] ?? 0) : 0;
        if ($historyId <= 0) {
            return;
        }

        // Still only 'pending' — a row that already started is the business of
        // markOtherInProgressAsFailed(), which has the rollback semantics this
        // does not — but the condition lives in the UPDATE rather than in a
        // read before it (raised in review of #691). Since this method also
        // acts on an install whose handler is already running, that handler can
        // win its « pending → backing_up » claim between a read here and the
        // write: the unguarded write then stamped « Ignorée » over a claim the
        // install was acting on, leaving a row that reads « Ignorée » for an
        // install busy replacing files — invisible to findInProgress(), so
        // MaintenanceGate stopped holding visitors back.
        //
        // Skipped, not failed (issue #622): it never started, and the install
        // that replaces it contains it.
        $this->updateHistoryRepository->markSkippedIfPending($historyId, $reason);
    }

    /**
     * Whether the webhook payload's repository is the one this site is
     * configured to update from (case-insensitive "owner/repo"). Both the
     * release and push paths gate on this so a validly-signed event for a
     * different repository can never trigger an install.
     *
     * @param array<string, mixed> $payload
     */
    private function isConfiguredRepository(array $payload): bool
    {
        $owner = strtolower(trim((string) ($this->settings->get('update_github_owner') ?: '')));
        $repo = strtolower(trim((string) ($this->settings->get('update_github_repo') ?: '')));
        if ($owner === '' || $repo === '') {
            return false;
        }

        $repository = $payload['repository'] ?? null;
        $fullName = is_array($repository) ? strtolower(trim((string) ($repository['full_name'] ?? ''))) : '';

        return $fullName === $owner . '/' . $repo;
    }

    /**
     * Prefer a real .zip release asset over the first asset blindly (a
     * release can carry non-archive assets too), then fall back to the
     * source zipball — same selection GitHubReleaseClient::selectZipAssetUrl()
     * uses. The URL is validated against the GitHub allowlist by the caller
     * before it is ever cached or downloaded.
     *
     * @param array<string, mixed> $release
     */
    private function resolveReleaseDownloadUrl(array $release): ?string
    {
        $assets = $release['assets'] ?? [];
        if (is_array($assets)) {
            $zipAsset = GitHubReleaseClient::selectZipAssetUrl($assets);
            if ($zipAsset !== null) {
                return $zipAsset;
            }
        }
        if (!empty($release['zipball_url'])) {
            return (string) $release['zipball_url'];
        }

        return null;
    }

    /**
     * @param string $head        the ref being compared to: a release tag
     *                            on the stable path, the pushed commit sha
     *                            on the development one
     * @param bool $fallbackOnFailure what an unreachable/rate-limited/
     *        404ing compare answers. The stable path says true — "err on
     *        the side of caution", the fallback Task\CheckUpdateHandler
     *        used, because there the flag warns an admin that an install
     *        will need dependencies they cannot install by hand. The
     *        development path says false: its artifact carries vendor/
     *        itself, so the flag is a note about what happened and must
     *        never turn a GitHub API hiccup into an alarming update
     *        history row.
     */
    /**
     * The one place the dev artifact's address is spelled out.
     *
     * Two callers install from the dev channel — the push webhook here and
     * the manual « Installer maintenant » in Http\Controller\
     * MaintenanceController::installDevBranchUpdate() — and both must point
     * at the exact asset .github/workflows/dev-build.yml publishes, or one
     * of them quietly drifts back to the git zipball this channel replaced.
     */
    public static function devArtifactUrl(string $repoFullName, string $sha): string
    {
        return "https://github.com/{$repoFullName}/releases/download/"
            . self::DEV_BUILD_TAG . '/scoutmagic-dev-' . substr($sha, 0, 7) . '.zip';
    }

    private function composerLockChanged(string $installedVersion, string $head, bool $fallbackOnFailure = true): bool
    {
        // A dev/branch build's git ref is the commit sha inside its
        // "dev-{sha}" VERSION string — "vdev-{sha}" is never a real tag, so
        // comparing from it would always fail and wrongly report changed
        // dependencies on every dev-build → release transition.
        $base = VersionFile::isDevBuild($installedVersion)
            ? substr($installedVersion, strlen('dev-'))
            : 'v' . $installedVersion;

        try {
            return $this->releaseClient()->composerLockChanged($base, $head);
        } catch (\Throwable) {
            return $fallbackOnFailure;
        }
    }

    private function releaseClient(): GitHubReleaseClientInterface
    {
        if ($this->releaseClient !== null) {
            return $this->releaseClient;
        }

        $owner = (string) ($this->settings->get('update_github_owner') ?: '');
        $repo = (string) ($this->settings->get('update_github_repo') ?: '');

        return new GitHubReleaseClient($owner, $repo);
    }

    /**
     * Whether auto-installing $candidate over $installed is within the
     * admin's configured $level ('patch'/'minor'/'major'). Public static
     * (pure) so MaintenanceController::saveAutoUpdatePreferences() can
     * re-check an already-scheduled install against just-changed
     * preferences with exactly the rule this service applied when
     * scheduling it.
     *
     * An installed dev build ("dev-{sha}") bypasses the bump-type gate
     * entirely: its version components would parse as 0.0.0, classifying
     * EVERY release as a major bump and silently blocking sites configured
     * at patch/minor from ever leaving the dev build — yet the only way to
     * be on a dev build with a non-dev level is an admin who deliberately
     * switched the channel back to stable, i.e. explicitly asked for the
     * next release to be installed over it.
     */
    public static function isBumpAllowed(string $installed, string $candidate, string $level): bool
    {
        if (VersionFile::isDevBuild($installed)) {
            return true;
        }

        $allowed = self::LEVEL_ALLOWS[$level] ?? self::LEVEL_ALLOWS['patch'];

        return in_array(self::classifyVersionBump($installed, $candidate), $allowed, true);
    }

    /**
     * "major" if the major component differs, else "minor" if the minor
     * component differs, else "patch" (covers an equal-or-lower-precision
     * bump — this is only ever called after confirming $to > $from).
     */
    private static function classifyVersionBump(string $from, string $to): string
    {
        $fromParts = array_pad(array_map('intval', explode('.', $from)), 3, 0);
        $toParts = array_pad(array_map('intval', explode('.', $to)), 3, 0);

        if ($toParts[0] !== $fromParts[0]) {
            return 'major';
        }
        if ($toParts[1] !== $fromParts[1]) {
            return 'minor';
        }

        return 'patch';
    }

    /**
     * Next occurrence of $day (e.g. "monday") at $time ("HH:MM") from $now.
     * $day/$time are interpreted as wall-clock LOCAL time
     * (SCHEDULE_TIMEZONE) — never the server's own PHP timezone, which is
     * frequently UTC on shared hosting and used to silently shift the
     * admin's configured slot by one or two hours. The result is converted
     * back to $now's timezone before returning, since
     * scheduled_actions.run_at is stored naive and compared against PHP's
     * default timezone (Core\Scheduler\SchedulerRepository::claimOverdue()).
     * Pushed a full week out if the naturally-next occurrence is less than
     * 5 minutes away — module spec: never install on a coincidental
     * near-immediate slot right as the webhook arrives.
     *
     * Public static (pure) so MaintenanceController::
     * saveAutoUpdatePreferences() can move an already-pending install to a
     * just-saved slot with exactly this computation.
     */
    public static function nextOccurrence(string $day, string $time, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $targetIso = self::DAY_ISO[$day] ?? 1;
        [$hour, $minute] = array_pad(array_map('intval', explode(':', $time)), 2, 0);

        $localNow = $now->setTimezone(new \DateTimeZone(self::SCHEDULE_TIMEZONE));
        $candidate = $localNow->setTime($hour, $minute, 0);
        $currentIso = (int) $candidate->format('N');
        $daysUntil = ($targetIso - $currentIso + 7) % 7;
        $candidate = $candidate->modify("+{$daysUntil} days");

        // DateTimeImmutable comparisons are instant-based, so comparing the
        // Brussels-zoned candidate against a differently-zoned $now is safe.
        if ($candidate <= $now->modify('+5 minutes')) {
            $candidate = $candidate->modify('+7 days');
        }

        return $candidate->setTimezone($now->getTimezone());
    }
}
