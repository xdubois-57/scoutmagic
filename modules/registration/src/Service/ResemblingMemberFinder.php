<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Member\NameDobKey;
use Core\ScoutYear\ScoutYearResolver;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Modules\Registration\Repository\ImportedMember;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequest;

/**
 * The existing members a request's child resembles (issue #2029): what the
 * request's page warns about before anybody accepts or links it.
 *
 * The public form refuses the same child under any spelling
 * (`ExistingMemberGuard`). Everything further away is accepted there — it
 * may well be another child — and named here, to the admin only: a public
 * answer would tell a stranger more than the refusal already does.
 *
 * **What resembles.** Birth dates at most one day apart, AND the same
 * name once accents, hyphens, apostrophes and spaces are set aside, where
 *
 * - one side may carry words the other lacks (« Léa Marie », a second
 *   surname);
 * - surname and first name may be swapped.
 *
 * The same child exactly is included: a request filed before they became a
 * member, or before the form refused that spelling.
 *
 * **Against whom.** The active members of the current public year and of
 * the request's own, as the refusal does.
 */
class ResemblingMemberFinder
{
    public function __construct(
        private ImportedMemberRepository $members,
        private ScoutYearResolver $scoutYearResolver
    ) {
    }

    /** @return list<ImportedMember> each member once */
    public function find(RegistrationRequest $request): array
    {
        $publicYearId = (int) $this->scoutYearResolver->getCurrentPublicYear()['id'];
        $found = [];
        foreach (array_unique([$publicYearId, $request->scoutYearId]) as $scoutYearId) {
            foreach ($this->members->findActiveForYear($scoutYearId) as $member) {
                if (!isset($found[$member->memberId]) && $this->resembles($request, $member)) {
                    $found[$member->memberId] = $member;
                }
            }
        }

        return array_values($found);
    }

    private function resembles(RegistrationRequest $request, ImportedMember $member): bool
    {
        if ($member->birthDate === null || !$this->datesAreClose($request->birthDate, $member->birthDate)) {
            return false;
        }

        $last = $request->childLastName;
        $first = $request->childFirstName;

        return NameDobKey::spelling($last, $first, '') === NameDobKey::spelling(
            $member->lastName,
            $member->firstName,
            ''
        )
            || ($this->namesMeet($last, $member->lastName) && $this->namesMeet($first, $member->firstName))
            || ($this->namesMeet($last, $member->firstName) && $this->namesMeet($first, $member->lastName));
    }

    private function datesAreClose(string $a, string $b): bool
    {
        $first = DateInput::iso(trim($a));
        $second = DateInput::iso(trim($b));
        if ($first === null || $second === null) {
            return trim($a) === trim($b);
        }

        return $first->diff($second)->days <= 1;
    }

    /** The same name, or one that holds every word of the other. */
    private function namesMeet(string $a, string $b): bool
    {
        $left = $this->words($a);
        $right = $this->words($b);
        if ($left === [] || $right === []) {
            return false;
        }

        return implode('', $left) === implode('', $right)
            || array_diff($left, $right) === []
            || array_diff($right, $left) === [];
    }

    /** @return list<string> */
    private function words(string $name): array
    {
        return array_values(array_filter(
            explode(' ', TextNormalizerService::placeKey($name)),
            static fn(string $word): bool => $word !== ''
        ));
    }
}
