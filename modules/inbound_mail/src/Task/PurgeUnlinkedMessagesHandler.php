<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Task;

use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalService;
use Core\Privacy\Retention\RetentionSetting;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\PurgeGuard;
use Modules\InboundMail\Service\StoredMessageRemover;

/**
 * The retention that makes storing everything defensible.
 *
 * This module keeps every message it reads (§8.58). That is only tenable
 * because of three things, and this task is one of them: **a message
 * nothing protects goes**. The other two are the screen that lets somebody
 * orient it (`/courrier`) and the RGPD page that says the archive exists.
 *
 * **What protects a message, exactly**
 * (`InboundMessageRepository::UNPROTECTED_SQL`, issue #1912): an
 * association — except that for a received message whose sender nobody
 * vouched for, only an association a person or a signed reply address made
 * counts, and a message one of whose files a module still uses is kept
 * (`Service\PurgeGuard`). A proposition protects nothing, whoever sent the
 * message and whether it still waits or was set aside (issue #2040): a
 * module makes one on its own, from what the sender wrote. Confirming it
 * makes an association, and that is what keeps the message.
 *
 * **The clock runs from the message's own date, not from when it was
 * detached.** A message from 2024 that somebody detaches today does not
 * earn a fresh 90 days — otherwise detaching would be a way to keep things
 * indefinitely. It does earn a floor of thirty days
 * (`InboundMessageRepository::UNLINK_GRACE_DAYS`), so a mis-click has a
 * window to be noticed.
 *
 * Bounded per run and self-rescheduling daily, like every other task here:
 * `poor_mans_cron` runs inside a page view, and a purge that tried to walk
 * five years of mail in one request would be killed halfway.
 */
class PurgeUnlinkedMessagesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_unlinked_messages';
    public const REFERENCE = 'inbound-mail-retention';

    public const SETTING_RETENTION_DAYS = 'inbound_mail_unlinked_retention_days';
    public const DEFAULT_RETENTION_DAYS = 90;
    /** Past it a duration reads as this many days: date arithmetic on an absurd number wraps round. */
    public const MAX_RETENTION_DAYS = 36500;

    /**
     * The value an installation that had Camps' own six-month setting
     * inherits (A8).
     *
     * **Not shortened to 90 in silence.** A unit that configured six months
     * of unsorted camp mail expects to find six months of it; quietly
     * erasing three of them on upgrade would be the module deleting data
     * nobody asked it to delete. A fresh installation starts at 90.
     *
     * Copied ONCE into this module's own setting by the composition root
     * (IT-07), rather than read live as it was at first. The live read was
     * right while Camps still owned the value; now that its `unsorted`
     * reference is gone, Camps no longer reads that setting at all, and a
     * module declaring a setting nothing in it reads is a promise its
     * configuration page makes and the application does not keep.
     */
    public const CAMPS_LEGACY_RETENTION_DAYS = 180;
    public const CAMPS_LEGACY_SETTING = 'camps_unsorted_retention_months';

    /** How many messages one run removes. */
    public const BATCH_SIZE = 100;

    public const INTERVAL_SECONDS = 86400;

    /**
     * @param ?MessageConsumerRegistry $consumers asked before a message is
     *        removed (PurgeGuard). Every composition root passes it; null is
     *        for the tests of the retention alone.
     */
    public function __construct(private ?MessageConsumerRegistry $consumers = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $settings = new SettingService(new \Core\Config\SettingRepository($pdo));
        $messages = new InboundMessageRepository($pdo, $context->encryption);
        // The storage service and not the file repository: the latter only
        // removes the `files` row, and the bytes of every purged message
        // stayed on the disk with nothing left to name them.
        $files = new EncryptedFileStorageService(
            new FileRepository($pdo),
            $context->encryption,
            $context->storagePath
        );

        $days = $this->retentionDays($settings, $context->journal);
        $purged = $this->purge($messages, $files, $days, new \DateTimeImmutable());

        if ($purged > 0) {
            // A count and nothing else. Naming a sender or a subject here
            // would put in the journal exactly what the retention exists to
            // stop keeping (§8.6).
            (new JournalService(new \Core\Journal\JournalRepository($pdo)))->log(
                'inbound_mail',
                'inbound_messages_purged',
                'info',
                'Courrier entrant sans association purgé',
                ['purged' => $purged],
                null
            );
        }

        // Unconditionally, and NOT through bootstrap(): SchedulerRunner
        // marks a task done only after handle() returns, so this very task
        // is still `pending` and a guard would find it, skip, and end the
        // chain after a single run.
        (new SchedulerService(new SchedulerRepository($pdo)))
            ->rearmAfter('inbound_mail', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }

    /**
     * @return int the number of messages removed
     */
    public function purge(
        InboundMessageRepository $messages,
        EncryptedFileStorageService $files,
        int $retentionDays,
        \DateTimeImmutable $now
    ): int {
        $purged = 0;
        // Messages a module still needs (PurgeGuard): they stay at the head
        // of the query, so the next page starts after them.
        $kept = 0;
        $guard = $this->consumers === null ? null : new PurgeGuard($messages, $this->consumers);
        $remover = new StoredMessageRemover($messages, $files);

        // Every row dated before it is judged (issue #1534): retention goes
        // by `received_at`, and a row stored before that column existed
        // has none until this — or the reprise in public/index.php — runs.
        $messages->backfillReceivedAt();

        do {
            $page = $messages->findPurgeableMessageIds($now, $retentionDays, self::BATCH_SIZE, $kept);
            foreach ($page as $messageId) {
                if (($guard !== null
                        && !$guard->mayPurge($messageId, $messages->findFileIdsForMessage($messageId)))
                    || !$remover->removeUnprotected($messageId)
                ) {
                    $kept++;
                    continue;
                }

                if (++$purged >= self::BATCH_SIZE) {
                    break;
                }
            }
        } while ($purged < self::BATCH_SIZE && count($page) === self::BATCH_SIZE);

        return $purged;
    }

    /**
     * The configured retention.
     *
     * One setting, this module's own. The Camps value an installation may
     * have had was copied into it once (see `CAMPS_LEGACY_RETENTION_DAYS`),
     * so a unit that had chosen six months opens a field already holding
     * 180 rather than a default that would quietly shorten it — and a unit
     * that never had one gets 90.
     */
    public function retentionDays(SettingService $settings, ?JournalService $journal = null): int
    {
        // Never a cast (issue #2103): `0.5` or `-1` read as one day deleted
        // every unlinked message the next night. A value that is not a whole
        // number of days of at least one is the default, and the task says so.
        $setting = RetentionSetting::read(
            $settings->get(self::SETTING_RETENTION_DAYS, 'inbound_mail', ''),
            self::DEFAULT_RETENTION_DAYS,
            self::MAX_RETENTION_DAYS
        );
        if ($setting->invalid) {
            $journal?->log(
                'inbound_mail',
                'inbound_mail_retention_setting_invalid',
                'warning',
                'Courrier entrant : la durée de conservation des messages non rattachés n\'est pas un nombre entier '
                    . 'de jours supérieur ou égal à 1. La suppression applique ' . self::DEFAULT_RETENTION_DAYS
                    . ' jours. Corrigez le réglage du module Courrier entrant.',
                ['fallback_days' => self::DEFAULT_RETENTION_DAYS]
            );
        }

        return $setting->amount;
    }

    /**
     * Copy Camps' own six-month setting into this module's, once.
     *
     * Only when this module's setting has not been answered: a unit that
     * has already chosen a duration here has said what it wants, and an
     * inherited value must never overwrite a stated one.
     *
     * @return bool whether anything was inherited
     */
    public static function inheritCampsRetention(
        SettingService $settings,
        \Core\Config\SettingRepository $repository
    ): bool {
        $own = trim((string) ($settings->get(self::SETTING_RETENTION_DAYS, 'inbound_mail', '') ?? ''));
        if ($own !== '' && $own !== (string) self::DEFAULT_RETENTION_DAYS) {
            return false;
        }

        $campsMonths = trim((string) ($settings->get(self::CAMPS_LEGACY_SETTING, 'camps', '') ?? ''));
        if ($campsMonths === '') {
            return false;
        }

        // The months are not converted arithmetically: A8 fixes the
        // inherited value at 180 days, because "six months" as a retention
        // is a decision about roughly half a year, not about 182.6 days,
        // and a unit reading 183 in the field would wonder what happened.
        $repository->updateValue(
            'inbound_mail',
            self::SETTING_RETENTION_DAYS,
            (string) self::CAMPS_LEGACY_RETENTION_DAYS
        );
        $settings->clearCache();

        return true;
    }

    /**
     * Called from the shared scheduler bootstrap, so on every request —
     * see SchedulerService::seed() for why that must not be rearmAfter().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('inbound_mail', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
