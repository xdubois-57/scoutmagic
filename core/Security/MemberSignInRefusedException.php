<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Exception\UserFacingException;

/**
 * A staff action on a member's sign-in that was not done (issue #2261,
 * MemberSignInService). The message is the French sentence the page shows,
 * always a whole sentence written for the unit staff.
 */
final class MemberSignInRefusedException extends \RuntimeException implements UserFacingException
{
}
