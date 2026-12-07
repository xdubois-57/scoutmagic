<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Registration\Repository\RegistrationPrivacyRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;

/**
 * What the registration module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « registration », and section 5).
 *
 * - **Requests** found by the linked member or the name + birth-date key,
 *   or by an e-mail index while their child is no member, are deleted, open
 *   or closed, with everything that cascades from them. `linked_member_id`
 *   has no cascade.
 * - **A request found by an address alone whose child is another member**
 *   is a sibling's, sent from a family address: it is listed to be checked
 *   by hand and never erased automatically (maintainer decision of
 *   5 December 2026).
 * - **Sibling links** other families' requests make to the member have no
 *   cascade either; the link goes, the other request stays.
 * - **Re-enrolments, passage notes, section transfers** are deleted.
 * - **Friend wishes** of other children that name the member are
 *   anonymised: the wish stays, the name goes.
 */
final class RegistrationPersonalDataProvider implements PersonalDataProvider
{
    private const REQUESTS = 'registration_requests';
    private const SIBLING_LINKS = 'sibling_links';
    private const MEMBER_ROWS = 'reenrollments_and_passages';
    private const FRIEND_WISHES = 'friend_wishes_naming';
    private const SHARED_ADDRESS_REQUESTS = 'requests_on_shared_address';

    private const EMAIL_PURPOSE = 'registration_email';

    /**
     * The staff's free text about the child — internal notes, passage
     * notes — is said to exist, never copied: SECURITY.md keeps it out of
     * any copy. IT-11 (the copy that answers an access request) decided to
     * copy the core's notes on a member record with their text, and left
     * the modules' staff free texts, these included, withheld as before.
     */
    private const STAFF_TEXT_WITHHELD = 'Le contenu des notes écrites par le Staff d\'unité n\'est pas joint à cette '
        . 'copie : sa communication se décide lors de la demande d\'accès.';

    private RegistrationPrivacyRepository $repository;
    private RegistrationRequestRepository $requests;

    public function __construct(private TaskContext $context)
    {
        $pdo = $context->connection->getPdo();
        $this->repository = new RegistrationPrivacyRepository($pdo, $context->encryption);
        $this->requests = new RegistrationRequestRepository($pdo, $context->encryption);
    }

    public function moduleId(): string
    {
        return 'registration';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();
        $requests = array_values(array_filter(array_map(
            fn(int $id): ?RegistrationRequest => $this->requests->findById($id),
            $this->requestIdsOf($subject)
        )));
        $reenrollments = $this->repository->reenrollmentsOf($members);

        return new PersonalDataExport([
            new PersonalDataBlock('Demandes d\'inscription', array_map(static fn(RegistrationRequest $r): array => [
                'Reçue le' => $r->receivedAt->format('Y-m-d H:i'),
                'État' => $r->statusLabel(),
                'Parent' => $r->parentName,
                'Enfant' => trim($r->childFirstName . ' ' . $r->childLastName),
                'Date de naissance' => $r->birthDate,
                'Genre' => $r->gender,
                'Adresse' => trim($r->street . ' ' . $r->number . ', ' . $r->postalCode . ' ' . $r->city),
                'Adresse e-mail' => $r->email,
                'Téléphone' => $r->phone1,
                'Second téléphone' => $r->phone2,
                'Remarques' => $r->remarks,
                'Notes internes du Staff d\'unité' => $r->internalNotes === null || trim($r->internalNotes) === ''
                    ? 'non'
                    : 'oui',
                'Motif du refus' => $r->refusalReason,
            ], $requests), self::STAFF_TEXT_WITHHELD),
            new PersonalDataBlock('Réinscriptions', array_map(fn(array $row): array => [
                'Année scoute' => (string) $row['year_label'],
                'Réponse' => $row['decision'] === 'leaving' ? 'Ne revient pas' : 'Revient',
                'Commentaire de la famille' => $row['family_comment_encrypted'] === null
                    ? null
                    : $this->repository->familyComment($row['family_comment_encrypted']),
                'Amis souhaités' => implode(', ', $this->repository->friendNamesOf([(int) $row['id']])),
                'Répondu le' => (string) $row['answered_at'],
            ], $reenrollments)),
            new PersonalDataBlock('Notes de passage', array_map(static fn(array $row): array => [
                'Année scoute' => (string) $row['year_label'],
                'Note du Staff' => $row['has_staff_note'] ? 'oui' : 'non',
                'Mise à jour le' => (string) $row['updated_at'],
            ], $this->repository->passageNotesOf($members)), self::STAFF_TEXT_WITHHELD),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        $requestIds = $this->requestIdsOf($subject);
        $toCheck = $this->repository->addressOnlyRequestIdsOf($requestIds, $this->emailIndexes($subject));
        if ($members === [] && $requestIds === [] && $toCheck === []) {
            return ErasurePreview::none();
        }
        $memberRows = $this->repository->countMemberRowsOf($members);
        $wishes = $this->repository->friendWishesNaming($members, $requestIds);

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::REQUESTS,
                'Demandes d\'inscription, en cours ou clôturées, avec leurs adresses, mails et remarques',
                ErasureAction::Delete,
                count($requestIds)
            ),
            new ErasurePreviewLine(
                self::SIBLING_LINKS,
                'Mentions comme frère ou sœur dans la demande d\'une autre famille (la demande reste)',
                ErasureAction::Delete,
                $this->repository->countSiblingLinksOf($members, $requestIds)
            ),
            new ErasurePreviewLine(
                self::MEMBER_ROWS,
                'Réinscriptions, notes de passage et changements de section',
                ErasureAction::Delete,
                array_sum($memberRows)
            ),
            new ErasurePreviewLine(
                self::FRIEND_WISHES,
                'Souhaits d\'autres enfants d\'être avec vous : le souhait reste, votre nom n\'y figure plus',
                ErasureAction::Anonymise,
                count($wishes['reenrollment']) + count($wishes['request'])
            ),
            ErasurePreviewLine::toCheckByHand(
                self::SHARED_ADDRESS_REQUESTS,
                'Demandes d\'inscription d\'un autre enfant, envoyées depuis la même adresse e-mail',
                count($toCheck)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $requestIds = $this->requestIdsOf($subject);
        $deleted = 0;
        $anonymised = 0;

        // Wishes first: the ones on the person's own rows are excluded by
        // the very rows deleted next.
        if ($plan->covers(self::FRIEND_WISHES)) {
            $anonymised += $this->repository->anonymiseFriendWishes(
                $this->repository->friendWishesNaming($members, $requestIds)
            );
        }
        if ($plan->covers(self::SIBLING_LINKS)) {
            // Counted without the links of the person's own requests,
            // which their deletion takes along.
            $count = $this->repository->countSiblingLinksOf($members, $requestIds);
            $this->repository->deleteSiblingLinksOf($members);
            $deleted += $count;
        }
        if ($plan->covers(self::REQUESTS)) {
            $deleted += $this->repository->deleteRequests($requestIds);
        }
        if ($plan->covers(self::MEMBER_ROWS)) {
            $deleted += $this->repository->deleteMemberRowsOf($members);
        }

        return new ErasureResult($deleted, $anonymised);
    }

    /** @return list<int> */
    private function requestIdsOf(PrivacySubject $subject): array
    {
        return $this->repository->requestIdsOf(
            $subject->memberIds(),
            $this->emailIndexes($subject),
            $subject->nameDobKeys()
        );
    }

    /** @return list<string> */
    private function emailIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->context->encryption, self::EMAIL_PURPOSE);
    }
}
