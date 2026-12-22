<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Service\DateInput;
use Modules\InboundMail\Repository\InboundMessageRepository;

/**
 * How much disk this module may take, how fast it may take it, and what
 * happens at the ceiling.
 *
 * **The order is fixed and it matters** (D5):
 *
 * 1. **Refuse the write immediately.** The message is stored whole; only
 *    the attachment's bytes are refused, and its row records
 *    `quota_exceeded` so a reader is told rather than left counting
 *    attachments. Refusing first is what makes the rest safe: whatever the
 *    purge below manages to free, the unit does not lose the mail arriving
 *    while it runs.
 * 2. **Purge, once per synchronisation pass** (issue #1534) — never once
 *    per refused attachment, which let one message carrying twenty small
 *    files delete a thousand. What goes, and in what order, is
 *    `InboundMessageRepository::findEmergencyPurgeCandidates()`: messages
 *    nothing points at, received more than RECENT_PROTECTION_DAYS ago
 *    first, the heaviest first; and only until the stored total is back
 *    under PURGE_TARGET_PERCENT of the quota.
 * 3. **Tell the superadmin**, at most once a day. Only they can raise the
 *    quota or buy space, and a mail per refused attachment on a busy box
 *    would be unsubscribed from within a week — which would leave nobody
 *    told at all.
 *
 * **And before any of that, the intake budget** (issue #1534): bytes one
 * sender, and one box, may store per day. A sender over it has its
 * attachments omitted — the message stays readable — and triggers no purge
 * at all, so nobody can empty the unit's mail by sending a lot of it. Two
 * budgets, because the sender is whatever its `From:` says and changes at
 * will: the box's own is what bounds a flood spread over many addresses,
 * and what means the quota takes days to fill rather than an afternoon.
 *
 * **The check runs before every attachment write, not only at purge time.**
 * The ceiling is reached during a synchronisation, and `poor_mans_cron`
 * only advances on page views: a quota enforced by a nightly task would let
 * a single busy afternoon fill the host's disk.
 */
class StorageQuotaService
{
    public const SETTING_QUOTA_MB = 'inbound_mail_storage_quota_mb';

    /** A7: protects the whole hosting account, not just this module. */
    public const DEFAULT_QUOTA_MB = 500;

    /** How many messages one emergency purge removes at most. */
    public const EMERGENCY_PURGE_BATCH = 50;

    /**
     * Mail received in the last days goes only once nothing older is left
     * to free (issue #1534): nobody has read it yet.
     */
    public const RECENT_PROTECTION_DAYS = 3;

    /**
     * Where an emergency purge stops: back under this share of the quota,
     * not one byte under it — a purge that stops at the ceiling runs again
     * at the very next attachment.
     */
    public const PURGE_TARGET_PERCENT = 90;

    /** The intake budget per sender, per day (issue #1534). 0: none. */
    public const SETTING_SENDER_DAILY_MB = 'inbound_mail_sender_daily_mb';

    public const DEFAULT_SENDER_DAILY_MB = 25;

    /** The intake budget per box, per day (issue #1534). 0: none. */
    public const SETTING_MAILBOX_DAILY_MB = 'inbound_mail_mailbox_daily_mb';

    public const DEFAULT_MAILBOX_DAILY_MB = 100;

    /** The window both intake budgets count over. */
    public const INTAKE_WINDOW_SECONDS = 86400;

    /**
     * The setting that remembers when the superadmin was last told, so the
     * alert stays at most daily.
     */
    public const SETTING_LAST_ALERT = 'inbound_mail_quota_alerted_at';

    public const ALERT_INTERVAL_SECONDS = 86400;

    public function __construct(
        private InboundMessageRepository $messageRepository,
        private SettingService $settings,
        /**
         * Written through the repository rather than `SettingService::set()`
         * because the alert stamp is bookkeeping, not configuration: it is
         * declared non-editable so it never appears on the Réglages page,
         * and `set()` refuses a non-editable setting by design.
         */
        private ?SettingRepository $settingRepository = null,
        private ?JournalService $journal = null,
        /**
         * Called with no argument when the superadmin should be told.
         * A closure rather than `NotificationService` itself so this class
         * stays testable without a mail stack, and so the composition root
         * decides what "tell the superadmin" means.
         *
         * @var (\Closure(int, int): void)|null
         */
        private ?\Closure $alert = null
    ) {
    }

    /**
     * Whether these bytes can still be written.
     *
     * Asked before the write, with the size the write would add — a check
     * made afterwards is a check that has already let the disk fill.
     */
    public function accepts(int $additionalBytes): bool
    {
        $quota = $this->quotaBytes();
        if ($quota <= 0) {
            // 0 or negative means no ceiling. Deliberately expressible: a
            // unit on its own server has no reason to carry one.
            return true;
        }

        return $this->messageRepository->totalStoredBytes() + $additionalBytes <= $quota;
    }

    /**
     * Whether a message's attachment of $additionalBytes stays within the
     * intake budgets (issue #1534): what its sender, and its box, stored
     * over the last day.
     *
     * Asked for every new arrival, whatever its reception date: a pass
     * that runs behind reads a flood a day late, and keying an exemption
     * on that date would let it through. The one exemption — a first
     * read's retained messages, the box's history, which no sender can
     * add to — is the caller's (`MailboxSyncService`), which alone knows
     * where a message came from.
     */
    public function withinIntakeBudget(
        int $mailboxId,
        string $fromEmail,
        int $additionalBytes,
        \DateTimeImmutable $now
    ): bool {
        $since = $now->modify('-' . self::INTAKE_WINDOW_SECONDS . ' seconds');

        $mailboxBudget = $this->budgetBytes(self::SETTING_MAILBOX_DAILY_MB, self::DEFAULT_MAILBOX_DAILY_MB);
        $mailboxBytes = $this->messageRepository->intakeBytesChargedSince($mailboxId, $since);
        if ($mailboxBudget > 0 && $mailboxBytes + $additionalBytes > $mailboxBudget) {
            return false;
        }

        $senderBudget = $this->budgetBytes(self::SETTING_SENDER_DAILY_MB, self::DEFAULT_SENDER_DAILY_MB);

        return $senderBudget <= 0
            || $this->messageRepository->intakeBytesChargedSince($mailboxId, $since, $fromEmail) + $additionalBytes
                <= $senderBudget;
    }

    /**
     * Everything that has to happen once writes have been refused, in the
     * order D5 fixes — called once per synchronisation pass that refused
     * at least one (issue #1534), never once per refusal.
     *
     * Returns the number of messages the emergency purge removed, which is
     * what the caller journals — a count, never an id list and never
     * anything a sender wrote.
     *
     * @param \Closure(int): bool $deleteMessage removes one message and its
     *        files, or answers false to keep it (PurgeGuard)
     */
    public function handleOverQuota(\Closure $deleteMessage, \DateTimeImmutable $now): int
    {
        $purged = 0;
        $quota = $this->quotaBytes();
        $excess = $quota > 0
            ? $this->messageRepository->totalStoredBytes() - intdiv($quota * self::PURGE_TARGET_PERCENT, 100)
            : 0;

        // Messages a module still needs stay at the head of the query, so
        // the next page starts after them.
        $kept = 0;
        while ($excess > 0 && $purged < self::EMERGENCY_PURGE_BATCH) {
            $candidates = $this->messageRepository->findEmergencyPurgeCandidates(
                $now->modify('-' . self::RECENT_PROTECTION_DAYS . ' days'),
                self::EMERGENCY_PURGE_BATCH,
                $kept
            );
            foreach ($candidates as $candidate) {
                if ($excess <= 0 || $purged >= self::EMERGENCY_PURGE_BATCH) {
                    break;
                }
                if (!$deleteMessage($candidate['id'])) {
                    $kept++;
                    continue;
                }
                $excess -= $candidate['freed_bytes'];
                $purged++;
            }
            if (count($candidates) < self::EMERGENCY_PURGE_BATCH) {
                break;
            }
        }

        $this->journal?->log(
            'inbound_mail',
            'inbound_quota_exceeded',
            'warning',
            'Quota de stockage du courrier entrant atteint',
            ['purged' => $purged, 'quota_mb' => $this->quotaMb()],
            null
        );

        $this->alertSuperadminOncePerDay($purged, $now);

        return $purged;
    }

    public function quotaMb(): int
    {
        $raw = $this->settings->get(self::SETTING_QUOTA_MB, 'inbound_mail', (string) self::DEFAULT_QUOTA_MB);

        return (int) ($raw ?? self::DEFAULT_QUOTA_MB);
    }

    public function quotaBytes(): int
    {
        return $this->quotaMb() * 1024 * 1024;
    }

    /** A budget setting in bytes; 0 or below means none. */
    private function budgetBytes(string $key, int $defaultMb): int
    {
        $raw = $this->settings->get($key, 'inbound_mail', (string) $defaultMb);

        return (int) ($raw ?? $defaultMb) * 1024 * 1024;
    }

    private function alertSuperadminOncePerDay(int $purged, \DateTimeImmutable $now): void
    {
        if ($this->alert === null) {
            return;
        }

        // Read from the table, not through the settings cache: a pass that
        // overlaps this one may have stamped the day a moment ago.
        $stored = $this->settingRepository?->findByModuleAndKey('inbound_mail', self::SETTING_LAST_ALERT);
        $last = (string) ($stored !== null
            ? ($stored['setting_value'] ?? '')
            : ($this->settings->get(self::SETTING_LAST_ALERT, 'inbound_mail', '') ?? ''));
        if ($last !== '') {
            // Through DateInput, the one place this codebase parses a
            // formatted date: PHP's own parser raises a ValueError on a NUL
            // byte instead of returning false, so a `!== false` guard would
            // let that one input through as an uncaught exception.
            $lastAt = DateInput::parse('Y-m-d H:i:s', $last);
            if ($lastAt !== null && $now->getTimestamp() - $lastAt->getTimestamp() < self::ALERT_INTERVAL_SECONDS) {
                return;
            }
        }

        // The day is CLAIMED before anybody is told (issue #1721): the
        // scheduled relève and « Relever le courrier maintenant » can run
        // together, and both reading the same expired stamp would each
        // send the alert. One conditional UPDATE decides which of them
        // does; the other stands down. Without a stored row to claim (a
        // test, or a site whose settings are not yet synchronised) the
        // alert goes out as it always did, unguarded.
        $stamp = $now->format('Y-m-d H:i:s');
        $claimable = $this->settingRepository !== null && $stored !== null;
        if ($claimable && !$this->settingRepository->replaceIfUnchanged(
            'inbound_mail',
            self::SETTING_LAST_ALERT,
            $last,
            $stamp
        )) {
            return;
        }

        try {
            ($this->alert)($this->quotaMb(), $purged);
        } catch (\Throwable) {
            // A failed notification must not fail a synchronisation. The
            // journal entry above already recorded that the ceiling was
            // reached, which is the durable half of telling somebody. The
            // claim is handed back, so the next event retries rather than
            // staying silent for a day over a notice that never left.
            if ($claimable) {
                $this->settingRepository->replaceIfUnchanged(
                    'inbound_mail',
                    self::SETTING_LAST_ALERT,
                    $stamp,
                    $last
                );
                $this->settings->clearCache();
            }

            return;
        }

        if (!$claimable) {
            $this->settingRepository?->updateValue('inbound_mail', self::SETTING_LAST_ALERT, $stamp);
        }
        $this->settings->clearCache();
    }
}
