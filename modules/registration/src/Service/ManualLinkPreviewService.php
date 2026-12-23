<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Import\MemberRepository;
use Core\Member\MemberEmailRepository;
use Core\Member\NameDobKey;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;

/**
 * Reads what a manual link would do, and writes nothing (issue #2029).
 *
 * A Desk number alone used to be enough to turn the request's confirmed
 * addresses into logins on the member, health record included: an admin
 * who recognised « Léa » behind « Lea » handed her record to whoever had
 * filed the request. The page now shows both sides first, and
 * `RegistrationRequestController::confirmLink()` asks this service again
 * before it writes, so a confirmation always bears on what is true then.
 */
class ManualLinkPreviewService
{
    public const UNKNOWN_NUMBER = 'Aucun membre importé de Desk ne correspond à ce numéro de tiers.';
    public const ALREADY_LINKED = 'Ce membre est déjà lié à une autre demande d\'inscription.';

    public function __construct(
        private MemberRepository $members,
        private RegistrationRequestRepository $requests,
        private ImportedMemberRepository $importedMembers,
        private RegistrationSecondaryEmailRepository $secondaryEmails,
        private MemberEmailRepository $memberEmails
    ) {
    }

    /**
     * @throws RegistrationException when the number designates nobody, or a
     *         member another request is linked to
     */
    public function preview(RegistrationRequest $request, string $deskId): ManualLinkPreview
    {
        $deskId = trim($deskId);
        $found = $deskId !== '' ? $this->members->findByDeskId($deskId) : null;
        if ($found === null) {
            throw new RegistrationException(self::UNKNOWN_NUMBER);
        }
        $memberId = $found['id'];
        $linked = $this->requests->findByLinkedMemberId($memberId);
        if ($linked !== null && $linked->id !== $request->id) {
            throw new RegistrationException(self::ALREADY_LINKED);
        }

        if ($request->status === RegistrationRequest::STATUS_ENCODED && $request->linkedMemberId !== $memberId) {
            throw new RegistrationException(MigrationService::ALREADY_ENCODED);
        }

        $identity = $this->importedMembers->findIdentity($memberId);
        $member = $identity['member'] ?? null;

        return new ManualLinkPreview(
            memberId: $memberId,
            deskId: $deskId,
            member: $member,
            memberSince: $identity['since'] ?? null,
            // The exact key's own comparison: an accent IS a difference
            // here, since it is what the person linking has to judge.
            nameDiffers: $member === null || NameDobKey::normalize($member->lastName, $member->firstName, '')
                !== NameDobKey::normalize($request->childLastName, $request->childFirstName, ''),
            birthDateDiffers: trim((string) $member?->birthDate) !== trim($request->birthDate),
            predatesRequest: $this->importedMembers->existedBefore(
                $memberId,
                $request->scoutYearId,
                $request->receivedAt
            ),
            addresses: $this->addressesToTakeOver($request->id, $memberId)
        );
    }

    /**
     * The very rows MigrationService::migrate() would turn into logins.
     *
     * @return array<int, string>
     */
    private function addressesToTakeOver(int $requestId, int $memberId): array
    {
        $addresses = [];
        foreach ($this->secondaryEmails->findByRequest($requestId) as $address) {
            if ($address->isValid()
                && $this->memberEmails->findByMemberAndEmail($memberId, $address->email) === null
            ) {
                $addresses[$address->id] = $address->email;
            }
        }

        return $addresses;
    }
}
