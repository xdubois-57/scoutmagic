<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Http\Request;
use Core\Http\SafeRedirect;

/**
 * The page a limited session asked for before the StrongAuthGate sent it to
 * « Protégez votre compte » (issue #2261), and that « C'est fait » leads to.
 *
 * Kept apart from LoginReturn on purpose: the assistant asks for a recent
 * sign-in, and that sign-in remembers, then spends, its own return — the
 * assistant. Sharing the slot, the page asked for would be gone by then.
 */
final class StrongAuthReturn
{
    private const SESSION_KEY = 'strong_auth_return';

    /** The request's path with its query, `/admin/members?q=Martin` whole. */
    public static function remember(Request $request): void
    {
        $query = http_build_query($request->getQueryAll());
        $path = SafeRedirect::loginReturnPath(
            $request->getPath() . ($query === '' ? '' : '?' . $query),
            ''
        );
        if ($path === '' || $path === '/') {
            SessionStore::remove(self::SESSION_KEY);
            return;
        }

        SessionStore::set(self::SESSION_KEY, $path);
    }

    /** Where to go, once: `/` when nothing was asked. */
    public static function consume(): string
    {
        $path = SessionStore::get(self::SESSION_KEY);
        SessionStore::remove(self::SESSION_KEY);

        return is_string($path) ? SafeRedirect::loginReturnPath($path) : '/';
    }
}
