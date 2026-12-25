<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Modules\Registration\Repository\ImportedMember;

/**
 * What {@see ResemblingMemberFinder} found for one request (issue #2076):
 * the members its child resembles, and how many members it could not
 * compare it with because their record no longer decrypts.
 *
 * An unreadable record is left out rather than stopping every comparison
 * (the maintainer's decision on #2076): one damaged row must not keep the
 * automatic acceptance from running, nor pass for « nobody resembles »
 * unsaid — `unreadable` is what the request's page, the list and the
 * pass's report say.
 */
final class ResemblanceCheck
{
    /**
     * @param list<ImportedMember> $members each member once
     * @param int $unreadable active members of the compared years whose
     *        record could not be read, so not compared
     * @param array<int, int> $unreadableByYear the same, by scout year id:
     *        what a pass over several years adds up without counting a
     *        year twice
     */
    public function __construct(
        public readonly array $members,
        public readonly int $unreadable,
        public readonly array $unreadableByYear = []
    ) {
    }

    /** Whether the child resembles someone: what holds a request for a person. */
    public function resembles(): bool
    {
        return $this->members !== [];
    }
}
