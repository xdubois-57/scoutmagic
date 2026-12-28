<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Http\SafeRedirect;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerService;
use Core\Security\DecryptionException;
use Core\Security\Role;
use Core\ScoutYear\AuthorizationYears;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\RoleResolver;
use Core\Security\SsrfUrlValidator;
use Core\Security\StoredTargetVerdict;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Notification centre + Web Push (RFC 8030), Lot 2. dispatch() is the
 * spec-compliant, multi-recipient, type-validated entry point every
 * feature notification (calendar, gallery, mass_mail, and the newer core
 * types) goes through. notify() is the original, simpler Iteration 1
 * mechanism — kept unchanged in behavior (single account, no role/channel/
 * quiet-hours resolution) for the handful of Maintenance task handlers
 * (reset/restore/update) that ping the one admin who requested them and
 * aren't part of this lot's declared-type list; it writes under the
 * internal SYSTEM_TYPE_ID, never exposed on the preferences page.
 *
 * $roleResolver/$scoutYearService are optional: without them, dispatch()
 * skips its role_min re-check rather than reject every recipient — a
 * documented, deliberate degradation (§7.5 pattern) for callers that
 * construct this service without the full Core\Member/Security stack
 * (e.g. a narrow unit test), never the real composition root.
 *
 * $webPush is nullable for the same reason WebPush's own construction at
 * the composition root is wrapped in try/catch: an invalid VAPID config
 * must never take the rest of the site down. With it null, push delivery
 * is silently skipped (in-app/email notifications are unaffected).
 *
 * The email channel takes its Core\Notification\NotificationMailer as an
 * ARGUMENT to sendEmailsForNotifications() rather than a constructor
 * dependency: the mailer needs Twig, which `public/cron.php` has no
 * reason to build, and threading it through both composition roots is
 * exactly how `create_backup` once ended up registered in one entry point
 * and not the other (§8.17). The scheduled handler builds it, so web and
 * cron cannot drift.
 *
 * $mailerFactory is that same argument answered rather than reversed. An
 * immediate e-mail (NotificationType::$deliversImmediately, issue #296)
 * has no task handler to build a mailer for it, so one construction site
 * had to exist somewhere both entry points reach: Core\Notification\
 * NotificationMailerFactory is it, the handler asks it too, and nothing
 * builds a NotificationMailer anywhere else. Twig is still not built
 * until a message is actually rendered, which is what makes wiring this
 * into `public/cron.php` free.
 */
class NotificationService
{
    private const SYSTEM_TYPE_ID = 'core.system';
    private const DISCRETION_TITLE = 'Nouvelle notification';
    private const PUSH_BATCH_SIZE = 20;

    /**
     * How many notifications of one type one person may cause another to
     * receive in an hour (issue #1934). Every feature that notifies on a
     * gesture can be made to by repeating the gesture; this is the bound
     * they share, wide enough for a lively discussion. See dispatch(),
     * point 6.
     */
    public const HOURLY_CEILING_PER_SENDER = 50;

    /**
     * Refusals, with nothing delivered, from which a pass is said to have
     * been refused WIDELY (`push_refused_widely`). One phone that is off,
     * or two, is a device's problem; three devices turned away and none
     * reached is the sign of the site's own — renewed VAPID keys, a
     * subject the push service no longer accepts.
     */
    private const WIDE_REFUSAL_MINIMUM = 3;

    /**
     * Internal setting remembering why the push client was last said to be
     * unavailable (empty while it is), so the journal hears of it once per
     * change of state, not once per pass.
     */
    public const PUSH_CLIENT_STATE_SETTING = 'push_client_unavailable_state';
    /**
     * Devices one account may have registered for push at once (issue
     * #1529). A member has a few — a phone, a laptop, a tablet — and every
     * notification is one HTTPS request per device, sent one after the
     * other: without a ceiling, an account that registered hundreds of
     * slow addresses made each of its notifications cost hundreds of push
     * timeouts. Past it, subscribe() drops the oldest registration.
     */
    public const MAX_DEVICES_PER_ACCOUNT = 10;
    /**
     * Longest endpoint forgetDevice() takes. Real ones (FCM, Mozilla
     * autopush, Apple, WNS) stay well under 1 KiB.
     */
    private const MAX_ENDPOINT_LENGTH = 2048;

    /**
     * @var array<
     *     string,
     *     array<
     *         int,
     *         array{
     *             id: string,
     *             label: string,
     *             description: string,
     *             group: string,
     *             role_min: string,
     *             channels: array{in_app: string, push: string, email: string},
     *             default_on_role_min?: ?string
     *         }
     *     >
     * >
     */
    private array $moduleTypes = [];

    /** @var array<string, NotificationType>|null */
    private ?array $typeCache = null;

    /** Counts the pass in progress; null outside sendPushForNotifications() (notify() is not a pass). */
    private ?PushPassTally $passTally = null;

    /**
     * Class of the exception that stopped the push client being built, as
     * the composition root saw it — null when there was none (keys that
     * never existed or never validated).
     */
    private ?string $pushClientFailureClass = null;

    public function __construct(
        private NotificationRepository $notificationRepository,
        private PushSubscriptionRepository $pushSubscriptionRepository,
        private NotificationPreferenceRepository $preferenceRepository,
        private ?WebPush $webPush,
        private SettingService $settingService,
        private JournalService $journalService,
        private SchedulerService $schedulerService,
        private UserAccountRepository $userAccountRepository,
        private ?RoleResolver $roleResolver = null,
        private ?ScoutYearService $scoutYearService = null,
        /**
         * The years an access decision about a recipient may be taken in.
         * A dispatch has no session — it may well be running from the
         * real crontab — so nothing has resolved a year for the people it
         * is about, and the role_min re-check below asks over the set
         * (ARCHITECTURE.md §4 « Scout year »). Without it, an animateur
         * recruited for the year being prepared is filtered out of every
         * notification their new role entitles them to, which is exactly
         * the missed booking request the widening exists to prevent.
         *
         * Null falls back to the single date-computed year, which is what
         * this service did before — the documented degradation for a
         * narrow test that wires neither.
         */
        private ?AuthorizationYearService $authorizationYearService = null,
        /**
         * How an immediate e-mail gets its mailer, for the one kind of
         * type that cannot use the queue ({@see NotificationType::
         * $deliversImmediately}).
         *
         * A factory rather than a mailer: building one means building
         * Twig, and an ordinary request raises no alert at all, so
         * nothing should be constructed until a message actually has to
         * be rendered. See {@see NotificationMailerFactory} for why that
         * class exists rather than a fourth argument here.
         *
         * Null means "queue it anyway" — the same documented degradation
         * as $webPush and $roleResolver above, for a narrow test or an
         * entry point with no mail transport. Never the real composition
         * roots, and `Tests\Core\Notification\NotificationRoleWiringTest`
         * pins both of them.
         */
        private ?NotificationMailerFactory $mailerFactory = null
    ) {
    }

    /**
     * The composition root says why it could not build the push client, so
     * a pass that finds none can name the reason in the journal
     * (`push_client_unavailable`, issue #1496). Only the exception's CLASS
     * is kept: its message can carry a key.
     */
    public function setPushClientFailure(\Throwable $failure): void
    {
        $this->pushClientFailureClass = $failure::class;
    }

    /**
     * Registers a module's declared notification types (Core\Module\
     * ModuleManager::loadModule(), module.json "notifications" section).
     * Invalidates the type cache so a later getAllDeclaredTypes()/
     * findType() call picks them up.
     *
     * @param array<
     *     int,
     *     array{
     *         id: string,
     *         label: string,
     *         description: string,
     *         group: string,
     *         role_min: string,
     *         channels: array{in_app: string, push: string, email: string},
     *         default_on_role_min?: ?string
     *     }
     * > $notifications
     */
    public function registerModuleTypes(string $moduleId, array $notifications): void
    {
        $this->moduleTypes[$moduleId] = $notifications;
        $this->typeCache = null;
    }

    /**
     * Every declared type, core + all active modules — the single source
     * of truth for the preferences page and for dispatch()'s own
     * validation.
     *
     * @return NotificationType[]
     */
    public function getAllDeclaredTypes(): array
    {
        $this->buildTypeCache();

        return array_values($this->typeCache);
    }

    public function findType(string $typeId): ?NotificationType
    {
        $this->buildTypeCache();

        return $this->typeCache[$typeId] ?? null;
    }

    /**
     * One line per send, carrying how many ACCOUNTS it reached (issue
     * #1451): a line per recipient turned an announcement to 150 accounts
     * into 150 identical « Notification envoyée ». Accounts, not rows — a
     * parent notified for three children is one account. The count only,
     * never a name or an address; a send that reached nobody says nothing.
     */
    private function journalSent(string $typeId, int $accounts, ?int $actorUserAccountId): void
    {
        if ($accounts === 0) {
            return;
        }
        $this->journalService->log(
            'core',
            'notification_sent',
            'info',
            sprintf('Notification envoyée à %d compte(s)', $accounts),
            ['type_id' => $typeId, 'recipients' => $accounts],
            $actorUserAccountId
        );
    }

    /**
     * The spec-compliant multi-recipient send. Rejects an undeclared type
     * outright — same fail-safe spirit as a route with no role_min.
     *
     * 1. Re-checks $type->roleMin against each recipient's CURRENT role
     *    (never the role at whatever moment the caller built the list).
     * 2. Always creates a `notifications` row (the in-app centre), even
     *    for a recipient whose push/email channel is off — "the row is
     *    created and appears in their centre" holds regardless of channel.
     *    The one exception is a type that must leave the site ({@see
     *    NotificationType::$mustLeaveSite}, issue #1579): its row is shown
     *    in the centre only when the recipient's « Site » channel is on.
     * 3. Never pushes OR emails $actorUserAccountId — the row is still
     *    created, only the two outbound copies are skipped: nobody needs
     *    telling about the thing they just did.
     * 4. Never sends push synchronously here — grouped by their (quiet-
     *    hours-adjusted) target time and handed to SchedulerService, one
     *    `core/send_notifications` task per distinct target time.
     * 5. Never sends email synchronously here either, for the same reason
     *    (a section mailing is hundreds of SMTP round trips): the
     *    email-eligible ids go to one `core/send_notification_emails`
     *    task, with no delay. Quiet hours deliberately do NOT apply to
     *    email — they hold back what makes a device buzz *now*, and the
     *    setting is specified as a push behaviour (specifications.md
     *    §13.3); delaying a mail by up to nine hours would make a
     *    time-sensitive one useless without making anybody's night
     *    quieter.
     *
     * 6. Stops at {@see HOURLY_CEILING_PER_SENDER} rows an hour from one
     *    actor to one recipient for one type: past it that recipient gets
     *    nothing at all, and the journal says so once. Only for a send that
     *    names its actor, and never for a type about the site's own health
     *    ($deliversImmediately, $mustLeaveSite). **A caller acting for a
     *    person must therefore pass $actorUserAccountId**: without it the
     *    send counts as the site's own and is not bounded.
     *
     * **Points 4 and 5 have one exception, and it is declared by the type
     * rather than chosen at the call site** ({@see NotificationType::
     * $deliversImmediately}). The queue is drained by `public/cron.php`,
     * so a notification ABOUT the scheduler having stopped waits behind
     * the failure it reports — the e-mail arrives, if it arrives, once
     * somebody has already repaired the cron by hand (issue #296). Such a
     * type sends in this very call instead: {@see
     * sendEmailsForNotifications()} and {@see sendPushForNotifications()},
     * the same two methods the scheduled handlers call, with the same
     * claim-before-send and the same journal entry on a transport
     * failure. A send that fails is not retried here either, and for the
     * reason it is not retried there: a retry cannot tell "never left"
     * from "left, then the connection dropped", and the notification is
     * in the recipient's centre either way. What a FAILURE does not get
     * to do is take the rest of the batch with it — anything the send
     * never reached goes back to the queue ({@see deliverNow()}).
     *
     * Three limits, each deliberate. **Quiet hours still win**: a push
     * held back to the end of somebody's night is scheduled exactly as
     * before, because urgency is not a reason to overrule a setting whose
     * whole subject is what may wake somebody. **A mailer that cannot be
     * had falls back to the queue** rather than dropping the mail —
     * whether because no {@see NotificationMailerFactory} was wired (the
     * documented degradation) or because building one failed; nothing is
     * claimed at that point, so the next scheduler pass still sends it.
     * **And a throwing transport never reaches the caller**: this runs
     * inside whatever raised the alert, and an SMTP timeout must not turn
     * a page into a 500 or stop the remaining checks from being
     * evaluated.
     *
     * @param array<int, array{userAccountId: int, memberId: ?int}> $recipients
     * @param array{title: string, body: string, url?: ?string} $payload
     */
    public function dispatch(string $typeId, array $recipients, array $payload, ?int $actorUserAccountId = null): void
    {
        $type = $this->findType($typeId);
        if ($type === null) {
            throw new \InvalidArgumentException(
                "Undeclared notification type '{$typeId}' — every type must be declared in "
                    . "Core\\Notification\\NotificationRegistry or a module's module.json \"notifications\" section "
                    . "before it can be dispatched."
            );
        }

        $title = (string) $payload['title'];
        $body = (string) $payload['body'];
        $url = self::internalUrl(isset($payload['url']) ? (string) $payload['url'] : null);

        $authorizationYears = $this->authorizationYears();

        // A type that must leave the site counts a push only for an
        // account that has a device: one query for the whole send.
        $withDevice = $type->mustLeaveSite
            ? $this->pushSubscriptionRepository->findUserAccountIdsWithSubscription()
            : [];

        $since = new \DateTimeImmutable('-1 hour');
        $senderKeys = $this->senderKeys($type, $recipients, $actorUserAccountId);
        $alreadySent = $senderKeys === [] ? [] : $this->notificationRepository->countBySenderKeys(
            array_values($senderKeys),
            $since
        );
        $capped = 0;

        /** @var array<string, array{runAt: \DateTimeImmutable, ids: int[]}> $pushBuckets */
        $pushBuckets = [];
        /** @var int[] $emailIds */
        $emailIds = [];
        /** @var array<int, true> $reached accounts that got a row, by id */
        $reached = [];

        // Journaled after the loop, as one line, but a recipient that
        // throws half-way leaves the rows already written in place (no
        // transaction): those are still journaled, the rest never was.
        try {
            foreach ($recipients as $recipient) {
                $userAccountId = (int) $recipient['userAccountId'];
                $memberId = isset($recipient['memberId'])
                    ? (int) $recipient['memberId']
                    : null;
                // Decided on what was sent BEFORE this dispatch, so a parent
                // of three children gets the three rows of one send or none.
                $senderKey = $senderKeys[$userAccountId] ?? null;
                if ($senderKey !== null && ($alreadySent[$senderKey] ?? 0) >= self::HOURLY_CEILING_PER_SENDER) {
                    $capped++;
                    continue;
                }

                // One role resolution per recipient, used twice: the role_min
                // re-check below and, further down, whether a type declaring
                // default_on_role_min counts this recipient as one of the
                // audiences its "default_on" channels are on for.
                // Fetched once, whatever this service was built with: whether
                // the account is still active, whether it has an address for a
                // type that must leave the site, and the role resolution below
                // all read it.
                $account = $this->findAccountSafely($userAccountId);
                // A deactivated account (issue #1537) cannot pass the login
                // gate, and gets nothing: no row, no push, no e-mail. The
                // super-admin shortcut of RoleResolver does not read is_active,
                // so the role check below would have let one through.
                if ($account !== null && !$account->isActive) {
                    continue;
                }
                // And an account that would no longer pass the login gate
                // (issue #1915): its address was removed from the record, or
                // its family left the unit. Nothing is written, and the push
                // devices it left behind are removed there and then.
                if ($account !== null && $this->isShutOut($account, $authorizationYears)) {
                    $this->removeDevicesOfShutOutAccountSafely($userAccountId);
                    continue;
                }
                $role = $this->resolveRole($userAccountId, $authorizationYears, $account);
                if (!$this->isRoleAllowed($role, $type->roleMin)) {
                    continue;
                }

                // Unknown role — the documented degradation for a service
                // built without RoleResolver/ScoutYearService. It already
                // means "skip the role_min check" rather than "reject
                // everybody", so per-role defaults follow the same reading and
                // apply as declared.
                $defaultsOn = $role === null || $type->defaultsOnForRole($role);
                $isActor = $actorUserAccountId !== null && $userAccountId === $actorUserAccountId;

                // A type that must leave the site (issue #1579) writes its
                // centre row only when « Site » is on; with it off, the row
                // still exists to carry the push and the e-mail, hidden from
                // the centre — and when neither can actually arrive (no
                // device, no address), nothing is written: a hidden row with
                // nothing to carry would be an alert that pretends it left.
                // Every other type keeps point 2 above exactly as it was.
                $preference = null;
                $preferenceLoaded = false;
                $shownInCentre = true;
                if ($type->mustLeaveSite) {
                    $preference = $this->preferenceRepository->find($userAccountId, $type->id);
                    $preferenceLoaded = true;
                    $shownInCentre = $this->resolveChannel($type, 'in_app', $preference, $defaultsOn);
                    $leaves = !$isActor
                        && $this->outboundPathOpen($type, $account, $preference, $defaultsOn, $withDevice);
                    if (!$shownInCentre && !$leaves) {
                        continue;
                    }
                }

                $notificationId = $this->notificationRepository->create(
                    $userAccountId,
                    $memberId,
                    $typeId,
                    $title,
                    $body,
                    $url,
                    $shownInCentre,
                    $senderKey
                );

                // Counted again behind the row just written: gestures sent
                // together all read the same count above, and would all pass.
                // On the first row of this send only, whose siblings share
                // its fate.
                if ($senderKey !== null && !isset($reached[$userAccountId])) {
                    $before = $this->notificationRepository->countSentBefore($senderKey, $notificationId, $since);
                    if ($before >= self::HOURLY_CEILING_PER_SENDER) {
                        $this->notificationRepository->deleteById($notificationId);
                        $alreadySent[$senderKey] = $before;
                        $capped++;
                        continue;
                    }
                }

                $reached[$userAccountId] = true;

                // The actor never gets a push or an email for their own
                // action — the row above still exists, only the outbound
                // copies are skipped.
                if ($isActor) {
                    continue;
                }

                // One lookup, both channels — see resolveChannel().
                if (!$preferenceLoaded) {
                    $preference = $this->preferenceRepository->find($userAccountId, $type->id);
                }

                if ($this->resolveChannel($type, 'push', $preference, $defaultsOn)) {
                    $runAt = $this->resolvePushRunAt($userAccountId);
                    $bucketKey = $runAt->format('YmdHi');
                    $pushBuckets[$bucketKey]['runAt'] ??= $runAt;
                    $pushBuckets[$bucketKey]['ids'][] = $notificationId;
                }

                if ($this->resolveChannel($type, 'email', $preference, $defaultsOn)) {
                    $emailIds[] = $notificationId;
                }
            }
        } catch (\Throwable $e) {
            try {
                $this->journalSent($typeId, count($reached), $actorUserAccountId);
            } catch (\Throwable) {
                // The send's own failure is what the caller must see.
            }
            throw $e;
        }

        $this->journalSent($typeId, count($reached), $actorUserAccountId);
        if ($capped > 0 && $actorUserAccountId !== null) {
            $this->journalCapped($typeId, $actorUserAccountId);
        }

        foreach ($pushBuckets as $bucket) {
            $delaySeconds = max(0, $bucket['runAt']->getTimestamp() - time());

            // Due now AND declared immediate AND there is something to
            // send with. A bucket held back by quiet hours keeps its
            // scheduled task whatever the type says — see the docblock.
            //
            // The null check is the push twin of {@see
            // immediateMailer()} returning null, and it has to be HERE
            // rather than deeper: `sendPushForNotifications()` counts
            // every id as attempted before `pushToAccount()` finds
            // there is no WebPush to hand them to, so the batch would
            // come back "all attempted", nothing would be rescheduled,
            // and the alert's push would be gone with nothing said. A
            // composition root sets this to null on a VAPID
            // configuration it could not load (`vapid_construction_failed`
            // in `public/index.php`), which is a real state on exactly
            // the installation least able to notice.
            if ($type->deliversImmediately && $delaySeconds === 0 && $this->webPush !== null) {
                $this->deliverNow(
                    $typeId,
                    'send_notifications',
                    $bucket['ids'],
                    fn (): array => $this->sendPushForNotifications(
                        $bucket['ids'],
                        static fn (): bool => true
                    )->attempted
                );
                continue;
            }

            $this->schedulerService->scheduleAfter(
                'core',
                'send_notifications',
                $delaySeconds,
                ['notification_ids' => $bucket['ids']]
            );
        }

        if ($emailIds === []) {
            return;
        }

        $mailer = $type->deliversImmediately ? $this->immediateMailer($typeId) : null;
        if ($mailer !== null) {
            $this->deliverNow(
                $typeId,
                'send_notification_emails',
                $emailIds,
                fn (): array => $this->sendEmailsForNotifications($emailIds, static fn (): bool => true, $mailer)
            );

            return;
        }

        $this->schedulerService->scheduleAfter(
            'core',
            'send_notification_emails',
            0,
            ['notification_ids' => $emailIds]
        );
    }

    /**
     * The fingerprint each recipient's row will carry, by account; empty for
     * a send no ceiling applies to.
     *
     * @param array<int, array{userAccountId: int, memberId: ?int}> $recipients
     * @return array<int, string>
     */
    private function senderKeys(NotificationType $type, array $recipients, ?int $actorUserAccountId): array
    {
        if ($actorUserAccountId === null || $type->deliversImmediately || $type->mustLeaveSite) {
            return [];
        }

        $keys = [];
        foreach ($recipients as $recipient) {
            $userAccountId = (int) $recipient['userAccountId'];
            $keys[$userAccountId] ??= $this->notificationRepository->senderKey(
                $actorUserAccountId,
                $type->id,
                $userAccountId
            );
        }

        return $keys;
    }

    /**
     * One line an hour per sender: a line per refused send would
     * only move the flood into the journal. A journal that cannot write
     * takes nothing with it.
     */
    private function journalCapped(string $typeId, int $actorUserAccountId): void
    {
        try {
            $anHourAgo = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
            if (
                $this->journalService->countForAccountSince(
                    'core',
                    'notification_capped',
                    $actorUserAccountId,
                    $anHourAgo
                ) > 0
            ) {
                return;
            }
            $this->journalService->log(
                'core',
                'notification_capped',
                'warning',
                'Notifications ignorées : trop d\'envois d\'une même personne en une heure',
                ['type_id' => $typeId, 'ceiling' => self::HOURLY_CEILING_PER_SENDER],
                $actorUserAccountId
            );
        } catch (\Throwable) {
            // The rows already written still have their push and e-mail to queue.
        }
    }

    /**
     * The mailer for an immediate send, or null to queue instead.
     *
     * Built HERE rather than inside {@see deliverNow()}, and the
     * difference is what happens when the construction itself fails —
     * Twig with a cache directory it cannot write, on the full disk
     * another one of these alerts is about. Nothing has been claimed at
     * that point, so falling back to the queue loses nothing and the mail
     * goes out on the next scheduler pass. Once a row is claimed that
     * fallback no longer exists, which is why the two are not one
     * try/catch.
     */
    private function immediateMailer(string $typeId): ?NotificationMailer
    {
        if ($this->mailerFactory === null) {
            return null;
        }

        try {
            return $this->mailerFactory->create();
        } catch (\Throwable $e) {
            $this->journalDeliveryFailure($typeId, $e);

            return null;
        }
    }

    /**
     * Writes the failure down, and does not make a second failure of it.
     *
     * `JournalRepository::insert()` rethrows a storage failure whenever
     * the entry carries no user id — which both callers here do, since
     * nobody asked for an operational alert. So the one line meant to
     * record that a delivery failed could itself throw, out of a catch
     * block whose whole promise is that nothing escapes it, and take the
     * requeue in {@see deliverNow()} with it on the way past.
     *
     * The failures this runs inside come in pairs often enough for that
     * to matter rather than being a theoretical worry: a database that
     * has gone away mid-request is also a database the journal cannot
     * write to. Losing the note is the cheapest thing to lose at that
     * point; losing the reschedule is not.
     */
    private function journalDeliveryFailure(string $typeId, \Throwable $failure): void
    {
        try {
            $this->journalService->log(
                'core',
                'notification_immediate_delivery_failed',
                'warning',
                'Envoi immédiat d\'une notification impossible',
                ['type_id' => $typeId, 'error' => $failure->getMessage()],
                null
            );
        } catch (\Throwable) {
            // Nowhere left to report it: the journal IS the reporting.
        }
    }

    /**
     * Runs one immediate delivery, never lets it reach the caller, and
     * hands whatever it did not attempt back to the queue.
     *
     * An immediate send happens inside whatever raised the alert — an
     * ordinary web request, past `send()` and `session_write_close()`
     * (`Core\Alert\RequestBoundChecks`), or a scheduler pass running the
     * other checks. A mail transport that times out, a push library that
     * throws on a malformed subscription, a Twig template that cannot be
     * rendered because `storage/` filled up: each is a real possibility
     * and none of them may become a 500 on somebody's page, or stop the
     * checks that have not run yet ({@see \Core\Alert\
     * OperationalAlertService::run()} makes the same promise about a
     * check that throws).
     *
     * **Swallowing the throwable is not the same as swallowing the
     * batch**, and that distinction is the whole of this method. A
     * throw aborts the loop inside the send, so every id after it was
     * never even looked at: dropping them would make an alert with two
     * recipients reach one and lose the other, silently and for good.
     * `Task\SendNotificationEmailsHandler` has always rescheduled the
     * remainder its time budget cut short; this reschedules the remainder
     * a failure cut short, which is the same promise for the same reason.
     *
     * **What comes back is all or nothing, and that is worth being exact
     * about.** PHP does not partially apply an assignment, so a send that
     * throws leaves `$attempted` empty however far it had got, and the
     * budget closure passed from `dispatch()` is always true, so a send
     * that returns has attempted everything. The reschedule is therefore
     * the WHOLE batch or none of it — never the partial remainder the
     * ids would suggest.
     *
     * For e-mail that is exactly right: `claimForEmail()` skips the rows
     * already stamped, so a rescheduled batch resends nothing and the
     * recipients the failure never reached still get their message. For
     * push it means a device can receive the alert twice — if the throw
     * came from the bookkeeping `pushToAccount()` does after the
     * network round trip, the delivered ids go round again. That is the
     * trade this codebase already takes, and it takes it in this
     * direction: a duplicate push replaces its predecessor in the tray
     * (ARCHITECTURE.md §8.24, which is why push has no claim at all),
     * while an alert about the site's own health that nobody resends is
     * simply gone.
     *
     * The `array_diff` is kept rather than reduced to that either/or: it
     * states the rule the ids obey rather than the arithmetic of today's
     * two callers, and a send given a real budget would fall out of it
     * correctly.
     *
     * @param int[] $ids every id this delivery was given
     * @param \Closure(): int[] $send returns the ids it took on, in order
     */
    private function deliverNow(string $typeId, string $taskKey, array $ids, \Closure $send): void
    {
        $attempted = [];

        try {
            $attempted = $send();
        } catch (\Throwable $e) {
            $this->journalDeliveryFailure($typeId, $e);
        }

        $remaining = array_values(array_diff($ids, $attempted));
        if ($remaining === []) {
            return;
        }

        $this->schedulerService->scheduleAfter('core', $taskKey, 0, ['notification_ids' => $remaining]);
    }

    /**
     * Iteration-1 direct send: one account, no type/role/channel/quiet-
     * hours resolution, immediate. See class docblock for why this stays
     * separate from dispatch().
     */
    public function notify(int $userAccountId, string $title, string $body, ?string $url = null): void
    {
        $url = self::internalUrl($url);
        $notificationId = $this->notificationRepository->create(
            $userAccountId,
            null,
            self::SYSTEM_TYPE_ID,
            $title,
            $body,
            $url
        );

        $record = new NotificationRecord(
            id: $notificationId,
            userAccountId: $userAccountId,
            memberId: null,
            typeId: self::SYSTEM_TYPE_ID,
            title: $title,
            body: $body,
            url: $url,
            readAt: null,
            createdAt: (new \DateTimeImmutable())->format('Y-m-d H:i:s')
        );

        $this->pushToAccount($record, static fn (): bool => true, null);
    }

    /**
     * Called by Core\Notification\Task\SendNotificationsHandler for a
     * batch of notification ids whose push channel was resolved eligible
     * at dispatch() time. $shouldContinue is the handler's time-budget
     * check, polled before each notification AND between two devices of
     * the same account (issue #1529).
     *
     * Every device is its own HTTPS request: Minishlink\WebPush\WebPush::
     * flush() sends them one after the other (only flushPooled() is
     * concurrent, and it needs an async client this installation does not
     * ship). A budget polled only between notifications therefore bounded
     * nothing for an account with many slow devices — each one waits for
     * the push client's own timeout. Polled between devices, a run
     * overshoots its budget by at most one device's request.
     *
     * A notification the budget cut off between two of its devices is not
     * in the result's $attempted; its $unsentDevices entry names the
     * devices it still owes, and the handler reschedules it for exactly
     * those. $onlyDevices is that list coming back: a notification listed
     * in it is sent to those of its account's devices only.
     *
     * @param int[] $notificationIds
     * @param array<int, OwedDevices> $onlyDevices notification id => the
     *        devices it is still owed to
     */
    public function sendPushForNotifications(
        array $notificationIds,
        \Closure $shouldContinue,
        array $onlyDevices = []
    ): PushSendProgress {
        $attempted = [];

        $this->noteWhetherThePushClientIsAvailable();

        $tally = new PushPassTally();
        $this->passTally = $tally;
        try {
            foreach ($notificationIds as $notificationId) {
                if (!$shouldContinue()) {
                    break;
                }

                $record = $this->notificationRepository->findById($notificationId);
                if ($record !== null) {
                    $unsent = $this->pushToAccount($record, $shouldContinue, $onlyDevices[$notificationId] ?? null);
                    if ($unsent !== null) {
                        return new PushSendProgress($attempted, [$notificationId => $unsent]);
                    }
                }
                $attempted[] = $notificationId;
            }

            return new PushSendProgress($attempted);
        } finally {
            $this->passTally = null;
            $this->journalPushPass($tally);
        }
    }

    /**
     * One line for the pass, not one per device (issue #1496): how many
     * devices were reached, how many turned the push away and how many
     * subscriptions it cost. Only a pass that had something to send says
     * anything, so an idle cron leaves the journal alone.
     *
     * A second, louder line when the refusals are WIDESPREAD — nothing
     * delivered and several devices turned away — because that is the
     * signature of a problem with the site (VAPID keys renewed, a rejected
     * subject) rather than with a phone, and five more such passes delete
     * every family's subscription. No endpoint, no device id.
     *
     * Never fatal: the pass has already done its work.
     */
    private function journalPushPass(PushPassTally $tally): void
    {
        if ($tally->isEmpty()) {
            return;
        }

        try {
            $this->journalService->log(
                'core',
                'push_pass_summary',
                'info',
                sprintf(
                    'Notifications push : %d appareil(s) joint(s), %d refus, %d abonnement(s) retiré(s)',
                    $tally->deliveredCount(),
                    $tally->refusedCount(),
                    $tally->removedCount()
                ),
                [
                    'delivered' => $tally->deliveredCount(),
                    'refused' => $tally->refusedCount(),
                    'subscriptions_removed' => $tally->removedCount(),
                ]
            );

            if ($tally->deliveredCount() === 0 && $tally->refusedCount() >= self::WIDE_REFUSAL_MINIMUM) {
                $this->journalService->log(
                    'core',
                    'push_refused_widely',
                    'warning',
                    'Notifications push : le service push a refusé tous les envois de cette passe — '
                        . 'vérifiez la configuration push du site',
                    [
                        'refused' => $tally->refusedCount(),
                        'attempted' => $tally->attempted(),
                        'status' => $tally->dominantStatus(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            error_log('Push pass summary skipped: ' . $e->getMessage());
        }
    }

    /**
     * Says to the journal, once per change of state, that this pass has no
     * push client to send with (`push_client_unavailable`, issue #1496).
     *
     * pushToAccount() hands back without a word when there is no client —
     * a VAPID configuration the composition root could not load — and
     * sendPushForNotifications() counts the ids as attempted, so the push
     * of every notification vanished with nothing said. The reason last
     * said is remembered in an internal setting, swapped atomically, so
     * ten passes with the same broken client write one line, a different
     * reason writes another, and a client that works again clears it (the
     * next breakage is then said afresh).
     *
     * Never fatal: it is bookkeeping for the journal.
     */
    private function noteWhetherThePushClientIsAvailable(): void
    {
        try {
            $this->settingService->register(
                self::PUSH_CLIENT_STATE_SETTING,
                '',
                'text',
                'Dernier motif d\'indisponibilité du client push',
                'Motif pour lequel le journal a dit que le client d\'envoi push est indisponible, vide quand il '
                    . 'fonctionne. Géré automatiquement.',
                null,
                null,
                null,
                false,
                291
            );

            $remembered = (string) $this->settingService->get(self::PUSH_CLIENT_STATE_SETTING, null, '');
            $current = $this->webPush === null ? ($this->pushClientFailureClass ?? 'not_configured') : '';
            if ($remembered === $current) {
                return;
            }
            if (!$this->settingService->replaceIfUnchanged(self::PUSH_CLIENT_STATE_SETTING, $remembered, $current)) {
                return;
            }
            if ($current === '') {
                return;
            }

            try {
                $this->journalService->log(
                    'core',
                    'push_client_unavailable',
                    'warning',
                    'Notifications push non envoyées : le client d\'envoi push n\'a pas pu être construit '
                        . '(configuration VAPID absente ou invalide)',
                    ['error_class' => $current]
                );
            } catch (\Throwable $failure) {
                // The marker says « already journaled »: keep it only when
                // the line is stored, or the next pass would skip it for
                // good. No transaction spans the two writes, so the marker
                // is put back by hand.
                $this->settingService->replaceIfUnchanged(self::PUSH_CLIENT_STATE_SETTING, $current, $remembered);
                throw $failure;
            }
        } catch (\Throwable $e) {
            error_log('Push client state skipped: ' . $e->getMessage());
        }
    }

    /**
     * Called by Core\Notification\Task\SendNotificationEmailsHandler for
     * a batch of notification ids whose email channel was resolved
     * eligible at dispatch() time. Same contract as
     * sendPushForNotifications(): $shouldContinue is the handler's time
     * budget, and the return value is the ids actually taken on, so the
     * handler can reschedule the remainder.
     *
     * Unlike push, every send here is a network round trip of its own —
     * there is no batching transport to flush — so the budget is polled
     * per message rather than per queue.
     *
     * Each id is CLAIMED before it is rendered
     * (NotificationRepository::claimForEmail()): a row already stamped is
     * silently skipped, which is what makes a re-run, or two overlapping
     * scheduler runs, incapable of mailing anybody twice. A transport
     * failure is journaled and NOT retried, deliberately — a retry cannot
     * tell "never left" from "left, then the connection dropped", and the
     * notification is in the recipient's centre either way.
     *
     * @param int[] $notificationIds
     * @param NotificationMailer $mailer built by the caller — see the
     *        class docblock for why it is not a constructor dependency
     * @return int[] ids taken on, in order
     */
    public function sendEmailsForNotifications(
        array $notificationIds,
        \Closure $shouldContinue,
        NotificationMailer $mailer
    ): array {
        $attempted = [];

        foreach ($notificationIds as $notificationId) {
            if (!$shouldContinue()) {
                break;
            }
            $attempted[] = $notificationId;

            if (!$this->notificationRepository->claimForEmail($notificationId)) {
                continue;
            }

            $record = $this->notificationRepository->findById($notificationId);
            if ($record === null) {
                continue;
            }

            $account = $this->findAccountSafely($record->userAccountId);
            $to = trim((string) $account?->email);
            if ($account === null || $to === '') {
                $this->notificationRepository->releaseEmailClaim($notificationId);
                continue;
            }

            if (!$mailer->send(
                $record,
                $to,
                $account->notificationDiscretion,
                $this->findType($record->typeId)?->group
            )) {
                // The address itself never reaches the journal
                // (SECURITY.md §11) — the type and the row id are enough
                // to find the send again.
                $this->journalService->log(
                    'core',
                    'notification_email_failed',
                    'error',
                    "Échec de l'envoi d'une notification par email",
                    ['notification_id' => $notificationId, 'type_id' => $record->typeId],
                    null
                );
            }
        }

        return $attempted;
    }

    /**
     * Registers a device for push notifications. Idempotent: re-
     * subscribing the same endpoint (e.g. the browser rotated its keys)
     * replaces the previous row rather than duplicating it.
     *
     * One endpoint is one account (issue #1123): every row for this
     * endpoint is removed first, whichever account holds it. A device a
     * second person subscribes on stops receiving the first person's
     * notifications at that moment, rather than receiving both.
     *
     * At most MAX_DEVICES_PER_ACCOUNT devices per account (issue #1529):
     * past it the OLDEST registrations are removed, never the new one, so
     * a new phone always works. The trim runs after the insert and keeps
     * the newest rows by id — see PushSubscriptionRepository::
     * deleteAllButNewest() for why two concurrent subscriptions still end
     * at the cap without a lock.
     */
    public function subscribe(
        int $userAccountId,
        string $endpoint,
        string $authKey,
        string $p256dhKey,
        ?string $deviceLabel = null
    ): void
    {
        $this->pushSubscriptionRepository->deleteAllByEndpoint($endpoint);
        $this->pushSubscriptionRepository->create($userAccountId, $endpoint, $authKey, $p256dhKey, $deviceLabel);
        $this->pushSubscriptionRepository->deleteAllButNewest($userAccountId, self::MAX_DEVICES_PER_ACCOUNT);
    }

    public function unsubscribe(int $userAccountId, string $endpoint): void
    {
        $this->pushSubscriptionRepository->deleteByEndpoint($userAccountId, $endpoint);
    }

    /**
     * Forgets the device a logout came from (issue #1123), whatever
     * account it is registered for — the browser has just been asked to
     * unsubscribe it (public/assets/js/push-logout.js), and what the
     * server still holds would otherwise keep sending to it.
     *
     * The endpoint comes from a form field and is only ever turned into a
     * blind index, never fetched, so it is checked for shape only (no DNS
     * lookup on a logout): an absolute https URL with a host, of bounded
     * length. Anything else is ignored.
     *
     * @return bool whether the endpoint was plausible and looked up
     */
    public function forgetDevice(string $endpoint): bool
    {
        if (!self::isPlausibleEndpoint($endpoint)) {
            return false;
        }

        $this->pushSubscriptionRepository->deleteAllByEndpoint($endpoint);

        return true;
    }

    /**
     * Whether a string has the shape of a Web Push endpoint. A shape
     * check, not the SSRF check a stored endpoint goes through
     * (PushSubscriptionController::subscribe()).
     */
    public static function isPlausibleEndpoint(string $endpoint): bool
    {
        if ($endpoint === '' || strlen($endpoint) > self::MAX_ENDPOINT_LENGTH) {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7f]/', $endpoint) === 1 || !str_starts_with($endpoint, 'https://')) {
            return false;
        }
        $host = parse_url($endpoint, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    /**
     * Removes every device registered for this account, as opposed to
     * unsubscribe() which drops a single device. « Déconnecter partout »
     * and a password reset call it, through Core\Security\
     * AccountAccessRevoker (issue #1531): a registered endpoint receives
     * the title and excerpt of every notification, and one that is not a
     * browser never checks whose session it belongs to (SECURITY.md §19).
     *
     * @return int how many devices were removed
     */
    public function unsubscribeAll(int $userAccountId): int
    {
        return $this->pushSubscriptionRepository->deleteAllForUser($userAccountId);
    }

    /**
     * Whether this account already has $endpoint registered — what tells
     * a new notification device, which its holder is alerted about, from
     * the same browser registering again (issue #1531).
     */
    public function isRegisteredDevice(int $userAccountId, string $endpoint): bool
    {
        return $this->pushSubscriptionRepository->findByEndpoint($userAccountId, $endpoint) !== null;
    }

    /**
     * The account's notification devices as « Mon compte » lists them
     * (issue #1531), newest first: an id, the label derived from the
     * browser when it registered, and when. Never the endpoint or the
     * keys — the endpoint is a capability. Only its SHA-256, so the page can
     * tell whether THIS browser's subscription is one of them
     * (push-notifications.js hashes its own endpoint and compares) without
     * the server holding a second lookup key or the page holding anybody's
     * address: an endpoint carries far too much randomness for its hash to
     * be reversed.
     *
     * @return list<array{
     *     id: int, label: string, created_at: string, last_success_at: ?string, endpoint_sha256: string
     * }>
     */
    public function devicesOf(int $userAccountId): array
    {
        $devices = [];
        foreach ($this->pushSubscriptionRepository->findByUserAccountId($userAccountId) as $subscription) {
            $devices[] = [
                'id' => $subscription->id,
                'label' => $subscription->deviceLabel ?? '',
                'created_at' => $subscription->createdAt,
                'last_success_at' => $subscription->lastSuccessAt,
                'endpoint_sha256' => hash('sha256', $subscription->endpoint),
            ];
        }
        usort($devices, static fn(array $a, array $b): int => $b['id'] <=> $a['id']);

        return $devices;
    }

    /**
     * Removes one of the account's own devices by its id (the « Retirer »
     * button of « Mon compte »). An id that is not this account's removes
     * nothing.
     *
     * Journaled as `push_subscription_deleted`, the key the browser's own
     * unsubscribe writes (PushSubscriptionController::unsubscribe()), with
     * where it came from and the row's id — never the endpoint.
     *
     * @return bool whether a device was removed
     */
    public function removeDevice(int $userAccountId, int $subscriptionId): bool
    {
        $subscription = $this->pushSubscriptionRepository->findById($subscriptionId);
        if ($subscription === null || $subscription->userAccountId !== $userAccountId) {
            return false;
        }

        $this->pushSubscriptionRepository->delete($subscriptionId);

        $this->journalService->log(
            'core',
            'push_subscription_deleted',
            'info',
            'Appareil de notification retiré depuis « Mon compte »',
            ['source' => 'account_page', 'push_subscription_id' => $subscriptionId],
            $userAccountId
        );

        return true;
    }

    /**
     * Resolves (in_app/push/email) → bool for one account/type — member
     * preference override else the type's own declared default. A locked
     * channel ("on"/"off") ignores any preference row entirely.
     */
    public function channelEnabled(
        int $userAccountId,
        NotificationType $type,
        string $channel,
        ?Role $role = null
    ): bool
    {
        if ($type->isChannelLocked($channel)) {
            return $type->channels[$channel] === 'on';
        }

        $role ??= $this->resolveRole($userAccountId, $this->authorizationYears());

        return $this->resolveChannel(
            $type,
            $channel,
            $this->preferenceRepository->find($userAccountId, $type->id),
            $role === null || $type->defaultsOnForRole($role)
        );
    }

    /**
     * channelEnabled() without the lookup — for a caller that already has
     * the recipient's preference row in hand.
     *
     * dispatch() asks about two channels per recipient, and the public
     * method fetches the same row for each: on a section-wide send that is
     * one wasted query per member, every send. This is the one place that
     * matters enough to hand the row in instead.
     */
    private function resolveChannel(
        NotificationType $type,
        string $channel,
        ?NotificationPreference $preference,
        bool $defaultsOn = true
    ): bool {
        if ($type->isChannelLocked($channel)) {
            return $type->channels[$channel] === 'on';
        }

        $override = match ($channel) {
            'in_app' => $preference?->inApp,
            'push' => $preference?->push,
            'email' => $preference?->email,
            default => null,
        };

        return $override ?? $type->defaultEnabled($channel, $defaultsOn);
    }

    /**
     * Effective quiet-hours window for an account — its own override if
     * both start/end are set, else the global SettingService default.
     *
     * @return array{0: string, 1: string} [start, end] as "HH:MM"
     */
    public function resolveQuietHours(int $userAccountId): array
    {
        $account = $this->findAccountSafely($userAccountId);
        if ($account !== null && $account->quietHoursStart !== null && $account->quietHoursEnd !== null) {
            return [substr($account->quietHoursStart, 0, 5), substr($account->quietHoursEnd, 0, 5)];
        }

        $start = (string) ($this->settingService->get('notifications_quiet_hours_start') ?: '22:00');
        $end = (string) ($this->settingService->get('notifications_quiet_hours_end') ?: '07:00');

        return [$start, $end];
    }

    /**
     * "Now" if outside the account's quiet-hours window, else the exact
     * instant the window ends (today's if still ahead, tomorrow's if the
     * window wraps past midnight and already has). Computed server-side,
     * per the module spec — never trusts a client-supplied time.
     */
    public function resolvePushRunAt(int $userAccountId): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable();
        [$start, $end] = $this->resolveQuietHours($userAccountId);

        if (!$this->isWithinQuietHours($now, $start, $end)) {
            return $now;
        }

        return $this->quietHoursEndInstant($now, $end);
    }

    private function isWithinQuietHours(\DateTimeImmutable $now, string $start, string $end): bool
    {
        $nowMinutes = ((int) $now->format('H')) * 60 + (int) $now->format('i');
        $startMinutes = $this->minutesFromHm($start);
        $endMinutes = $this->minutesFromHm($end);

        if ($startMinutes === $endMinutes) {
            return false; // zero-width window — treated as disabled
        }

        if ($startMinutes < $endMinutes) {
            // Same-day window, e.g. 09:00–17:00.
            return $nowMinutes >= $startMinutes && $nowMinutes < $endMinutes;
        }

        // Overnight window, e.g. 22:00–07:00.
        return $nowMinutes >= $startMinutes || $nowMinutes < $endMinutes;
    }

    private function quietHoursEndInstant(\DateTimeImmutable $now, string $end): \DateTimeImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $end));
        $todayEnd = $now->setTime($hour, $minute, 0);

        // now is inside the window and past today's clock-time instant of
        // "end" only when the window wraps past midnight (e.g. now=23:00,
        // end=07:00) — the real target is tomorrow's occurrence.
        return $todayEnd <= $now ? $todayEnd->modify('+1 day') : $todayEnd;
    }

    private function minutesFromHm(string $hm): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $hm));

        return $hour * 60 + $minute;
    }

    /**
     * `UserAccountRepository::findById()` decrypts the account's email on
     * every call — a single corrupted or key-mismatched row (e.g. an
     * account whose data predates a master key rotation) must never take
     * down an entire dispatch() to potentially hundreds of other, healthy
     * recipients. Treated the same as "account not found": the affected
     * recipient is silently skipped for this send, and the failure is
     * journaled once so it stays discoverable rather than swallowed.
     */
    private function findAccountSafely(int $userAccountId): ?UserAccount
    {
        try {
            return $this->userAccountRepository->findById($userAccountId);
        } catch (DecryptionException $e) {
            $this->journalService->log(
                'core',
                'notification_account_decrypt_failed',
                'security',
                'Compte illisible ignoré lors d\'un envoi de notification',
                ['user_account_id' => $userAccountId, 'error' => $e->getMessage()],
                null
            );

            return null;
        }
    }

    /**
     * Whether this account would be refused at the login page (issue #1915):
     * the same question SessionRevalidator asks of an open session. False
     * when this service was built without role resolution, like
     * resolveRole()'s « no role information ».
     */
    private function isShutOut(UserAccount $account, ?AuthorizationYears $years): bool
    {
        return $this->roleResolver !== null
            && $years !== null
            && !$this->roleResolver->isEmailAuthorizedToLoginAcrossYears($account->email, $years);
    }

    /**
     * @param list<int> $userAccountIds
     * @return int how many devices went
     */
    private function removeDevicesOfShutOutAccounts(array $userAccountIds): int
    {
        $removed = 0;
        $accounts = [];
        foreach ($userAccountIds as $userAccountId) {
            $count = $this->pushSubscriptionRepository->deleteAllForUser($userAccountId);
            if ($count > 0) {
                $removed += $count;
                $accounts[] = $userAccountId;
            }
        }
        if ($removed > 0) {
            $this->journalService->log(
                'core',
                'push_devices_removed_no_access',
                'security',
                'Appareils de notification retirés de comptes qui ne peuvent plus se connecter',
                ['user_account_ids' => $accounts, 'push_devices_removed' => $removed],
                null
            );
        }

        return $removed;
    }

    /**
     * The same, during a dispatch: a failure to clean up one refused account
     * must not stop the others receiving. The daily task takes it up again.
     */
    private function removeDevicesOfShutOutAccountSafely(int $userAccountId): void
    {
        try {
            $this->removeDevicesOfShutOutAccounts([$userAccountId]);
        } catch (\Throwable $error) {
            try {
                $this->journalService->log(
                    'core',
                    'push_devices_removal_failed',
                    'warning',
                    'Appareils de notification d\'un compte sans accès non retirés',
                    ['user_account_id' => $userAccountId, 'error_class' => $error::class],
                    null
                );
            } catch (\Throwable) {
                // Nothing left to report it to; the dispatch goes on.
            }
        }
    }

    /**
     * The push devices of every account that can no longer sign in (issue
     * #1915), removed — the daily task that also clears the ones already
     * orphaned before it existed.
     *
     * @return int how many devices went
     */
    public function pruneDevicesOfShutOutAccounts(): int
    {
        $years = $this->authorizationYears();
        $removed = 0;
        foreach (array_keys($this->pushSubscriptionRepository->findUserAccountIdsWithSubscription()) as $id) {
            $account = $this->findAccountSafely($id);
            if ($account !== null && $this->isShutOut($account, $years)) {
                // Removed there and then: an account whose access is restored
                // later in the sweep is never deleted on an old answer.
                $removed += $this->removeDevicesOfShutOutAccounts([$id]);
            }
        }

        return $removed;
    }

    /**
     * The account's current role, or null when this service was built
     * without RoleResolver/ScoutYearService (the documented narrow-test
     * degradation — see the class docblock) or when the account itself is
     * gone. Callers read null as "no role information", never as "no
     * role": isRoleAllowed() below is what turns it into a decision.
     */
    private function resolveRole(int $userAccountId, ?AuthorizationYears $years, ?UserAccount $account = null): ?Role
    {
        if ($this->roleResolver === null || $years === null) {
            return null;
        }

        $account ??= $this->findAccountSafely($userAccountId);
        if ($account === null) {
            return null;
        }

        return Role::fromString($this->roleResolver->resolveAcrossYears($account->email, $years));
    }

    /**
     * The years a dispatch may judge a recipient's role in — the whole
     * authorization set when one can be built, and otherwise the single
     * date-computed year this service used before, wrapped so the rest of
     * the class has one shape to handle.
     */
    private function authorizationYears(): ?AuthorizationYears
    {
        if ($this->authorizationYearService !== null) {
            return $this->authorizationYearService->resolve();
        }

        $id = $this->scoutYearService?->getCurrentYear()['id'] ?? null;

        return $id === null ? null : new AuthorizationYears($id, [$id]);
    }

    /**
     * $role null means either "this service can't resolve roles at all"
     * (degrade to allowed, as before) or "the account no longer exists"
     * — the second was, and stays, a rejection, so the two are told apart
     * by the caller having asked for a role at all rather than by the
     * null itself. Kept as one method so both dispatch() and
     * recipientsForType() apply exactly the same rule.
     */
    private function isRoleAllowed(?Role $role, string $roleMin): bool
    {
        if ($role === null) {
            return $this->roleResolver === null || $this->scoutYearService === null;
        }

        return $role->hasAccess(Role::fromString($roleMin));
    }

    /**
     * Everyone a type-wide announcement should reach: every account the
     * type's role_min allows, whose in-app channel resolves enabled for
     * their own role and preferences. For a broadcast with no natural
     * recipient list — nobody asked for an automatic update, so nobody is
     * "the requester" — this IS the list.
     *
     * Why in_app decides: dispatch() always writes the notifications row,
     * deliberately (a recipient with push off still gets it in their
     * centre), so a broadcast that handed it every account would put a row
     * in the centre of a member who had switched the type off. Resolving
     * the in-app channel here, before dispatch(), is what makes that
     * switch mean something for a type nobody individually opted into.
     *
     * **A type that must leave the site is the exception** ({@see
     * NotificationType::$mustLeaveSite}, issue #1579). Deciding on in-app
     * alone took out of its list the superadmin who had switched « Site »
     * off to keep the e-mail — and that superadmin then received nothing
     * by any channel. For such a type an account is kept as soon as one
     * channel can actually reach it: « Site » on, e-mail on with an
     * address, or push on with a subscribed device ({@see
     * outboundPathOpen()}). dispatch() then writes its centre row only if
     * « Site » is on, and a deactivated account is left out: it can no
     * longer sign in to act on what it would be told.
     *
     * @return array<int, array{userAccountId: int, memberId: null}>
     */
    public function recipientsForType(string $typeId): array
    {
        $type = $this->findType($typeId);
        if ($type === null) {
            return [];
        }

        $recipients = [];
        foreach ($this->eligibleRecipientIds($type) as $userAccountId) {
            $recipients[] = ['userAccountId' => $userAccountId, 'memberId' => null];
        }

        return $recipients;
    }

    /**
     * Whether recipientsForType() would name anybody at all — stopping at
     * the first account it finds.
     *
     * What the attention-points page asks of a type that must leave the
     * site ({@see NotificationReachAttentionProvider}, issue #1579): the
     * page is rendered on demand, and the answer is almost always « yes,
     * the first super-administrator », which this finds without resolving
     * the role of every other account on the site.
     */
    public function hasRecipientForType(string $typeId): bool
    {
        $type = $this->findType($typeId);
        if ($type === null) {
            return false;
        }

        foreach ($this->eligibleRecipientIds($type) as $ignored) {
            return true;
        }

        return false;
    }

    /**
     * The one rule both methods above apply, account by account.
     *
     * @return \Generator<int, int>
     */
    private function eligibleRecipientIds(NotificationType $type): \Generator
    {
        $authorizationYears = $this->authorizationYears();
        $withDevice = $type->mustLeaveSite
            ? $this->pushSubscriptionRepository->findUserAccountIdsWithSubscription()
            : [];

        foreach ($this->userAccountRepository->findAllIds() as $userAccountId) {
            $account = $this->findAccountSafely($userAccountId);
            if ($account !== null && $this->isShutOut($account, $authorizationYears)) {
                continue;
            }
            if ($type->mustLeaveSite && ($account === null || !$account->isActive)) {
                continue;
            }

            $role = $this->resolveRole($userAccountId, $authorizationYears, $account);
            if (!$this->isRoleAllowed($role, $type->roleMin)) {
                continue;
            }

            if (!$type->mustLeaveSite) {
                if ($this->channelEnabled($userAccountId, $type, 'in_app', $role)) {
                    yield $userAccountId;
                }
                continue;
            }

            $preference = $this->preferenceRepository->find($userAccountId, $type->id);
            $defaultsOn = $role === null || $type->defaultsOnForRole($role);
            if ($this->resolveChannel($type, 'in_app', $preference, $defaultsOn)
                || $this->outboundPathOpen($type, $account, $preference, $defaultsOn, $withDevice)) {
                yield $userAccountId;
            }
        }
    }

    /**
     * Whether a push or an e-mail of $type can actually reach $account —
     * a channel switched on AND the means to deliver it (issue #1579).
     *
     * A switch alone is not a road. Push is `default_on` for the
     * operational alerts, so a superadmin who turned « Site » and the
     * e-mail off without ever subscribing a device kept push « on » and
     * received nothing, while counting as reached: no journal entry, no
     * attention point. So push counts only for an account with at least
     * one subscribed device, and e-mail only for an account with an
     * address — exactly what {@see sendEmailsForNotifications()} requires
     * before it sends.
     *
     * @param array<int, true> $withDevice accounts with a subscribed device
     */
    private function outboundPathOpen(
        NotificationType $type,
        ?UserAccount $account,
        ?NotificationPreference $preference,
        bool $defaultsOn,
        array $withDevice
    ): bool {
        if ($account === null) {
            return false;
        }

        if ($this->resolveChannel($type, 'email', $preference, $defaultsOn) && trim($account->email) !== '') {
            return true;
        }

        return isset($withDevice[$account->id]) && $this->resolveChannel($type, 'push', $preference, $defaultsOn);
    }

    /**
     * Whether this account has at least one device subscribed to push —
     * what the preferences page asks to warn an account whose only channel
     * left on for a type that must leave the site is push (issue #1579).
     */
    public function hasPushDevice(int $userAccountId): bool
    {
        return $this->pushSubscriptionRepository->hasAnyForUser($userAccountId);
    }

    /**
     * Sends one notification to its account's devices, one request each,
     * and records each answer. $shouldContinue is polled between two
     * devices: the first one is always sent (the caller polled before the
     * notification), so every run makes progress even when the budget is
     * nearly spent.
     *
     * Matched among the account's own devices only: an owed device is
     * looked for nowhere else, and a name that matches none of them —
     * the device unsubscribed, or its endpoint changed — is simply no
     * longer owed anything (OwedDevices says why it is not resent).
     *
     * @param OwedDevices|null $onlyDevices the devices this notification is
     *        still owed to, or null for every device
     * @return OwedDevices|null the devices left unsent because the budget
     *         ran out — null when every device was taken on
     */
    private function pushToAccount(
        NotificationRecord $record,
        \Closure $shouldContinue,
        ?OwedDevices $onlyDevices
    ): ?OwedDevices {
        if ($this->webPush === null) {
            return null;
        }

        $subscriptions = $this->pushSubscriptionRepository->findByUserAccountId($record->userAccountId);
        if ($onlyDevices !== null) {
            $subscriptions = array_values(array_filter(
                $subscriptions,
                static fn (PushSubscription $subscription): bool => $onlyDevices->includes($subscription)
            ));
        }
        if ($subscriptions === []) {
            return null;
        }

        $account = $this->findAccountSafely($record->userAccountId);
        $discretion = $account->notificationDiscretion ?? false;

        $payload = $this->pushPayload($record, $discretion);
        if ($payload === null) {
            return null;
        }

        /** @var array<string, PushSubscription> $queued plaintext endpoint => its device, in queue order */
        $queued = [];
        foreach ($subscriptions as $subscription) {
            // **Checked again at send time, not only when the device
            // subscribed** (#1269, SECURITY.md §17). Any signed-in member
            // chooses this address, and the library resolves it itself when
            // it connects: a name that was public then can point inside the
            // hosting network now. Such a subscription is removed, exactly
            // as a push service's « gone » is, and nothing says why — the
            // member who stored it learns nothing about what it reaches.
            // Only an address SHOWN to be unsafe costs the device its
            // subscription. One this installation could not verify —
            // nothing answered, and without ext-sockets that silence
            // proves nothing — is skipped for this send and kept: a
            // resolver blink must not silently end a member's push, which
            // the browser never re-registers on its own.
            $verdict = SsrfUrlValidator::storedHttpsTargetVerdict($subscription->endpoint);
            if ($verdict === StoredTargetVerdict::Unsafe) {
                if ($this->pushSubscriptionRepository->delete($subscription->id)) {
                    $this->passTally?->removed($subscription->id);
                }
                continue;
            }
            if ($verdict !== StoredTargetVerdict::Safe) {
                continue;
            }

            try {
                $this->webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $subscription->endpoint,
                        'keys' => [
                            'p256dh' => $subscription->p256dhKey,
                            'auth' => $subscription->authKey,
                        ],
                    ]),
                    $payload
                );
                $queued[$subscription->endpoint] = $subscription;
            } catch (\Throwable) {
                // @catch-unreachable queueNotification() throws only for a payload over
                // Encryption::MAX_PAYLOAD_LENGTH, which pushPayload() has already cut to fit
                // (#1241), or for a subscription without a content encoding, which
                // Subscription::create() always sets when keys are given. Malformed keys are
                // not caught here: they fail at encryption, inside flush(). Kept so one device
                // never blocks the rest of the batch should the library start refusing more.
            }
        }

        if ($queued === []) {
            return null;
        }

        // The library prepares a whole batch — encrypts every message of it —
        // before sending the first request of that batch, so one device whose
        // keys cannot be used makes flush() throw and takes every device
        // of the batch and of the batches after it with it (issue #1313).
        // The device that broke it is found by its keys, is counted a failure
        // (so it is purged like any device that never works, under
        // PushSubscriptionRepository's thresholds) and left out; the others are
        // queued again and sent.
        // When no key explains it, they are sent one at a time, which names
        // the one the library refuses (issue #1918).
        $reported = [];
        $outcome = $this->flushQueued($queued, $reported, $shouldContinue);
        if (!$outcome instanceof \Throwable) {
            return $outcome;
        }

        $unreported = array_diff_key($queued, $reported);
        $unusable = array_filter(
            $unreported,
            static fn (PushSubscription $device): bool => !PushSubscriptionKeys::areUsable(
                $device->authKey,
                $device->p256dhKey
            )
        );
        if ($unusable !== []) {
            foreach ($unusable as $device) {
                $this->countUnusableDevice($device, $outcome);
            }
            $queued = array_diff_key($unreported, $unusable);
            if (!$this->queueAgain($queued, $payload)) {
                return null;
            }
            $reported = [];
            $outcome = $this->flushQueued($queued, $reported, $shouldContinue);
            if (!$outcome instanceof \Throwable) {
                return $outcome;
            }
            $unreported = array_diff_key($queued, $reported);
        }

        return $this->sendOneByOne($unreported, $payload, $shouldContinue, $outcome);
    }

    /**
     * Sends what the library has queued and records each answer.
     *
     * flush() is a generator that sends one request per iteration, so
     * leaving the loop is what stops the sending: the requests after the
     * last report read never leave. The library has already emptied its own
     * queue, which is why the devices not reported are handed back to the
     * caller rather than left to it.
     *
     * Only the library's own refusal is returned. An exception from the
     * bookkeeping (a database that fails under recordSuccess()) or from the
     * budget callback keeps its own way out — up to deliverNow(), which
     * reschedules — and is never taken for the library's, which would drop
     * the devices after it.
     *
     * @param array<string, PushSubscription> $queued plaintext endpoint => its device
     * @param array<array-key, bool> $reported filled with the endpoints answered,
     *        true for those the push service accepted
     * @return OwedDevices|\Throwable|null the devices left for lack of budget, the
     *         library's refusal, or null when every device was answered
     */
    private function flushQueued(array $queued, array &$reported, \Closure $shouldContinue): OwedDevices|\Throwable|null
    {
        // True while a report is being taken on, false while the library
        // advances: only an exception raised BY the library is a refusal.
        $takingOn = false;
        try {
            foreach ($this->webPush?->flush(self::PUSH_BATCH_SIZE) ?? [] as $report) {
                $takingOn = true;
                $endpoint = $report->getEndpoint();
                $subscription = $queued[$endpoint] ?? null;
                if ($subscription === null) {
                    $takingOn = false;
                    continue;
                }
                $reported[$endpoint] = (bool) $report->isSuccess();
                $this->recordPushReport($report, $subscription->id);

                if (count($reported) < count($queued) && !$shouldContinue()) {
                    return self::owedFor(array_diff_key($queued, $reported));
                }
                $takingOn = false;
            }

            return null;
        } catch (\Throwable $failure) {
            if ($takingOn) {
                throw $failure;
            }

            return $failure;
        }
    }

    /**
     * The devices of a refused batch that no key explains, each alone: the
     * one the library refuses is then the one to blame. Only when another
     * of them is delivered, though — when nothing gets through, the fault
     * may be the installation's (a VAPID key, say), and counting it against
     * them would purge every subscription of the site. With a single device
     * left there is nothing to compare it with: nothing is sent again.
     *
     * @param array<string, PushSubscription> $devices
     * @return OwedDevices|null the devices left for lack of budget
     */
    private function sendOneByOne(
        array $devices,
        string $payload,
        \Closure $shouldContinue,
        \Throwable $failure
    ): ?OwedDevices {
        if (count($devices) < 2) {
            $this->journalPushFlushFailed($failure);

            return null;
        }

        $refused = [];
        $delivered = false;
        $owed = null;
        while ($devices !== []) {
            $device = array_splice($devices, 0, 1);
            if (!$this->queueAgain($device, $payload)) {
                continue;
            }
            $reported = [];
            $outcome = $this->flushQueued($device, $reported, $shouldContinue);
            if ($outcome instanceof \Throwable) {
                $refused[] = [reset($device), $outcome];
            } elseif (in_array(true, $reported, true)) {
                $delivered = true;
            }
            if ($devices !== [] && !$shouldContinue()) {
                $owed = self::owedFor($devices);
                break;
            }
        }

        if (!$delivered) {
            $this->journalPushFlushFailed($failure);

            return $owed;
        }
        foreach ($refused as [$device, $why]) {
            $this->countUnusableDevice($device, $why);
        }

        return $owed;
    }

    /** @param array<string, PushSubscription> $devices */
    private static function owedFor(array $devices): OwedDevices
    {
        return new OwedDevices(array_values(array_map(
            static fn (PushSubscription $unsent): string => $unsent->endpointBlindIndex,
            $devices
        )));
    }

    /**
     * A device the library cannot encrypt for: counted a failure, so it
     * leaves at the usual threshold, and journaled when it first fails and
     * when it is removed — not once per notification.
     *
     * Not a refusal: it never reached the push service. Counted as refused
     * it would let a few corrupt devices pass for a site-wide refusal
     * (push_refused_widely) and send the administrator to the VAPID
     * configuration. Only the removal it may cost is counted.
     */
    private function countUnusableDevice(PushSubscription $device, \Throwable $failure): void
    {
        $removed = $this->pushSubscriptionRepository->recordFailure($device->id);
        if ($removed) {
            $this->passTally?->removed($device->id);
        }
        if ($removed || $device->failureCount === 0) {
            $this->journalPushSubscriptionUnusable($device, $failure);
        }
    }

    /**
     * Puts the devices back in the library's queue after a batch failed.
     *
     * @param array<string, PushSubscription> $devices
     * @return bool whether there is something to send
     */
    private function queueAgain(array $devices, string $payload): bool
    {
        $any = false;
        foreach ($devices as $device) {
            try {
                $this->webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $device->endpoint,
                        'keys' => ['p256dh' => $device->p256dhKey, 'auth' => $device->authKey],
                    ]),
                    $payload
                );
                $any = true;
            } catch (\Throwable) {
                // @catch-unreachable the same call queued this device a moment ago.
            }
        }

        return $any;
    }

    /**
     * Said, with the device and the kind of error — never a key, an
     * endpoint or a word of what was pushed.
     */
    private function journalPushSubscriptionUnusable(PushSubscription $device, \Throwable $failure): void
    {
        $this->journalService->log(
            'core',
            'push_subscription_unusable',
            'warning',
            'Notification push non envoyée : les clés de cet appareil sont inutilisables',
            ['subscription_id' => $device->id, 'error' => $failure::class],
            $device->userAccountId
        );
    }

    /** A batch the library refused and no device's keys explain: said once, nothing sent again. */
    private function journalPushFlushFailed(\Throwable $failure): void
    {
        $this->journalService->log(
            'core',
            'push_flush_failed',
            'warning',
            'Notifications push non envoyées : la bibliothèque a refusé le lot',
            ['error' => $failure::class]
        );
    }

    private function recordPushReport(MessageSentReport $report, int $subscriptionId): void
    {
        // What the push service answered is counted BEFORE the bookkeeping
        // it triggers: a database that fails under recordSuccess() must not
        // take a delivery out of the pass's summary (and turn a pass that
        // reached a device into a « refused widely » one). A removal is
        // counted only once the row is confirmed gone.
        if ($report->isSubscriptionExpired()) {
            // The deletion is its own statement: inside the null-safe call
            // below it would not run at all outside a pass (notify()), where
            // there is no tally, and an expired subscription would stay.
            $removed = $this->pushSubscriptionRepository->delete($subscriptionId);
            $this->passTally?->gone($subscriptionId, $removed);
        } elseif ($report->isSuccess()) {
            $this->passTally?->delivered($subscriptionId);
            $this->pushSubscriptionRepository->recordSuccess($subscriptionId);
        } else {
            // Covers both a transient failure and a 429 — the module
            // spec's "reschedule" for 429 is satisfied naturally here:
            // the next dispatch to this account retries the same
            // device, and it takes FAILURE_THRESHOLD refusals spread
            // over FAILURE_SPAN_DAYS to remove it (issue #2187), so a
            // burst of them during an outage removes nothing.
            $this->passTally?->refused($subscriptionId, $report->getResponse()?->getStatusCode());
            if ($this->pushSubscriptionRepository->recordFailure($subscriptionId)) {
                $this->passTally?->removed($subscriptionId);
            }
        }
    }

    /**
     * The JSON a device receives, or null when no payload can be built.
     *
     * A push carries at most Encryption::MAX_PAYLOAD_LENGTH octets, and the
     * library refuses a longer one for EVERY device alike — an exception that
     * used to be swallowed with the « malformed subscription » catch, so a
     * long body reached no phone and left no trace (#1241). What is pushed is
     * therefore cut to fit: the body first, then the title, each to the
     * longest prefix (with « … ») that still fits. The notification in the
     * application is not touched and keeps all of its text.
     *
     * Counted in octets of the JSON, not in characters: JSON writes every
     * non-ASCII character as an escape of six octets.
     */
    private function pushPayload(NotificationRecord $record, bool $discretion): ?string
    {
        $fields = [
            'title' => $discretion ? self::DISCRETION_TITLE : $record->title,
            'body' => $discretion ? '' : $record->body,
            'url' => $record->url,
            'unread_count' => $this->notificationRepository->countUnread($record->userAccountId),
            'notification_id' => $record->id,
            // Whom this is for, as an opaque tag the service worker
            // compares with the account signed in on the device: a
            // device that changed hands shows a neutral notice
            // instead of this one (issue #1123, SECURITY.md §19).
            'recipient' => $this->pushSubscriptionRepository->recipientTag($record->userAccountId),
        ];

        try {
            foreach (['body', 'title', null] as $shrink) {
                $payload = json_encode($fields, JSON_THROW_ON_ERROR);
                if (strlen($payload) <= Encryption::MAX_PAYLOAD_LENGTH) {
                    return $payload;
                }
                if ($shrink !== null) {
                    $fields = self::withTextThatFits($fields, $shrink);
                }
            }
        } catch (\JsonException) {
            $this->journalPushPayloadUnsendable($record, 'unencodable');

            return null;
        }

        // What no cut of the text can save (an address as long as the whole
        // payload, say): said, once, and not pushed — the library would
        // refuse it for every device anyway.
        $this->journalPushPayloadUnsendable($record, 'too_large');

        return null;
    }

    /**
     * $fields with $key cut to the longest prefix, ending in « … », whose
     * JSON still fits in a push — or emptied when not even one character
     * does.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function withTextThatFits(array $fields, string $key): array
    {
        $text = (string) $fields[$key];
        $low = 0;
        $high = mb_strlen($text);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $fields[$key] = mb_substr($text, 0, $middle) . '…';
            if (strlen(json_encode($fields, JSON_THROW_ON_ERROR)) <= Encryption::MAX_PAYLOAD_LENGTH) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        $fields[$key] = $low > 0 ? mb_substr($text, 0, $low) . '…' : '';

        return $fields;
    }

    /**
     * A push that could not be built. The notification, never its text: a
     * body can hold anything the sender wrote.
     */
    private function journalPushPayloadUnsendable(NotificationRecord $record, string $reason): void
    {
        $this->journalService->log(
            'core',
            'push_payload_unsendable',
            'warning',
            'Notification push non envoyée : sa charge utile ne peut pas partir',
            ['notification_id' => $record->id, 'reason' => $reason]
        );
    }

    private function buildTypeCache(): void
    {
        if ($this->typeCache !== null) {
            return;
        }

        $this->typeCache = [];
        foreach (NotificationRegistry::getCoreTypes() as $type) {
            $this->typeCache[$type->id] = $type;
        }

        foreach ($this->moduleTypes as $notifications) {
            foreach ($notifications as $declaration) {
                $this->typeCache[$declaration['id']] = new NotificationType(
                    id: $declaration['id'],
                    label: $declaration['label'],
                    description: $declaration['description'],
                    group: $declaration['group'],
                    roleMin: $declaration['role_min'],
                    channels: $declaration['channels'],
                    defaultOnRoleMin: $declaration['default_on_role_min'] ?? null
                );
            }
        }
    }

    /**
     * A notification's address, as stored and as every reader of it follows
     * it — the centre's « open », the e-mail, the push payload (#1274). Only
     * a path of this site is kept: today every module gives one, and an
     * address that came one day from a person (a shared link, an imported
     * one) would otherwise make « open the notification » an open redirect
     * on the unit's domain. Anything else is no address at all, and the
     * notification opens the centre instead.
     */
    private static function internalUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $internal = SafeRedirect::internalPath($url, '');

        return $internal === '' ? null : $internal;
    }
}
