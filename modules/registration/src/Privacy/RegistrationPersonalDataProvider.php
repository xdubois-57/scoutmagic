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
use Core\Privacy\RetentionActivity;
use Core\Scheduler\TaskContext;
use Modules\Registration\Repository\RegistrationPrivacyRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmail;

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
 * - **A follow-up address** on another family's request (issue #2103,
 *   maintainer's decisions of 26 December 2026) never makes the request
 *   the person's. Confirmed, the person is a party to it: the copy holds
 *   it, under its own heading, and the erasure removes the address alone.
 *   Not confirmed or no longer active, the copy holds the address and
 *   nothing of the request; the erasure removes the address alone.
 *
 * And the retention purge ({@see RetentionActivity}) leaves a person alone
 * while a request of theirs is in progress (pending or accepted), or was
 * encoded since its cutoff. A refused or withdrawn request keeps nobody:
 * anybody can file one (maintainer's decisions of 26 December 2026).
 */
final class RegistrationPersonalDataProvider implements PersonalDataProvider, RetentionActivity
{
    private const REQUESTS = 'registration_requests';
    private const SIBLING_LINKS = 'sibling_links';
    private const MEMBER_ROWS = 'reenrollments_and_passages';
    private const FRIEND_WISHES = 'friend_wishes_naming';
    private const SHARED_ADDRESS_REQUESTS = 'requests_on_shared_address';
    private const FOLLOW_UP_ADDRESSES = 'follow_up_addresses';

    /** What a follow-up address's copy leaves out of another family's request. */
    private const STAFF_ONLY_FIELDS = ['Notes internes du Staff d\'unité', 'Motif du refus'];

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

    /**
     * A request found because the person is its confirmed follow-up
     * address is said to be someone else's, in so many words (issue #2103):
     * the superadmin who reviews the copy must see it is another family's.
     */
    private const FOLLOW_UP_TITLE = 'Demandes d\'inscription d\'une autre famille dont vous êtes l\'adresse de suivi';
    private const FOLLOW_UP_NOTE = 'Ces demandes ont été déposées par une autre personne, qui a indiqué votre adresse '
        . 'pour suivre la demande et que vous avez confirmée. Elles restent les siennes : l\'effacement de vos données '
        . 'retire seulement votre adresse.';
    private const UNCONFIRMED_TITLE = 'Adresses de suivi non confirmées sur la demande d\'une autre famille';
    private const UNCONFIRMED_NOTE = 'Une autre personne a indiqué votre adresse sur sa demande d\'inscription, sans '
        . 'que vous l\'ayez confirmée ou après que vous l\'avez désactivée : rien de cette demande ne vous est '
        . 'communiqué, et l\'effacement de vos données retire seulement votre adresse.';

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
        $followUps = $this->repository->secondaryAddressesOf(
            $this->emailIndexes($subject),
            array_map(static fn(RegistrationRequest $r): int => $r->id, $requests)
        );
        $confirmed = array_values(array_filter(array_map(
            fn(array $row): ?RegistrationRequest => $row['status'] === RegistrationSecondaryEmail::STATUS_VALID
                ? $this->requests->findById($row['request_id'])
                : null,
            $followUps
        )));
        $unconfirmed = array_values(array_filter(
            $followUps,
            static fn(array $row): bool => $row['status'] !== RegistrationSecondaryEmail::STATUS_VALID
        ));

        return new PersonalDataExport([
            new PersonalDataBlock(
                'Demandes d\'inscription',
                array_map(self::requestRecord(...), $requests),
                self::STAFF_TEXT_WITHHELD
            ),
            new PersonalDataBlock(
                self::FOLLOW_UP_TITLE,
                array_map(self::followUpRecord(...), $confirmed),
                self::FOLLOW_UP_NOTE
            ),
            new PersonalDataBlock(
                self::UNCONFIRMED_TITLE,
                array_map(self::unconfirmedRecord(...), $unconfirmed),
                self::UNCONFIRMED_NOTE
            ),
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
        $followUps = $this->repository->secondaryAddressesOf($this->emailIndexes($subject), $requestIds);
        if ($members === [] && $requestIds === [] && $toCheck === [] && $followUps === []) {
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
            new ErasurePreviewLine(
                self::FOLLOW_UP_ADDRESSES,
                'Votre adresse comme adresse de suivi sur la demande d\'inscription d\'une autre famille : '
                    . 'l\'adresse est retirée, la demande reste à cette famille',
                ErasureAction::Delete,
                count($followUps)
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
        if ($plan->covers(self::FOLLOW_UP_ADDRESSES)) {
            // Read before the person's own requests go: an address on one
            // of them goes with it, and is not counted twice.
            $deleted += $this->repository->deleteSecondaryAddresses(array_column(
                $this->repository->secondaryAddressesOf($this->emailIndexes($subject), $requestIds),
                'id'
            ));
        }
        if ($plan->covers(self::REQUESTS)) {
            $deleted += $this->repository->deleteRequests($requestIds);
        }
        if ($plan->covers(self::MEMBER_ROWS)) {
            $deleted += $this->repository->deleteMemberRowsOf($members);
        }

        return new ErasureResult($deleted, $anonymised);
    }

    public function isActiveSince(PrivacySubject $subject, \DateTimeImmutable $since): bool
    {
        return $this->repository->hasRequestSince(
            $subject->memberIds(),
            $this->emailIndexes($subject),
            $subject->nameDobKeys(),
            $since,
            [RegistrationRequest::STATUS_PENDING, RegistrationRequest::STATUS_ACCEPTED],
            RegistrationRequest::STATUS_ENCODED
        );
    }

    /**
     * A follow-up address nobody confirmed, or one deactivated: its own state
     * and date, nothing of the request it was typed on (issue #2103).
     *
     * @param array{status: string, created_at: string} $row
     * @return array<string, string>
     */
    private static function unconfirmedRecord(array $row): array
    {
        return [
            'État de l\'adresse' => $row['status'] === RegistrationSecondaryEmail::STATUS_PENDING
                ? 'Jamais confirmée'
                : 'Désactivée',
            'Ajoutée le' => $row['created_at'],
        ];
    }

    /**
     * Another family's request, as its confirmed follow-up address sees it
     * (PR #2107 review): never what is the staff's alone — the refusal
     * reason, which a family never sees (#843 D6), nor whether the staff
     * wrote a note.
     *
     * @return array<string, ?string>
     */
    private static function followUpRecord(RegistrationRequest $r): array
    {
        return array_diff_key(self::requestRecord($r), array_flip(self::STAFF_ONLY_FIELDS));
    }

    /** @return array<string, ?string> */
    private static function requestRecord(RegistrationRequest $r): array
    {
        return [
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
        ];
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
