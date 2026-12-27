<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

/** The five ways adding a secondary address can end without a refusal (issue #2143). */
enum MemberEmailAdditionOutcome
{
    /** A new address: a confirmation e-mail left. */
    case Added;
    /** Already waiting for its confirmation: a new e-mail left. */
    case ConfirmationResent;
    /** Already waiting, and too soon for another e-mail: nothing left. */
    case AwaitingConfirmation;
    /** Already confirmed: nothing left. */
    case AlreadyConfirmed;
    /** Already there, deactivated: nothing left. */
    case Deactivated;
}
