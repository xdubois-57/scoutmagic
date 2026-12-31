<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * What the holder's next sign-in will be once the unit staff removed their
 * authenticator app (issue #2261, D16) — read after the removal, so the
 * staff's message matches the confirmation they agreed to.
 */
enum MemberSignInOutcome
{
    /** The connexion renforcée is off now: the sign-in link comes back. */
    case LinkBack;

    /** Their role still requires it: « Protégez votre compte » guides them to a new app. */
    case GuidedToTheApp;

    /** It was off already: the sign-in is as it was, without the code. */
    case Unchanged;
}
