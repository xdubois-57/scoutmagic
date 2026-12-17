<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Task;

use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Registration\Service\ReenrollmentCampaignService;

/**
 * The reenrollment campaign's clock: opens it, closes it, and queues each
 * of its four e-mails exactly once.
 *
 * Polls hourly and re-schedules itself, the same shape as
 * Task\OpenRegistrationHandler — `poor_mans_cron` only advances on page
 * visits, so a handler may run many times in a day or not at all, and
 * everything it does has to be safe to attempt again.
 *
 * **Every action is guarded, and the guard is what makes the hourly
 * rhythm safe.** Opening and closing are keyed on the campaign's own
 * close date; the two reminders, which change no state of their own, are
 * keyed on the hand-over instead (see handOver() — that guard was
 * described here long before it existed, and its absence sent one
 * reminder per cron pass). Two runs on the same day open the campaign
 * once and hand over each e-mail once; a run that arrives late still does
 * what it should, and a run after a manual close does nothing.
 *
 * **A campaign outlives neither its year nor this pass.** A switch left on
 * for a year the public year has since left behind is turned off here,
 * journalled once as `reenrollment_campaign_superseded`, and never closed
 * with an e-mail (issue #1435).
 *
 * **No catch-up on the dates themselves.** A missed opening is missed
 * (roadmap IT-15): a campaign that opened four days late would send an
 * « ouverture » e-mail whose own deadline is already closer than it says,
 * and the manual switch exists for exactly that case.
 *
 * The sends themselves are another task (Task\SendReenrollmentEmailsHandler):
 * this one decides WHAT is due and hands over, so a long batch of e-mails
 * can never delay the next transition.
 */
class ReenrollmentCampaignHandler implements TaskHandlerInterface
{
    public const REFERENCE = 'poll';
    private const INTERVAL_SECONDS = 3600;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));

        RecurringRun::run(
            $context,
            'registration',
            'reenrollment_campaign',
            function () use ($context, $scheduler): void {
                $this->run($context, $scheduler, new \DateTimeImmutable());
            },
            static function () use ($scheduler): void {
                // Re-armed whatever happened: a campaign whose poll died once
                // must not stop being a campaign.
                $scheduler->rearmAfter(
                    'registration',
                    'reenrollment_campaign',
                    self::REFERENCE,
                    self::INTERVAL_SECONDS
                );
            }
        );
    }

    private function run(TaskContext $context, SchedulerService $scheduler, \DateTimeImmutable $now): void
    {
        $campaign = self::campaignService($context);

        // ── a campaign the public year has left behind ───────────────
        // Opened for a year that is no longer the target year — reopened
        // for a late family, or a close date this pass missed, when the
        // public year changed (issue #1435). It already reads closed
        // everywhere; this turns the switch off, once, and says so. No
        // closing marker, no closing e-mail: it ended on the day the year
        // changed, and nobody is told months later that it has just closed.
        $superseded = $campaign->endSupersededOpening();
        if ($superseded !== null) {
            $context->journal->log(
                'registration',
                'reenrollment_campaign_superseded',
                'warning',
                "Campagne de réinscription arrêtée : l'année publique a changé alors qu'elle était encore ouverte",
                $superseded
            );
        }
        // An opening from before its year was recorded is given the
        // current target year, so the next change of year ends it too.
        $campaign->recordUnrecordedOpening();

        // ── opening ──────────────────────────────────────────────────
        $openingKey = $campaign->openingDueToday($now);
        if ($openingKey !== null && !$campaign->alreadyDone(ReenrollmentCampaignService::MARKER_OPENED, $openingKey)) {
            $campaign->open();
            $campaign->markDone(ReenrollmentCampaignService::MARKER_OPENED, $openingKey);
            $context->journal->log(
                'registration',
                'reenrollment_campaign_opened',
                'info',
                'Campagne de réinscription ouverte automatiquement',
                ['campaign' => $openingKey]
            );
            self::handOver($scheduler, $campaign, ReenrollmentCampaignService::EMAIL_OPENING, $openingKey);
        }

        $campaignKey = $campaign->currentCampaignKey($now);
        if ($campaignKey === null) {
            return;
        }

        // ── the two reminders ────────────────────────────────────────
        foreach ([
            ReenrollmentCampaignService::EMAIL_REMINDER_1,
            ReenrollmentCampaignService::EMAIL_REMINDER_2
        ] as $reminder) {
            $due = $campaign->reminderDate($reminder, $now);
            // Null means the setting is absent OR the date falls before
            // the campaign opened — the roadmap's own case: skipped
            // outright, never sent late.
            if ($due === null || $due->format('Y-m-d') !== $now->format('Y-m-d')) {
                continue;
            }
            if (!$campaign->isOpen()) {
                continue;
            }
            self::handOver($scheduler, $campaign, $reminder, $campaignKey);
        }

        // ── closing ──────────────────────────────────────────────────
        if ($campaign->closingDueToday($now) !== null
            && !$campaign->alreadyDone(ReenrollmentCampaignService::MARKER_CLOSED, $campaignKey)
        ) {
            $campaign->close();
            $campaign->markDone(ReenrollmentCampaignService::MARKER_CLOSED, $campaignKey);
            $context->journal->log(
                'registration',
                'reenrollment_campaign_closed',
                'info',
                'Campagne de réinscription clôturée automatiquement',
                ['campaign' => $campaignKey]
            );
            self::handOver($scheduler, $campaign, ReenrollmentCampaignService::EMAIL_CLOSING, $campaignKey);
        }

        $this->reportMissedSteps($context, $scheduler, $campaign, $now);
    }

    /**
     * Says in the journal, once, that a step's day went by without its
     * e-mail (issue #1500). « A missed date is missed » (IT-15) still
     * holds — nothing is sent late — but the configuration page was the
     * only place it showed.
     *
     * A step whose e-mail is still going out in batches is not missed, only
     * slow: its chain is live, and it is left alone until it ends.
     */
    private function reportMissedSteps(
        TaskContext $context,
        SchedulerService $scheduler,
        ReenrollmentCampaignService $campaign,
        \DateTimeImmutable $now
    ): void {
        $reported = [];
        $campaignKey = null;
        foreach ($campaign->missedStepsNotReported($now) as $missed) {
            if ($scheduler->hasLiveStartingWith(
                'registration',
                'send_reenrollment_emails',
                $missed['type'] . ':' . $missed['campaign']
            )) {
                continue;
            }

            $context->journal->log(
                'registration',
                'reenrollment_step_missed',
                'warning',
                'Étape de la campagne de réinscription manquée : sa date est passée sans traitement',
                [
                    'step' => $missed['step'],
                    'planned_date' => $missed['date'],
                    'target_year_id' => $campaign->years()['target_year_id'],
                    'campaign' => $missed['campaign'],
                ]
            );
            $reported[] = $missed['type'];
            $campaignKey = $missed['campaign'];
        }

        if ($campaignKey !== null) {
            $campaign->markMissedReported($campaignKey, $reported);
        }
    }

    /**
     * Hands one e-mail type to the sending task — once per campaign.
     *
     * **This used to hand it over every time it was asked**, and this
     * handler is asked HOURLY. An opening and a closing survived that,
     * because each is guarded by the marker written the moment the
     * campaign changes state; the two reminders had no such moment, so a
     * reminder's day produced one hand-over per cron pass — up to
     * twenty-four copies of the same e-mail to every silent family in the
     * unit. The docblock here described the guard; the code did not have
     * it.
     *
     * Two questions make one hand-over, and both are needed:
     *
     * - has this e-mail already GONE OUT for this campaign? That is the
     *   sender's marker, written when the last batch finishes.
     * - is it going out right NOW? A unit of more than twenty-five
     *   families is a chain of batches, whose continuations carry a
     *   cursor in their reference — so the question is about the whole
     *   chain, not about its first row, which is `done` long before the
     *   last one runs.
     *
     * A manual reminder deliberately bypasses both: it carries its own
     * `manual:` reference and its own occurrence, and a chef asking for
     * one has answered the question themselves
     * (Controller\ReenrollmentConfigController). It never writes these
     * markers, so it never stands in for an automatic reminder.
     */
    public static function handOver(
        SchedulerService $scheduler,
        ReenrollmentCampaignService $campaign,
        string $type,
        string $campaignKey
    ): bool {
        // The unit switched the campaign's e-mails off (issue #732): the
        // transitions still happen, nobody is written to. Not marked as
        // sent either — nothing went out.
        if (!$campaign->emailsEnabled()) {
            return false;
        }
        if ($campaign->alreadyDone(ReenrollmentCampaignService::emailMarker($type), $campaignKey)) {
            return false;
        }

        $reference = $type . ':' . $campaignKey;
        if ($scheduler->hasLiveStartingWith('registration', 'send_reenrollment_emails', $reference)) {
            return false;
        }

        $scheduler->schedule(
            'registration',
            'send_reenrollment_emails',
            new \DateTimeImmutable(),
            ['type' => $type, 'campaign' => $campaignKey, 'after_key' => 0],
            $reference
        );

        return true;
    }

    public static function campaignService(TaskContext $context): ReenrollmentCampaignService
    {
        $pdo = $context->connection->getPdo();
        $sectionService = new \Core\Member\SectionService(
            new \Core\Member\Repository\SectionRepository($context->connection),
            new \Core\Member\Repository\MemberProfileRepository(
                $context->connection,
                $context->encryption,
                new \Core\Badge\MemberBadgeRepository($pdo)
            )
        );
        $requestRepository = new \Modules\Registration\Repository\RegistrationRequestRepository(
            $pdo,
            $context->encryption
        );

        return new ReenrollmentCampaignService(
            $context->settings,
            new \Core\ScoutYear\ScoutYearResolver(
                new \Core\Config\ScoutYearService($pdo),
                $context->settings,
                new \Core\Import\MemberYearRepository($pdo)
            ),
            new \Core\Config\ScoutYearService($pdo),
            new \Modules\Registration\Repository\ReenrollmentRepository($pdo, $context->encryption),
            new \Modules\Registration\Service\PassageService(
                new \Modules\Registration\Repository\PassageRosterRepository($pdo, $context->encryption),
                $context->encryption,
                $sectionService,
                new \Modules\Registration\Repository\SectionTransferRepository($pdo),
                $requestRepository,
                new \Modules\Registration\Repository\AgeBracketRepository($pdo)
            )
        );
    }

    /**
     * Queue the very first poll. Idempotent, so calling it on every
     * request costs one indexed lookup and re-arms the chain by itself if
     * a run ever failed before scheduling its successor.
     *
     * Through seed() and not rearm(): rearm()'s guard only sees `pending`
     * rows, so every request landing while a cron pass held this chain's
     * row `processing` queued another copy — with run_at = now, hence
     * immediately overdue. This task is what ran 16 387 times in
     * forty-eight hours on a real installation. See SchedulerService::
     * seed().
     */
    public static function ensureScheduled(SchedulerService $scheduler): void
    {
        $scheduler->seed('registration', 'reenrollment_campaign', self::REFERENCE, new \DateTimeImmutable());
    }
}
