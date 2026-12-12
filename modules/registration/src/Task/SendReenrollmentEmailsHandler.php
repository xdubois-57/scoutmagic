<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Task;

use Core\Config\ScoutYearService;
use Core\Mail\MailException;
use Core\Mail\SentEmailClaimRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Service\DateInput;
use Modules\Registration\Service\ReenrollmentCampaignService;
use Modules\Registration\Service\ReenrollmentRecipientService;

/**
 * Sends one of the campaign's four e-mails, in batches.
 *
 * **In batches, and re-scheduling the rest.** A shared host gives a page
 * request a short execution budget, and a unit of two hundred families is
 * two hundred SMTP round trips; the same reasoning as
 * `Core\Notification\Task\SendNotificationEmailsHandler`. The cursor is
 * the smallest member id of the last FAMILY handled — never a raw member
 * id — so a family of three is never split across two batches and never
 * receives two messages.
 *
 * **The recipient list is recomputed on every batch, deliberately.** A
 * family who answers between two batches drops out of the remaining
 * reminders, which is exactly right: chasing somebody who has just
 * answered is the fastest way to teach a unit's families to ignore these
 * e-mails. Recomputing also means the list never lives in
 * `scheduled_actions.payload`, where a set of addresses would be personal
 * data sitting in a queue table.
 *
 * **Nothing about a recipient reaches the journal**: the run logs how many
 * families it wrote to, how many it found already written to and how many
 * the transport refused (`failed`, a warning when above zero), never to
 * whom. A run that stops because the e-mails were switched off after it
 * was queued says so too (`reenrollment_emails_stopped`, with how many
 * families were still owed it).
 *
 * **A replay writes to nobody twice.** The scheduler marks a task done
 * only after `handle()` returns, so an abrupt stop mid-batch replays the
 * whole run — and since the recipients are recomputed, every family the
 * lost run had already written to is still « en attente » and would be
 * written to again. Each family is claimed in `sent_email_claims` first
 * (`Core\Mail\SentEmailClaimRepository`, the same guard
 * `Core\Notification\NotificationRepository::claimForEmail()` gives
 * notifications), under a scope naming this e-mail AND this campaign, so
 * next year's campaign is a different claim and starts clean.
 */
class SendReenrollmentEmailsHandler implements TaskHandlerInterface
{
    /** Families per run. Small enough to finish inside a page request. */
    private const BATCH_SIZE = 25;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $type = (string) ($payload['type'] ?? '');
        $campaignKey = (string) ($payload['campaign'] ?? '');
        $afterKey = (int) ($payload['after_key'] ?? 0);
        // A manual reminder's own occurrence (issue #732): set, this run is
        // that reminder and nothing else — its own claims, no automatic
        // marker. Empty, it is one of the four scheduled e-mails.
        $occurrence = (string) ($payload['occurrence'] ?? '');

        if ($type === '' || $campaignKey === '') {
            return;
        }

        $pdo = $context->connection->getPdo();
        $scoutYearService = new ScoutYearService($pdo);
        $campaign = ReenrollmentCampaignHandler::campaignService($context);

        $publicYear = (new \Core\ScoutYear\ScoutYearResolver(
            $scoutYearService,
            $context->settings,
            new \Core\Import\MemberYearRepository($pdo)
        ))->getCurrentPublicYear();
        // **The label of the CAMPAIGN, not of today** (issue #796). It was
        // recomputed from the public year at the moment of sending, so a
        // closing e-mail written in October named next year's campaign
        // beside May's date. The campaign key is its close date, and the
        // year it asks about follows from it and from the opening date: the
        // same label in May and in October.
        $targetLabel = $campaign->targetLabelOf($campaignKey);
        $targetYearId = $scoutYearService->ensureYear($targetLabel);

        $recipients = new ReenrollmentRecipientService(
            new \Modules\Registration\Repository\PassageRosterRepository($pdo, $context->encryption),
            new \Modules\Registration\Repository\ReenrollmentRepository($pdo, $context->encryption),
            new \Modules\Registration\Service\PassageService(
                new \Modules\Registration\Repository\PassageRosterRepository($pdo, $context->encryption),
                $context->encryption,
                new \Core\Member\SectionService(
                    new \Core\Member\Repository\SectionRepository($context->connection),
                    new \Core\Member\Repository\MemberProfileRepository(
                        $context->connection,
                        $context->encryption,
                        new \Core\Badge\MemberBadgeRepository($pdo)
                    )
                ),
                new \Modules\Registration\Repository\SectionTransferRepository($pdo),
                new \Modules\Registration\Repository\RegistrationRequestRepository($pdo, $context->encryption),
                new \Modules\Registration\Repository\AgeBracketRepository($pdo)
            )
        );

        // Only the opening e-mail goes to everybody; the three that follow
        // are owed to whoever still has a child without an answer.
        $silentOnly = $type !== ReenrollmentCampaignService::EMAIL_OPENING;

        // Switched off after this was queued: it stops here, unsent and
        // unmarked — and says so (issue #1500). A queued send that leaves
        // without a line is indistinguishable, from the journal, from one
        // that never existed; the line carries how many families were
        // still owed it, never who.
        if (!$campaign->emailsEnabled()) {
            $context->journal->log(
                'registration',
                'reenrollment_emails_stopped',
                'warning',
                "Envoi de la campagne de réinscription arrêté : les e-mails ont été coupés depuis sa mise en file",
                [
                    'type' => $type,
                    'campaign' => $campaignKey,
                    'manual' => $occurrence !== '',
                    'reason' => 'emails_disabled',
                    'pending' => $this->pendingCount(
                        $recipients,
                        new SentEmailClaimRepository($pdo),
                        self::claimScope($type, $campaignKey, $occurrence),
                        (int) $publicYear['id'],
                        $targetYearId,
                        $silentOnly,
                        $afterKey
                    ),
                ]
            );

            return;
        }

        $families = $recipients->pendingFamilies(
            (int) $publicYear['id'],
            $targetYearId,
            $silentOnly,
            $afterKey,
            self::BATCH_SIZE
        );

        if ($families === []) {
            if ($occurrence === '') {
                $campaign->markDone(ReenrollmentCampaignService::emailMarker($type), $campaignKey);
            }

            return;
        }

        $renderer = self::renderer($context);
        $baseUrl = rtrim((string) ($context->settings->get('base_url') ?: ''), '/');
        $closeDate = DateInput::parse('!Y-m-d', $campaignKey);

        $claims = new SentEmailClaimRepository($pdo);
        $scope = self::claimScope($type, $campaignKey, $occurrence);

        $sent = 0;
        $skipped = 0;
        $failed = 0;
        $lastKey = $afterKey;
        foreach ($families as $family) {
            $lastKey = $family['key'];

            // Before the transport, never after: a claimed send that then
            // fails is one message a family misses, which the journal
            // counts (`failed`) and a chief can re-run; claiming afterwards would
            // write to every family twice each time the process died
            // mid-batch.
            if (!$claims->claim($scope, (string) $family['key'])) {
                $skipped++;
                continue;
            }

            try {
                $email = $renderer->render('registration.reenrollment_' . $type, [
                    'site_name' => (string) ($context->settings->get('site_name') ?: 'Notre unité'),
                    'target_year_label' => $targetLabel,
                    'close_date' => $closeDate !== null ? $closeDate->format('d/m/Y') : $campaignKey,
                    'reenrollment_url' => $baseUrl . '/reinscription',
                    // Joined here rather than looped in the template:
                    // `member_names` is a DECLARED variable, and a unit
                    // that reworded this e-mail substitutes plain strings
                    // — a list would simply vanish from the message.
                    'member_names' => implode(', ', $family['member_names']),
                ]);

                $context->mailService->send(
                    $family['email'],
                    $email->subject,
                    $email->bodyHtml,
                    $email->bodyText
                );
                $sent++;
            } catch (MailException) {
                // One bad address must never stop the rest of the unit
                // from being written to, and the address itself never
                // reaches the journal — only the count of those refused.
                // The claim STAYS taken: a bad
                // address fails identically on a replay, and re-trying it
                // on every restart is how a bounce loop starts.
                $failed++;
            }
        }

        $context->journal->log(
            'registration',
            'reenrollment_emails_sent',
            // A refused address is a family who did not get the e-mail: the
            // line is a warning then, so it is what a chief looking for
            // « why did nobody tell me » finds first.
            $failed > 0 ? 'warning' : 'info',
            'Envoi de la campagne de réinscription',
            // `skipped` is what a replay looks like from outside: the
            // families this run found already written to. `failed` is the
            // ones the transport refused — counted here, never retried.
            [
                'type' => $type,
                'campaign' => $campaignKey,
                'manual' => $occurrence !== '',
                'families' => $sent,
                'skipped' => $skipped,
                'failed' => $failed,
            ]
        );

        $scheduler = new SchedulerService(new SchedulerRepository($pdo));
        if (count($families) < self::BATCH_SIZE) {
            if ($occurrence === '') {
                $campaign->markDone(ReenrollmentCampaignService::emailMarker($type), $campaignKey);
            }

            return;
        }

        // More to do: the reference carries the cursor so a re-run of the
        // same batch cannot be queued twice — and a manual reminder keeps
        // its own prefix and occurrence, so it is never taken for the
        // automatic one.
        $payloadNext = ['type' => $type, 'campaign' => $campaignKey, 'after_key' => $lastKey];
        if ($occurrence !== '') {
            $payloadNext['occurrence'] = $occurrence;
        }
        $scheduler->schedule(
            'registration',
            'send_reenrollment_emails',
            new \DateTimeImmutable(),
            $payloadNext,
            ($occurrence !== '' ? 'manual:' . $campaignKey . ':' . $occurrence : $type . ':' . $campaignKey)
                . ':' . $lastKey
        );
    }

    /**
     * How many families a stopped send still owed the e-mail: the ones the
     * recipients list returns, less those a run lost to an abrupt stop had
     * already written to (a replay finds them in `sent_email_claims`).
     * Read-only — a claim taken here would mark a family as served.
     */
    private function pendingCount(
        ReenrollmentRecipientService $recipients,
        SentEmailClaimRepository $claims,
        string $scope,
        int $publicYearId,
        int $targetYearId,
        bool $silentOnly,
        int $afterKey
    ): int {
        $pending = 0;
        foreach ($recipients->pendingFamilies($publicYearId, $targetYearId, $silentOnly, $afterKey) as $family) {
            if (!$claims->isClaimed($scope, (string) $family['key'])) {
                $pending++;
            }
        }

        return $pending;
    }

    private static function renderer(TaskContext $context): \Core\Mail\Template\EmailTemplateRenderer
    {
        return TaskEmailRenderer::create($context);
    }

    /**
     * The claim scope: this e-mail, in this campaign. The campaign key is
     * the occurrence's own close date, so the four e-mails of 2026 never
     * collide with the four of 2027 and a purged claim can never suppress
     * a later year's send.
     *
     * A manual reminder adds its own occurrence (issue #732): sharing the
     * automatic reminder's scope meant a family reminded by hand was
     * already « claimed » when the scheduled reminder came, and skipped —
     * and a second manual reminder a week later reached nobody at all.
     */
    public static function claimScope(string $type, string $campaignKey, string $occurrence = ''): string
    {
        return 'registration.reenrollment.' . ($occurrence !== '' ? 'manual.' . $occurrence . '.' : '')
            . $type . ':' . $campaignKey;
    }
}
