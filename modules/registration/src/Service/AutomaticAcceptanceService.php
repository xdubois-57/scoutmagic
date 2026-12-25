<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Config\ScoutYearService;
use Core\Journal\JournalService;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;

/**
 * The automatic acceptance of the « Oui » requests (chantier #843, D7.2
 * and IT-10) — one pass, run by Task\AutoAcceptRequestsHandler.
 *
 * **Per scout year still open to a decision** — the current one and the
 * later ones, never a past year (R8) — and **per slot** (branch × year in
 * branch), **in queue order, one request at a time**: the slot's queue is
 * recomputed (Service\RecommendationService) after every acceptance, and
 * the next request to take is chosen by Service\AutomaticAcceptancePolicy::
 * nextAcceptable() — which stops at the first request that is not « Oui »,
 * never takes the slot past its capacity except for « Toujours Oui », and
 * leaves aside the requests filed before the date of effect.
 *
 * **Under a lock per slot** (RegistrationRequestRepository::
 * acquireAutoAcceptLock(), a named GET_LOCK with timeout 0): a second pass
 * reaching a slot another pass is working on leaves it to that one. Each
 * acceptance then reads the request's status under a row lock, in the
 * transaction of the decision, so a decision a chief took since the queue
 * was computed always wins — the site accepts only a request still
 * pending. Two passes close together, or overlapping, therefore accept a
 * request once.
 *
 * **The same door as a decision by hand**: RequestDecisionService::apply(),
 * flagged automatic — the status change, the cancellation of any
 * obsolete e-mail, and the acceptance e-mail planned by the automatic
 * sending (IT-09), all in one transaction. An acceptance whose e-mail
 * could not be planned is rolled back and ends the pass: an accepted
 * family is never left without an answer. Anything else unexpected about
 * one request is rolled back and journaled too, and leaves that slot to a
 * person; the other slots go on. So does a recommendation that cannot be
 * computed: that year is skipped for the pass — before its first slot, or
 * from the slot whose recomputation failed under its lock — journaled
 * once, and the next years are still processed.
 *
 * **Waitlists switched off elsewhere** (Configuration > Paramètres) switch
 * the automatic acceptance off at the next pass, as the box does at once.
 *
 * **The journal tells these acceptances apart**: the status change says
 * « acceptation automatique » (`automatic: true`), and a
 * `registration_request_auto_accepted` entry gives the slot, the rule and
 * the e-mail's due date — ids and codes only, nothing about the family.
 */
class AutomaticAcceptanceService
{
    /** Acceptances per pass: the pass re-arms at once after a full one. */
    public const MAX_ACCEPTANCES_PER_RUN = 50;

    private const ACCEPTED = 'accepted';
    private const NOT_PENDING = 'not_pending';
    private const FAILED = 'failed';
    private const UNPLANNED = 'unplanned';
    private const HELD = 'held';

    /**
     * Members a comparison of this pass could not read (issue #2076), by
     * compared scout year: the highest count a request met in that year,
     * since every request comparing it meets the same ones — so the pass's
     * report adds up the years, each once.
     *
     * @var array<int, int>
     */
    private array $unreadable = [];

    public function __construct(
        private AutomaticAcceptancePolicy $policy,
        private RecommendationService $recommendationService,
        private RequestDecisionService $decisionService,
        private RegistrationRequestRepository $requestRepository,
        private ScoutYearService $scoutYearService,
        private JournalService $journalService,
        private ResemblingMemberFinder $resemblingMembers
    ) {
    }

    /**
     * One pass. `accepted`: the requests accepted; `busy`: the slots left
     * to another pass holding their lock; `more`: the pass stopped at
     * MAX_ACCEPTANCES_PER_RUN with possibly more to take; `held`: the
     * requests left to a person because their child resembles an existing
     * member; `unreadable`: members they could not be compared with, their
     * record unreadable (issue #2076).
     *
     * @return array{accepted: int, busy: int, more: bool, held: int, unreadable: int}
     */
    public function run(): array
    {
        $outcome = ['accepted' => 0, 'busy' => 0, 'more' => false, 'held' => 0, 'unreadable' => 0];
        $this->unreadable = [];
        $this->switchOffWithoutWaitlists();
        $from = $this->policy->effectiveFrom();
        if ($from === null || !$this->policy->isActive()) {
            return $outcome;
        }

        foreach ($this->openYearIds() as $yearId) {
            $queues = $this->queuesFor($yearId);
            // A year whose recommendation cannot be computed is skipped;
            // the next one is still processed.
            if ($queues === null) {
                continue;
            }
            foreach ($queues as $slotKey => $queue) {
                // Nothing to take here: no lock to hold either.
                if (AutomaticAcceptancePolicy::nextAcceptable($queue, $from) === null) {
                    continue;
                }
                $budget = self::MAX_ACCEPTANCES_PER_RUN - $outcome['accepted'];
                $result = $this->processSlot($yearId, $slotKey, $from, $budget);
                $outcome['accepted'] += $result['accepted'];
                $outcome['held'] += $result['held'];
                $outcome['busy'] += $result['busy'] ? 1 : 0;
                if ($result['stop'] || $outcome['accepted'] >= self::MAX_ACCEPTANCES_PER_RUN) {
                    $outcome['more'] = !$result['stop'];
                    break 2;
                }
                // Its recommendation failed under the lock: the year's other
                // slots would only fail the same way.
                if ($result['skip_year']) {
                    continue 2;
                }
            }
        }

        $outcome['unreadable'] = array_sum($this->unreadable);
        // The pass's report (issue #2076): also when it took nothing but
        // left a request to a person, or could not read a member — the
        // reason a « Oui » request is still waiting.
        if ($outcome['accepted'] > 0 || $outcome['held'] > 0 || $outcome['unreadable'] > 0) {
            $this->journalService->log(
                'registration',
                'registration_requests_auto_accept_run',
                $outcome['unreadable'] > 0 ? 'warning' : 'info',
                'Acceptation automatique des demandes « Oui »'
                    . ($outcome['held'] > 0
                        ? ' : ' . $outcome['held'] . ' demande(s) laissée(s) à une personne, l\'enfant ressemblant '
                            . 'à un membre existant'
                        : '')
                    . ($outcome['unreadable'] > 0
                        ? ' ; ' . $outcome['unreadable'] . ' fiche(s) de membre illisible(s), non comparée(s)'
                        : ''),
                $outcome
            );
        }

        return $outcome;
    }

    /**
     * The slot $slotKey (« age branch id:year in branch ») of $yearId, under
     * its lock: take its next acceptable request, recompute, again, until
     * nothing is left to take or $budget is spent. `stop` ends the whole
     * pass — an acceptance whose e-mail could not be planned; `skip_year`
     * the rest of the year — a recomputation that failed.
     *
     * A request whose child resembles an existing member is left to a
     * person and passed over, as one whose child was already refused is:
     * the requests behind it are still taken (the maintainer's decision on
     * #2076).
     *
     * @return array{accepted: int, busy: bool, stop: bool, skip_year: bool, held: int}
     */
    private function processSlot(int $yearId, string $slotKey, \DateTimeImmutable $from, int $budget): array
    {
        [$ageBranchId, $yearInBranch] = array_map('intval', explode(':', $slotKey));
        if (!$this->requestRepository->acquireAutoAcceptLock($yearId, $ageBranchId, $yearInBranch)) {
            return ['accepted' => 0, 'busy' => true, 'stop' => false, 'skip_year' => false, 'held' => 0];
        }

        $accepted = 0;
        $tried = [];
        $held = [];
        $queues = null;
        $result = null;
        try {
            while ($accepted < $budget) {
                // Recomputed under the lock, after every decision: the queue
                // moves with each one, by hand or not. Not after a request
                // left to a person, which changes nothing (review of #2083).
                $queues = $queues !== null && $result === self::HELD ? $queues : $this->queuesFor($yearId);
                if ($queues === null) {
                    return [
                        'accepted' => $accepted, 'busy' => false, 'stop' => false, 'skip_year' => true,
                        'held' => count($held),
                    ];
                }
                $next = AutomaticAcceptancePolicy::nextAcceptable(
                    $queues[$slotKey] ?? [],
                    $from,
                    array_keys($held)
                );
                // A request already tried is never tried twice in a pass.
                if ($next === null || isset($tried[$next->requestId])) {
                    break;
                }
                $tried[$next->requestId] = true;
                $result = $this->acceptOne($next, $yearId);
                if ($result === self::UNPLANNED) {
                    return [
                        'accepted' => $accepted, 'busy' => false, 'stop' => true, 'skip_year' => false,
                        'held' => count($held),
                    ];
                }
                // HELD: left to a person, passed over for the rest of the pass.
                if ($result === self::HELD) {
                    $held[$next->requestId] = true;
                }
                // FAILED: this request needs a person — the slot waits for
                // it, the other slots go on.
                if ($result === self::FAILED) {
                    break;
                }
                // NOT_PENDING: decided by hand meanwhile — the recomputed
                // queue no longer holds it.
                if ($result === self::ACCEPTED) {
                    $accepted++;
                }
            }
        } finally {
            $this->requestRepository->releaseAutoAcceptLock($yearId, $ageBranchId, $yearInBranch);
        }

        return [
            'accepted' => $accepted, 'busy' => false, 'stop' => false, 'skip_year' => false, 'held' => count($held),
        ];
    }

    /**
     * The queues of $yearId, slot by slot (AutomaticAcceptancePolicy::
     * queuesBySlot()), or null when its recommendation cannot be computed —
     * journaled with the year and the error's class only. Only the
     * computation is contained here: an acceptance's own outcome is
     * acceptOne()'s, and an unplanned e-mail still ends the pass.
     *
     * @return array<string, array<int, Recommendation>>|null
     */
    private function queuesFor(int $yearId): ?array
    {
        try {
            return AutomaticAcceptancePolicy::queuesBySlot($this->recommendationService->forYear($yearId));
        } catch (\Throwable $e) {
            $this->journalService->log(
                'registration',
                'registration_auto_accept_recommendation_failed',
                'warning',
                "Acceptation automatique : la recommandation d'une année n'a pas pu être calculée, "
                    . 'ses demandes restantes sont laissées pour ce passage',
                ['scout_year_id' => $yearId, 'error' => $e::class]
            );

            return null;
        }
    }

    /**
     * Accepts the request $entry recommends, through the decision service,
     * if it is still pending once its row is locked.
     *
     * Anything unexpected on the way — a request that no longer decrypts,
     * a lock wait that times out — rolls that acceptance back and is
     * journaled with the error's class only; the pass goes on with the
     * other slots (FAILED), as one e-mail never stops the automatic
     * sending's batch (IT-09).
     *
     * @return string self::ACCEPTED, NOT_PENDING, FAILED, UNPLANNED or HELD
     */
    private function acceptOne(Recommendation $entry, int $yearId): string
    {
        try {
            return $this->requestRepository->transactional(function () use ($entry, $yearId): string {
                if ($this->requestRepository->lockStatusForDecision($entry->requestId)
                    !== RegistrationRequest::STATUS_PENDING
                ) {
                    return self::NOT_PENDING;
                }
                $request = $this->requestRepository->findById($entry->requestId);
                if ($request === null) {
                    return self::NOT_PENDING;
                }
                // A refusal of the same child committed since the queue was
                // computed: a person decides this one (issue #1936).
                if ($this->requestRepository->findEarlierRefusal($request) !== null) {
                    return self::NOT_PENDING;
                }
                // Its child resembles an existing member (issue #2076): a
                // person decides whether it is the same child. A member whose
                // record cannot be read is left out of the comparison and
                // counted in the pass's report, never a reason to stop.
                // The members read afresh for each request: one imported
                // during the pass is compared too (review of #2083).
                $this->resemblingMembers->forget();
                $resemblance = $this->resemblingMembers->check($request);
                // Each compared year counted once over the whole pass.
                foreach ($resemblance->unreadableByYear as $comparedYearId => $count) {
                    $this->unreadable[$comparedYearId] = max($this->unreadable[$comparedYearId] ?? 0, $count);
                }
                if ($resemblance->resembles()) {
                    return self::HELD;
                }

                // Taken by the site: no account (#1456).
                $dueAt = $this->decisionService->apply(
                    $request,
                    RequestDecisionService::DECISION_ACCEPT,
                    null,
                    null,
                    true
                );
                if ($dueAt === null) {
                    // Rolls the acceptance back: never a family accepted
                    // without its e-mail on its way.
                    throw new AutomaticAcceptanceUnplanned();
                }

                $this->journalService->log(
                    'registration',
                    'registration_request_auto_accepted',
                    'info',
                    "Demande d'inscription acceptée automatiquement (recommandation « Oui »)",
                    [
                        'request_id' => $entry->requestId,
                        'scout_year_id' => $yearId,
                        'age_branch_id' => $entry->ageBranchId,
                        'year_in_branch' => $entry->yearInBranch,
                        'rule' => $entry->kind,
                        'position' => $entry->position,
                        'decision_email_due_at' => $dueAt->format('Y-m-d H:i:s'),
                    ]
                );

                return self::ACCEPTED;
            });
        } catch (AutomaticAcceptanceUnplanned) {
            $this->journalService->log(
                'registration',
                'registration_request_auto_accept_unplanned',
                'warning',
                "Acceptation automatique interrompue : l'e-mail d'acceptation n'a pas pu être planifié, "
                    . "la demande reste en attente",
                ['request_id' => $entry->requestId]
            );

            return self::UNPLANNED;
        } catch (\Throwable $e) {
            $this->journalService->log(
                'registration',
                'registration_request_auto_accept_failed',
                'warning',
                "Acceptation automatique impossible pour une demande, qui reste en attente : à décider à la main",
                ['request_id' => $entry->requestId, 'error' => $e::class]
            );

            return self::FAILED;
        }
    }

    /**
     * Waitlists switched off where the « Décisions automatiques » box does
     * not see it — Configuration > Paramètres —: the automatic acceptance
     * is switched off as the box would have done, so that switching
     * waitlists back on never brings it back unnoticed.
     */
    private function switchOffWithoutWaitlists(): void
    {
        if ($this->policy->missingPrerequisite() !== AutomaticAcceptancePolicy::MISSING_WAITLIST
            || !$this->policy->switchOff()
        ) {
            return;
        }
        $this->journalService->log(
            'registration',
            'registration_auto_accept_switched_off',
            'warning',
            "Acceptation automatique des demandes « Oui » désactivée : la gestion des listes d'attente est coupée",
            []
        );
    }

    /**
     * The scout years still open to a decision — the dialog's own rule
     * (RequestDecisionService::isDecidableYear()): the current public year
     * and every later one, a past year being consultation only (R8).
     *
     * @return array<int, int>
     */
    private function openYearIds(): array
    {
        $ids = [];
        // Oldest first (getAll()'s order): the current year, then the next.
        foreach ($this->scoutYearService->getAll() as $year) {
            if ($this->decisionService->isDecidableYear($year['id'])) {
                $ids[] = $year['id'];
            }
        }

        return $ids;
    }
}
