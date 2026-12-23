<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\ScoutYear\ScoutYearResolver;
use Modules\Registration\Repository\ImportedMemberRepository;

/**
 * « Is the child of this request already a member of the unit? » — asked
 * before any request is filed, by the public form and by the import of an
 * old site's requests alike (issue #1518, SECURITY.md §16).
 *
 * A request filed in the name of a child who is already a member used to
 * be linked to that child at the next Desk import, on the name and the
 * date of birth alone, and its confirmed secondary addresses became login
 * identities of that child: whoever knew a child's name and birthday could
 * reach their record and their health record. A child who is already a
 * member re-enrols; they never need a new request.
 *
 * **Against which members.** The ACTIVE members of the current public year
 * AND of the request's own year. A request is normally filed for the next
 * year, which nobody has imported yet: compared with its own year only,
 * the check would see nothing at the moment it matters.
 *
 * **On what.** Surname AND first name AND date of birth
 * — never a name alone: two children may share one — whatever the spelling
 * (`Core\Member\NameDobKey::spelling()`, issue #2029): accents, hyphens,
 * apostrophes and spaces do not count. A request that got in as « Lea »
 * for « Léa » was one an admin would link by hand. Anything further away
 * is accepted, and named to the admin by {@see ResemblingMemberFinder}.
 *
 * The answer reveals whether a child is a member to whoever types a name
 * and a date of birth. The maintainer accepted that; SECURITY.md §16 says
 * what bounds it and what would make it unacceptable.
 */
class ExistingMemberGuard
{
    /**
     * What the family reads on the public form. Names nobody: the visitor
     * typed the child's name, and it is not repeated back to them.
     */
    public const MESSAGE = 'Cet enfant est déjà membre de l\'unité : une nouvelle demande d\'inscription n\'est pas '
        . 'nécessaire. Pour l\'année prochaine, répondez à la réinscription depuis l\'Espace membres (page '
        . '« Réinscription »), ou contactez le Staff d\'Unité.';

    /** The reason the import report gives for a request it leaves out. */
    public const IMPORT_REASON = 'Enfant déjà membre de l\'unité';

    public function __construct(
        private ImportedMemberRepository $members,
        private ScoutYearResolver $scoutYearResolver
    ) {
    }

    public function isAlreadyMember(
        int $requestScoutYearId,
        string $childLastName,
        string $childFirstName,
        string $birthDate
    ): bool {
        return $this->members->hasActiveMemberNamed(
            $childLastName,
            $childFirstName,
            $birthDate,
            [(int) $this->scoutYearResolver->getCurrentPublicYear()['id'], $requestScoutYearId]
        );
    }

    /**
     * @throws RegistrationException with MESSAGE when the child is already
     *         a member
     */
    public function assertNotAlreadyMember(
        int $requestScoutYearId,
        string $childLastName,
        string $childFirstName,
        string $birthDate
    ): void {
        if ($this->isAlreadyMember($requestScoutYearId, $childLastName, $childFirstName, $birthDate)) {
            throw new RegistrationException(self::MESSAGE);
        }
    }
}
