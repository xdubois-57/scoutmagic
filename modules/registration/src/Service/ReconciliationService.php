<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Database\ConstraintViolation;
use Core\Journal\JournalService;
use Modules\Registration\Api\ReconciliationTrigger;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;

/**
 * Confronts every 'accepted' request for a scout year against the members
 * that year's Desk import just produced (module spec). Comparison is
 * entirely blind-index based: only the small, year-scoped set of freshly
 * imported member_years rows is decrypted (unavoidable — their blind index
 * doesn't exist yet), by Repository\ImportedMemberRepository, to compute a
 * comparable index; this class then does a plain in-memory lookup against
 * the accepted requests' own
 * (already-stored) blind indexes — never a decrypt loop over
 * registration_requests, and never every historical year at once.
 *
 * Exactly one request matching exactly one member migrates automatically
 * (Service\MigrationService — the same path a manual link uses). Zero
 * matches leaves the request 'accepted' (counted on the management
 * dashboard as « Acceptées, pas encore dans Desk », and linked by hand from
 * its fiche, « Lier à un membre Desk »). More than one match on EITHER side is refused
 * outright — module spec: real homonym/twin cases exist, and guessing
 * wrong is worse than asking a human. The journal entry for that case
 * carries counts and ids only, never a name (SECURITY.md §11).
 *
 * A single match whose member is already linked to another request is
 * refused the same way (issue #1434): journaled with ids only, and the
 * next request is reconciled.
 *
 * So is a single match whose member EXISTED BEFORE the request was filed
 * (issue #1518): a request in the name of a child who is already a member
 * is somebody's guess at a name and a birthday, and linking it would turn
 * its confirmed secondary addresses into logins on that child's record.
 * The public form refuses such a request (Service\ExistingMemberGuard);
 * this is the same rule at the moment of the link, for a request that got
 * in some other way — filed before that refusal existed, reopened by a
 * chief, or naming a child whose only earlier row is not active. Left to a
 * person, who links it from the fiche if it is genuine.
 *
 * A request of a past scout year is never linked here either (issue #1936):
 * that year is consultation only, and encoding a request changes its state.
 * The year check is a closure — RequestDecisionService::isDecidableYear() in
 * production — so this class does not depend on the decision service.
 */
class ReconciliationService implements ReconciliationTrigger
{
    public function __construct(
        private ImportedMemberRepository $importedMembers,
        private RegistrationRequestRepository $requestRepository,
        private MigrationService $migrationService,
        private JournalService $journalService,
        private \Closure $isDecidableYear
    ) {
    }

    public function reconcileForYear(int $scoutYearId): void
    {
        $accepted = $this->requestRepository->findAcceptedIdsAndBlindIndexForYear($scoutYearId);
        if ($accepted === []) {
            return;
        }

        /** @var array<string, array<int>> $requestIdsByBlind */
        $requestIdsByBlind = [];
        foreach ($accepted as $row) {
            $requestIdsByBlind[$row['name_dob_blind_index']][] = $row['id'];
        }

        /** @var array<string, array<int>> $memberIdsByBlind */
        $memberIdsByBlind = [];
        foreach ($this->importedMembers->findNameDobBlindIndexesForYear($scoutYearId) as $member) {
            $memberIdsByBlind[$member['name_dob_blind_index']][] = $member['member_id'];
        }

        foreach ($requestIdsByBlind as $blindIndex => $requestIds) {
            $memberIds = $memberIdsByBlind[$blindIndex] ?? [];
            if ($memberIds === []) {
                continue;
            }

            if (count($memberIds) > 1 || count($requestIds) > 1) {
                $this->journalService->log(
                    'registration',
                    'registration_reconciliation_ambiguous',
                    'info',
                    'Correspondance ambiguë avec Desk : plusieurs correspondances possibles, aucun lien automatique',
                    ['request_ids' => $requestIds, 'member_ids' => $memberIds]
                );
                continue;
            }

            // A member is the target of one request only (UNIQUE
            // idx_rr_linked_member), and an older, encoded request stays
            // linked for two years: a family that fills the public form
            // again instead of re-enrolling produces a second, accepted
            // request for the same child (issue #1434). Like the ambiguous
            // case, it is journaled and left to a person — and the loop
            // goes on, so one such request never stops the others.
            $existingLink = $this->requestRepository->findByLinkedMemberId($memberIds[0]);
            if ($existingLink !== null && $existingLink->id !== $requestIds[0]) {
                $this->journalAlreadyLinked($requestIds[0], $existingLink->id, $memberIds[0]);
                continue;
            }

            // The request was read a moment ago: one deleted since has
            // nothing left to link, and migrate() would refuse it anyway.
            $request = $this->requestRepository->findById($requestIds[0]);
            if ($request === null) {
                continue;
            }
            // A request of a past scout year is consultation only: linking it
            // would encode it, a change of state like any decision (issue #1936).
            if (!($this->isDecidableYear)($request->scoutYearId)) {
                continue;
            }
            // Ordinarily never true: a new child's member record is created
            // by the import that follows the request.
            if ($this->importedMembers->existedBefore($memberIds[0], $request->scoutYearId, $request->receivedAt)) {
                $this->journalService->log(
                    'registration',
                    'registration_reconciliation_member_predates_request',
                    'warning',
                    'Correspondance avec Desk non liée : ce membre existait déjà avant le dépôt de la demande '
                        . 'd\'inscription',
                    ['request_id' => $requestIds[0], 'member_id' => $memberIds[0]]
                );
                continue;
            }

            try {
                // The automatic match: nobody linked it by hand (#1456).
                $this->migrationService->migrate($requestIds[0], $memberIds[0], null);
            } catch (RegistrationException | \PDOException $e) {
                // Linked by a concurrent request after the check above: the
                // same case, the same treatment. Before migrate()'s own
                // check it is its RegistrationException; between that check
                // and its UPDATE, the UNIQUE idx_rr_linked_member refuses
                // the write with a duplicate key (review of #1552). Any
                // other database error is not this case and goes up.
                if ($e instanceof \PDOException && !ConstraintViolation::isDuplicateKey($e)) {
                    throw $e;
                }
                // An admin linked this very request to somebody else in the
                // meantime (#2029): their decision stands, the others go on.
                $current = $this->requestRepository->findById($requestIds[0]);
                if ($current !== null && $current->status === RegistrationRequest::STATUS_ENCODED) {
                    continue;
                }
                $raced = $this->requestRepository->findByLinkedMemberId($memberIds[0]);
                if ($raced === null || $raced->id === $requestIds[0]) {
                    throw $e;
                }
                $this->journalAlreadyLinked($requestIds[0], $raced->id, $memberIds[0]);
            }
        }
    }

    private function journalAlreadyLinked(int $requestId, int $linkedRequestId, int $memberId): void
    {
        $this->journalService->log(
            'registration',
            'registration_reconciliation_already_linked',
            'warning',
            'Correspondance avec Desk non liée : ce membre est déjà lié à une autre demande d\'inscription',
            ['request_id' => $requestId, 'linked_request_id' => $linkedRequestId, 'member_id' => $memberId]
        );
    }
}
