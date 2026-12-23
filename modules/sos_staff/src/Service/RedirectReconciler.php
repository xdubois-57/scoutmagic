<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Service;

use Core\Journal\JournalService;
use Core\Service\DateInput;
use Modules\SosStaff\Api\ProviderException;

/**
 * Puts the SOS line where the planning says it should be NOW, after
 * reading where it actually is (issue #1102).
 *
 * The scheduled transitions only ever compared one planned day with the
 * planned day before it. Whenever the line had been moved in between — a
 * duty removed after its morning handover, a transition that failed, a
 * change made at the operator — nothing compared the plan with the line,
 * and the calls kept ringing for somebody who was no longer on duty while
 * the planning page reported success. This is that comparison, in one
 * place, for every caller that needs it:
 *
 *  - right after a month of the planning is saved, and after the default
 *    number changes — the immediate application, whatever the save changed;
 *  - every hour, and in quick retries after a failure
 *    (Task\ReconcileRedirectHandler);
 *  - the dashboard's « Redirection actuelle » block, which shows the same
 *    expected destination (expectedDestination()).
 *
 * The change itself is RedirectService::apply() — read-back, journal,
 * handover notifications and alert included — so a correction made here
 * is indistinguishable from a scheduled one.
 */
class RedirectReconciler
{
    public const ALIGNED = 'aligned';
    public const CORRECTED = 'corrected';
    public const FAILED = 'failed';
    public const UNREADABLE = 'unreadable';
    public const NOT_CONFIGURED = 'not_configured';
    public const NO_DESTINATION = 'no_destination';
    public const UNUSABLE_NUMBER = 'unusable_number';
    public const SIMULATED = 'simulated';
    /** How far ahead an uncovered duty is looked for and announced (issue #1520). */
    public const UNCOVERED_LOOKAHEAD_DAYS = 30;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private OnCallService $onCallService,
        private RedirectService $redirectService,
        private ProviderConfigService $providerConfigService,
        private SosSettingsService $settingsService,
        private JournalService $journalService,
        private ?\Closure $clock = null
    ) {
    }

    /**
     * Where the calls should be going at this moment: the planned member
     * (null = the default number), the number that means, and — when that
     * member's Desk GSM is no phone number, so the calls go to the default
     * number instead — who it is (issue #1260). One function for the
     * scheduled transition, the hourly check and the dashboard.
     *
     * `previous_member_id` is the holder before that one, from the same
     * planning and roster snapshot as `member_id`: a scheduled transition
     * needs the PAIR to be consistent, since the handover notices are gated
     * on the two being different people (review of #1375).
     *
     * `date` is the planning day that governs the line at this moment —
     * yesterday's until the changeover hour.
     *
     * @return array{
     *   date: string,
     *   member_id: ?int,
     *   previous_member_id: ?int,
     *   number: ?string,
     *   unreachable_member_id: ?int
     * }
     */
    public function expectedDestination(int $scoutYearId): array
    {
        $target = $this->onCallService->resolveExpectedTargetAt(
            $this->now(),
            array_column($this->settingsService->getStaffOptions($scoutYearId), 'member_id')
        );
        $memberId = $target['member_id'];
        $destination = $this->redirectService->resolveDestination($memberId, $scoutYearId);

        return [
            'date' => $target['date'],
            'member_id' => $memberId,
            'previous_member_id' => $target['previous_member_id'],
            'number' => $destination['number'],
            'unreachable_member_id' => $destination['unreachable_member_id'],
        ];
    }

    /**
     * @param string $trigger what asked, for the journal (« planning »,
     *        « default_number », « hourly », « retry »)
     * @return array{
     *   status: string,
     *   expected_member_id: ?int,
     *   expected_number: ?string,
     *   unreachable_member_id: ?int
     * }
     */
    public function reconcile(int $scoutYearId, string $trigger): array
    {
        $provider = $this->providerConfigService->getActiveProvider();
        if ($provider === null) {
            return [
                'status' => self::NOT_CONFIGURED,
                'expected_member_id' => null,
                'expected_number' => null,
                'unreachable_member_id' => null,
            ];
        }

        $expected = $this->expectedDestination($scoutYearId);
        $simulated = $this->providerConfigService->isSimulatedProviderActive();
        $outcome = static fn(string $status): array => [
            'status' => $simulated && in_array($status, [self::ALIGNED, self::CORRECTED], true)
                ? self::SIMULATED : $status,
            'expected_member_id' => $expected['member_id'],
            'expected_number' => $expected['number'],
            'unreachable_member_id' => $expected['unreachable_member_id'],
        ];

        // The Desk fact about whoever is on duty, whether or not the line has
        // to move and whether or not there is anywhere to move it to (issue
        // #1260): the line may already sit on the default number, in which
        // case apply() never runs, or there may be no default number at all,
        // in which case nothing below can fix it — and the chefs d'unité
        // still have to be told once and the attention point raised. It
        // reads nothing from the operator, so an outage does not delay it.
        $this->redirectService->noteUnreachablePlannedMember($expected['unreachable_member_id'], $scoutYearId);
        // Whether there is anywhere to send the calls at all (issue #2039):
        // alerted once per episode, and closed as soon as there is.
        $this->redirectService->noteDestination($expected['number'] !== null, $scoutYearId);
        // The duties of the coming days the planning gives somebody no
        // longer in the list (issue #1520) — told before the day comes, not
        // discovered on it. Read from the planning and the roster alone.
        $this->redirectService->noteUncoveredDuties(
            $this->uncoveredDutiesFrom($expected['date'], $scoutYearId),
            $scoutYearId
        );

        if ($expected['number'] === null) {
            // Nobody on duty and no usable default number: a configuration
            // gap, not something a provider call can fix. noteDestination()
            // above alerted the chefs d'unité; this says it once per pass,
            // in the journal, and leaves the line alone.
            $this->journalService->log(
                'sos_staff',
                'redirect_reconcile_no_destination',
                'warning',
                'Contrôle de la redirection SOS : aucun destinataire valide (ni garde, ni numéro par défaut).',
                ['trigger' => $trigger]
            );
            return $outcome(self::NO_DESTINATION);
        }

        try {
            $live = $provider->readForwardingState();
        } catch (ProviderException $e) {
            $this->journalService->log(
                'sos_staff',
                'redirect_reconcile_unreadable',
                'warning',
                "Contrôle de la redirection SOS : l'état n'a pas pu être lu chez l'opérateur.",
                ['trigger' => $trigger, 'exception_class' => $e::class]
            );
            // An operator the site cannot even read is an outage like a
            // refused change: nothing it does reaches the line. Same
            // attention point, same once-per-outage alert (review of #1135).
            $this->redirectService->reportUnreadableLine($scoutYearId);
            return $outcome(self::UNREADABLE);
        }

        if (PhoneNumber::normalize($expected['number']) === null) {
            // The destination number — since #1260 only ever the default
            // number, a person's own GSM having been set aside — is no phone
            // number (issue #1125). apply() would refuse it and alert every chef d'unité
            // on every hourly pass; the attention point names the member
            // until Desk is corrected, and the line stays where it is.
            //
            // Checked after the operator answered, not before (review of
            // #1194): an operator that can be read is no longer in an
            // outage, and a failure recorded for one earlier must not stay
            // up — nor mute the alert of the next real outage — for as long
            // as Desk holds the wrong GSM.
            $this->settingsService->recordRedirectOutcome(false, $this->now());
            $this->journalService->log(
                'sos_staff',
                'redirect_reconcile_unusable_number',
                'warning',
                "Contrôle de la redirection SOS : le GSM du destinataire prévu n'est pas un numéro valide.",
                ['trigger' => $trigger, 'expected_member_id' => $expected['member_id']]
            );
            return $outcome(self::UNUSABLE_NUMBER);
        }

        if ($live->active && PhoneNumber::same($live->number, $expected['number'])) {
            // Read from the operator just now: whatever failure was
            // recorded earlier, the line is where it should be.
            $this->settingsService->recordRedirectOutcome(false, $this->now());
            return $outcome(self::ALIGNED);
        }

        // Who the line is leaving, for the « fin de garde » notice. Not the
        // holder of the default number when the line sits on it: that is
        // nobody's duty — the scheduled path passes null for such a day too
        // — and the default number is always some Staff d'U member's own
        // mobile, so a lookup by number alone would find them every time.
        $previousMemberId = null;
        if (
            $live->active
            && $live->number !== null
            && !PhoneNumber::same($live->number, $this->settingsService->getDefaultNumber($scoutYearId))
        ) {
            foreach ($this->settingsService->getStaffOptions($scoutYearId) as $option) {
                if (PhoneNumber::same($option['mobile'], $live->number)) {
                    $previousMemberId = (int) $option['member_id'];
                    break;
                }
            }
        }

        $this->journalService->log(
            'sos_staff',
            'redirect_drift_detected',
            'warning',
            $live->active
                ? 'La redirection SOS ne correspond pas au planning : correction.'
                : "La redirection SOS n'est pas active : réactivation.",
            [
                'trigger' => $trigger,
                'expected_member_id' => $expected['member_id'],
                // Who the line is leaving — null when it sat on the
                // default number, or on nobody the roster knows.
                'previous_member_id' => $previousMemberId,
                // Why the line goes where it goes (issue #1448): the
                // planning, or the step of the default number's resolution
                // that answered — the page and the scheduled path resolve
                // it the same way, and this is what lets a correction that
                // looks wrong be read. Ids and a word, never a number.
                // A planned member whose GSM is no number (#1260) keeps
                // member_id, but the calls go to the default number: its
                // resolution is what explains where the line goes.
                'resolution' => $expected['member_id'] !== null && $expected['unreachable_member_id'] === null
                    ? 'planning'
                    : ($this->settingsService->resolveDefaultNumber($scoutYearId)['resolution'] ?? null),
            ]
        );

        try {
            $this->redirectService->apply($expected['member_id'], $previousMemberId, $scoutYearId);
        } catch (SosException) {
            // Already journaled, recorded for the attention page and
            // alerted inside apply().
            return $outcome(self::FAILED);
        }

        return $outcome(self::CORRECTED);
    }

    /**
     * The uncovered duties from the planning day that governs the line now,
     * over UNCOVERED_LOOKAHEAD_DAYS more days.
     *
     * @return array<int, array{date: string, member_id: int}>
     */
    private function uncoveredDutiesFrom(string $fromDate, int $scoutYearId): array
    {
        $from = DateInput::requireFromStorage($fromDate, 'sos_staff planning day');

        return $this->onCallService->uncoveredDuties(
            $fromDate,
            $from->modify('+' . self::UNCOVERED_LOOKAHEAD_DAYS . ' days')->format('Y-m-d'),
            array_column($this->settingsService->getStaffOptions($scoutYearId), 'member_id')
        );
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();
    }
}
