<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

/**
 * What MemberEmailService::addEmail() did, so that whoever asked can be told
 * the truth about it — above all whether an e-mail left (issue #2143).
 */
class MemberEmailAddition
{
    public function __construct(
        public readonly MemberEmail $row,
        public readonly MemberEmailAdditionOutcome $outcome
    ) {
    }
}
