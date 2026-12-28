<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation;

use Core\Security\CsrfGuard;

/**
 * Whose token it is: a token only ever answers the person who sent it, so
 * two people sending the same one create one object each.
 */
final class CreationOwner
{
    /** The signed-in account, or the session when there is none. */
    public static function account(?int $userAccountId): string
    {
        return $userAccountId !== null ? 'account:' . $userAccountId : self::session();
    }

    /**
     * The browser session, for a form open to everybody. Named through the
     * session's CSRF token, which every creation route has just checked:
     * the session id itself never leaves the session. Only its hash is
     * stored, so a database read gives no usable CSRF token either.
     */
    public static function session(): string
    {
        return 'session:' . hash('sha256', 'creation-owner|' . CsrfGuard::generateToken());
    }
}
