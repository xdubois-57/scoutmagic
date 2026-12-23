<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Journal\JournalService;
use Core\Member\MemberEmailService;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Modules\Registration\Repository\DecisionAuthor;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;

/**
 * The one migration path both automatic reconciliation (Service\
 * ReconciliationService) and manual linking by Desk tiers number
 * (Controller\RegistrationRequestController::link()) go through — module
 * spec: "un seul chemin de code, pas deux". Not a plain status change:
 * confirmed secondary emails move to the real member (Core\Member\
 * MemberEmailRepository) so a parent never loses the tracking access they
 * just configured, identity data itself never migrates (Desk stays
 * authoritative), and the whole thing runs inside one DB transaction so a
 * partial failure never leaves the status flipped without the emails
 * having moved (module spec's own pitfall). The pre-migration checks are
 * also idempotent-safe: calling migrate() again for a request already
 * encoded to the same member is a no-op, so a retried call after a prior
 * failure is always safe to just re-run.
 */
class MigrationService
{
    /** A request linked to one member is never moved to another. */
    public const ALREADY_ENCODED = 'Cette demande est déjà liée à un autre membre.';

    public function __construct(
        private \PDO $pdo,
        private RegistrationRequestRepository $requestRepository,
        private RegistrationSecondaryEmailRepository $secondaryEmailRepository,
        private MemberEmailRepository $memberEmailRepository,
        private JournalService $journalService,
        private ?MemberEmailService $memberEmails = null
    ) {
    }

    /**
     * $actorUserAccountId is the account linking the request by hand
     * (issue #1456), journaled with the migration; null for the automatic
     * reconciliation, which nobody triggers on purpose. Encoding an
     * accepted request carries out its acceptance and is no decision of
     * its own, so the request's last decision stays the acceptance's. A
     * manual link of a request that was NOT accepted makes it one, and is
     * recorded as the request's last decision.
     *
     * $takeOverSecondaryEmailIds names the secondary addresses that may
     * become logins on the member — the ones the person linking by hand
     * was shown and chose to take over (issue #2029), an empty list for a
     * link without any. Null, the automatic reconciliation's, takes every
     * confirmed one. An address not confirmed is never taken over, named
     * or not.
     *
     * @param array<int>|null $takeOverSecondaryEmailIds
     * @return bool false when the request was already linked to that very
     *         member: nothing was done, and no choice given here applied
     * @throws RegistrationException when $memberId is already linked to a
     *         different request, or the request to a different member
     * @throws \PDOException on a write the database refuses — among them
     *         the duplicate key of UNIQUE idx_rr_linked_member, when another
     *         request links $memberId between the check above and the
     *         UPDATE (the transaction is rolled back first)
     */
    public function migrate(
        int $requestId,
        int $memberId,
        ?int $actorUserAccountId,
        ?array $takeOverSecondaryEmailIds = null
    ): bool {
        $request = $this->requestRepository->findById($requestId);
        if ($request === null) {
            throw new RegistrationException('Demande introuvable.');
        }

        if ($this->isLinkedTo($request, $memberId)) {
            return false;
        }

        $existingLink = $this->requestRepository->findByLinkedMemberId($memberId);
        if ($existingLink !== null && $existingLink->id !== $requestId) {
            throw new RegistrationException('Ce membre est déjà lié à une autre demande d\'inscription.');
        }

        $this->pdo->beginTransaction();
        $added = [];
        try {
            // Judged again on the locked row: a page left open while an
            // import or another admin linked the request must not move it,
            // nor leave logins on two members (issue #2029).
            $this->requestRepository->lockStatusForDecision($requestId);
            $request = $this->requestRepository->findById($requestId);
            if ($request === null) {
                throw new RegistrationException('Demande introuvable.');
            }
            if ($this->isLinkedTo($request, $memberId)) {
                $this->pdo->rollBack();

                return false;
            }
            foreach ($this->secondaryEmailRepository->findByRequest($requestId) as $secondaryEmail) {
                $chosen = $takeOverSecondaryEmailIds === null
                    || in_array($secondaryEmail->id, $takeOverSecondaryEmailIds, true);
                if (!$chosen || !$secondaryEmail->isValid()) {
                    continue;
                }
                if ($this->memberEmailRepository->findByMemberAndEmail($memberId, $secondaryEmail->email) === null) {
                    $this->memberEmailRepository->create(
                        $memberId,
                        $secondaryEmail->email,
                        MemberEmail::SOURCE_MANUAL,
                        MemberEmail::STATUS_VALID,
                        null,
                        null
                    );
                    $added[] = $secondaryEmail->email;
                }
            }

            $this->requestRepository->linkToMemberAndEncode(
                $requestId,
                $memberId,
                new \DateTimeImmutable(),
                $request->status !== RegistrationRequest::STATUS_ACCEPTED
                    ? DecisionAuthor::now($actorUserAccountId)
                    : null
            );

            // `security`, as an ordinary added address is (`member_email_added`):
            // each address taken over is a login on the member's record. How
            // many, never which (issue #2029). Before the commit: no access is
            // granted without its line in the journal.
            $this->journalService->log(
                'registration',
                'registration_request_migrated',
                'security',
                "Demande d'inscription migrée vers un membre existant",
                ['request_id' => $requestId, 'member_id' => $memberId, 'addresses_taken_over' => count($added)],
                $actorUserAccountId
            );

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // After the commit: an alert about a rolled-back address would be false.
        foreach ($added as $address) {
            $this->memberEmails?->reportAddressAdded($memberId, $address);
        }

        return true;
    }

    /** @throws RegistrationException when it is linked to another member */
    private function isLinkedTo(RegistrationRequest $request, int $memberId): bool
    {
        if ($request->status !== RegistrationRequest::STATUS_ENCODED) {
            return false;
        }
        if ($request->linkedMemberId !== $memberId) {
            throw new RegistrationException(self::ALREADY_ENCODED);
        }

        return true;
    }
}
