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
 * the request's own, as the refusal does — those whose record can be read:
 * the others are counted (ResemblanceCheck::$unreadable) and said.
 *
 * **Who asks.** The request's page and the list of requests, which show
 * it, and the automatic acceptance, which leaves a request that resembles
 * a member to a person (issue #2076).
 */
class ResemblingMemberFinder
{
    public function __construct(
        private ImportedMemberRepository $members,
        private ScoutYearResolver $scoutYearResolver
    ) {
    }

    /**
     * Active members of each compared year, read once per finder: the list
     * of requests and a pass of the automatic acceptance compare many
     * requests against the same members (issue #2076).
     *
     * @var array<int, array{members: list<ImportedMember>, unreadable: int}>
     */
    private array $byYear = [];

    /**
     * The members the request's child resembles, and how many could not be
     * compared (issue #2076): an unreadable record is left out and counted,
     * never a reason to compare nobody.
     */
    public function check(RegistrationRequest $request): ResemblanceCheck
    {
        $publicYearId = (int) $this->scoutYearResolver->getCurrentPublicYear()['id'];
        $found = [];
        $unreadable = [];
        foreach (array_unique([$publicYearId, $request->scoutYearId]) as $scoutYearId) {
            $year = $this->byYear[$scoutYearId] ??= $this->members->findReadableActiveForYear($scoutYearId);
            $unreadable[$scoutYearId] = $year['unreadable'];
            foreach ($year['members'] as $member) {
                if (!isset($found[$member->memberId]) && $this->resembles($request, $member)) {
                    $found[$member->memberId] = $member;
                }
            }
        }

        return new ResemblanceCheck(array_values($found), array_sum($unreadable), $unreadable);
    }

    /**
     * Forgets the members read so far: the automatic acceptance calls it
     * before each request, so a member imported during its pass is seen
     * by the requests after it (review of #2083).
     */
    public function forget(): void
    {
        $this->byYear = [];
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

    /**
     * The same name, or one that holds the other: every word of it, or
     * words in a row that spell it once joined (« Du-pont » in « Dupont
     * Martin »).
     */
    private function namesMeet(string $a, string $b): bool
    {
        $left = $this->words($a);
        $right = $this->words($b);
        if ($left === [] || $right === []) {
            return false;
        }

        return array_diff($left, $right) === []
            || array_diff($right, $left) === []
            || $this->spelledWithin(implode('', $left), $right)
            || $this->spelledWithin(implode('', $right), $left);
    }

    /** @param list<string> $words */
    private function spelledWithin(string $name, array $words): bool
    {
        for ($from = 0, $count = count($words); $from < $count; $from++) {
            for ($length = 1; $from + $length <= $count; $length++) {
                if (implode('', array_slice($words, $from, $length)) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function words(string $name): array
    {
        return array_values(array_filter(
            explode(' ', NameDobKey::words($name)),
            static fn(string $word): bool => $word !== ''
        ));
    }
}
