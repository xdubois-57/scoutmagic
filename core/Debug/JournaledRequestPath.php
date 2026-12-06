<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Debug;

use Core\Http\ResolvedRoute;

/**
 * What a request timeline may say about WHICH page it measured — never the
 * URL the visitor asked for.
 *
 * A path is not an innocent string here: several routes carry a capability
 * in the path itself — a personal calendar feed, a rental's follow-up page,
 * a shared document, a sign-in or unsubscribe link — and whoever holds the
 * path holds the access. The journal is read by every `admin` and travels
 * in the support package, so a concrete path written there hands that
 * access to every reader of either.
 *
 * - ofRoute() is the answer whenever routing has run: the DECLARED pattern
 *   (`/calendar/feed/personal/{token}.ics`), placeholders intact, which is
 *   safe by construction for every route added later, and groups the
 *   measurements of one page together rather than one line per row.
 * - prefixOf() is the fallback when there is no route to name — before
 *   routing has run (the early `debug_request_hit` entry) or for a path no
 *   route matched: the first segment only, the rest elided, and the first
 *   segment itself only when it reads like a route's (FIRST_SEGMENT) — a
 *   path no route matched can be anything, `/Zx81….ics` included. No route
 *   of this application has a placeholder as its first segment, and every
 *   route's first segment reads that way (`JournaledRequestPathTest` walks
 *   the route table to keep both so).
 */
final class JournaledRequestPath
{
    /** What replaces the segments prefixOf() drops. */
    public const ELISION = '…';

    /**
     * A first segment kept as it is: lower-case letters, dots and hyphens,
     * as every route's first segment is (`members`, `mes-locations`,
     * `favicon.ico`, `.well-known`). A token mixes in numerals or capitals,
     * so it is elided like the rest.
     */
    public const FIRST_SEGMENT = '/^[a-z.][a-z.\-]{0,31}$/';

    /**
     * The matched route's pattern, or the path's first segment when no
     * route matched (or the route carries no pattern).
     */
    public static function ofRoute(?ResolvedRoute $route, string $requestPath): string
    {
        if ($route !== null && $route->path !== '') {
            return $route->path;
        }

        return self::prefixOf($requestPath);
    }

    /**
     * `/calendar/feed/personal/abc.ics` → `/calendar/…`; `/contact` and `/`
     * unchanged; `/Zx81abc.ics` → `/…`. Whatever follows the first segment —
     * where every capability token of this application sits — is never
     * kept, and the first segment only when it reads like a route's.
     */
    public static function prefixOf(string $path): string
    {
        $trimmed = ltrim($path, '/');
        if ($trimmed === '') {
            return '/';
        }

        $slash = strpos($trimmed, '/');
        $first = $slash === false ? $trimmed : substr($trimmed, 0, $slash);
        if (preg_match(self::FIRST_SEGMENT, $first) !== 1) {
            return '/' . self::ELISION;
        }

        if ($slash === false) {
            return '/' . $trimmed;
        }

        $rest = substr($trimmed, $slash + 1);

        return '/' . $first . ($rest === '' ? '/' : '/' . self::ELISION);
    }
}
