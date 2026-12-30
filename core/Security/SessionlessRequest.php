<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The requests that get no session at all (issue #1537).
 *
 * Every request of an initialised site opened one, and a request without a
 * session cookie therefore left a new, empty file behind — a crawler, the
 * GitHub webhook, the support and statistics intake, a calendar or CardDAV
 * client polling every few minutes. Those machine endpoints authenticate
 * by their own means (a signature, a token in the address, HTTP Basic) and
 * never read or write the session, so they are served without one.
 *
 * **Only without a session cookie.** A browser that is signed in keeps its
 * session on every path, so nothing it does is changed by this list.
 *
 * **A list, never a rule.** Each pattern names one endpoint whose
 * controller was read for session use, and
 * Tests\Architecture\SessionlessRoutesDoNotTouchTheSessionTest keeps it
 * so. Should a request on one of these paths need the session after all —
 * a 404 page rendering a CSRF token, for instance — nothing breaks:
 * Core\Security\SessionStore opens it on the first write, through
 * SessionManager::start(), with the same hardened settings as any other.
 */
final class SessionlessRequest
{
    /** The session cookie's name, as SessionManager sets it. */
    public const COOKIE_NAME = 'SM_SESSION';

    /** @var list<string> */
    public const PATTERNS = [
        // Core\Http\Controller\WebhookController — a signed GitHub delivery.
        '#^/api/webhook/github$#',
        // Modules\SupportDashboard: installations reporting to this one.
        '#^/api/statistics$#',
        '#^/api/support/tickets(/[^/]+/(archive|triage-extract))?$#',
        '#^/api/support/mail-probes$#',
        // Core\Contact\CardDav — HTTP Basic on every request.
        '#^/\.well-known/carddav$#',
        '#^/carddav/#',
        // Calendar subscriptions, authenticated by the token in the address.
        '#^/calendar/feed/(unit/|personal/)?[^/]+\.ics$#',
        '#^/locations/suivi/[^/]+/[^/]+/calendrier\.ics$#',
        // Core\Http\Controller\RobotsController — read by search engines.
        '#^/robots\.txt$#',
        // Core\Http\Controller\SitemapController — read by search engines,
        // and the same document whoever asks (#2191).
        '#^/sitemap\.xml$#',
    ];

    /**
     * @param array<string, mixed> $cookies the request's cookies ($_COOKIE)
     */
    public static function applies(string $path, array $cookies): bool
    {
        if (isset($cookies[self::COOKIE_NAME])) {
            return false;
        }

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
