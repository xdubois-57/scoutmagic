<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

/**
 * Who took a decision on a registration request, and when (issue #1456):
 * what RegistrationRequestRepository writes into decided_at and
 * decided_by_user_account_id with the status it records.
 *
 * $userAccountId null is a decision the site took itself — the automatic
 * acceptance of the « Oui » requests — never an unknown author: a path
 * that does not know who decided passes no DecisionAuthor at all.
 */
final class DecisionAuthor
{
    public function __construct(
        public readonly ?int $userAccountId,
        public readonly \DateTimeImmutable $at
    ) {
    }

    public static function now(?int $userAccountId): self
    {
        return new self($userAccountId, new \DateTimeImmutable());
    }
}
