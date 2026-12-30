<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * The routes reached by a private link (#2191, decision D9): a tracking
 * page, a payment page, a feed, an unsubscribe or confirmation link —
 * anything whose address was handed to one person, in an e-mail or a QR
 * code, and that a search engine must never index even when the address
 * leaks (a forwarded e-mail, a link pasted on a forum, a browser that
 * reports the pages it visits).
 *
 * Core\Http\FrontController answers every such route with
 * `X-Robots-Tag: noindex` and makes `base.html.twig` carry the same
 * `<meta name="robots">`, so no controller can forget it. **Nothing here
 * grants or refuses access**: the route's own check is untouched, and an
 * engine reads the page — robots.txt does not close these addresses,
 * because an engine that may not fetch a page never sees its `noindex`.
 * No User-Agent is treated differently, here or anywhere.
 *
 * Tests\Architecture\PrivateLinksCarryNoindexTest classifies every public
 * GET route with a parameter, so a new one is a decision, never a gap.
 */
final class PrivateLinks
{
    /**
     * A parameter with one of these names IS the secret: the route is a
     * private link whatever its prefix.
     */
    public const SECRET_PARAMETERS = ['token', 'code'];

    /**
     * Private links whose secret is not a path parameter — it is in the
     * query string or the body (`?token=`), or the address is an e-mailed
     * confirmation keyed by an id.
     */
    public const ROUTES = [
        '/auth/verify',
        '/auth/poll/{id}',
        '/password-reset/{id}',
        '/password-reset/{id}/check',
        '/members/emails/confirm/{id}',
        '/inscriptions/suivi/emails/confirm/{id}',
        '/mass-mail/unsubscribe/{id}',
        '/news/{id}/form/responses/{response_id}/edit',
    ];

    /** The value of the header, and of the meta tag. */
    public const DIRECTIVE = 'noindex';

    /** @param string $routePath the route's declared path, `{name}` placeholders included */
    public static function isPrivateLink(string $routePath): bool
    {
        if (in_array($routePath, self::ROUTES, true)) {
            return true;
        }
        preg_match_all('~\{([a-z_]+)\}~', $routePath, $matches);

        return array_intersect($matches[1], self::SECRET_PARAMETERS) !== [];
    }
}
