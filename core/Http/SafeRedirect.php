<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

/**
 * Reduces a caller-supplied redirect target to a safe **same-site path**, or
 * a fallback when it is anything else.
 *
 * Several flows echo a `return`/`return_url` parameter (or the `Referer`
 * header) straight back into a `Location:` redirect or an `href`. Left
 * unvalidated, `//evil.example` or `https://evil.example` turns that into an
 * open redirect — a phishing primitive that borrows the unit's trusted domain
 * (audit M17). This is the single place that decides what counts as internal.
 *
 * Only a value that is unambiguously a local absolute path is accepted: it
 * must start with a single `/`, must not be scheme-relative (`//host`) or
 * backslash-tricked (`/\host`, which browsers normalise to `//host`), must
 * carry no scheme or host of its own, and must contain no control characters
 * (which could smuggle a header or be parsed inconsistently by the browser).
 * Everything else collapses to the fallback.
 */
final class SafeRedirect
{
    public static function internalPath(string $url, string $fallback = '/'): string
    {
        if ($url === '' || $url[0] !== '/') {
            return $fallback;
        }

        // Scheme-relative ("//host") and backslash variants a browser treats
        // as scheme-relative ("/\host", "/\\host").
        if (str_starts_with($url, '//') || str_starts_with($url, '/\\')) {
            return $fallback;
        }

        // Control characters (CR/LF/tab/NUL …) have no place in a path and are
        // a header-smuggling / parser-confusion vector.
        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            return $fallback;
        }

        // Defence in depth: whatever parse_url makes of it must have no host
        // and no scheme of its own.
        $parts = parse_url($url);
        if ($parts === false || isset($parts['host']) || isset($parts['scheme'])) {
            return $fallback;
        }

        return $url;
    }

    /**
     * The stricter rule for an address a visitor is sent back to after
     * logging in (Core\Security\LoginReturn, issue #833).
     *
     * That address arrives in a link anybody can build and send — « log in
     * here » pointing at `/login?return=…` — so it gets less benefit of the
     * doubt than internalPath() gives a form's own hidden field: on top of
     * everything internalPath() refuses, no `//` and no `\` anywhere, and no
     * `:` before the query string, where only a scheme would put one. A path
     * the site serves never needs any of the three.
     */
    public static function loginReturnPath(string $url, string $fallback = '/'): string
    {
        if (self::internalPath($url, '') === '') {
            return $fallback;
        }
        if (str_contains($url, '//') || str_contains($url, '\\')) {
            return $fallback;
        }
        $beforeQuery = strtok($url, '?#');
        if ($beforeQuery === false || str_contains($beforeQuery, ':')) {
            return $fallback;
        }

        return $url;
    }

    /**
     * Reduce a possibly-absolute URL (typically a `Referer` header) to its
     * own path+query and validate that as an internal path. A same-origin
     * referer keeps the user on the page they came from; a cross-origin one
     * can at most redirect within our own site (its host is discarded), never
     * off it — so this is safe even though the header is not trusted.
     */
    public static function internalPathFromUrl(string $url, string $fallback = '/'): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return $fallback;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        $candidate = $path . (is_string($query) && $query !== '' ? '?' . $query : '');

        return self::internalPath($candidate, $fallback);
    }

    /**
     * A stored address that may be this site's own absolute URL, reduced to
     * its path (issue #1483).
     *
     * A path is taken as internalPath() takes it. An absolute `http(s)` URL
     * is taken only when its scheme, host and port are those of `$origin`
     * (the site's `base_url`): its path and query are then validated like
     * any other. Whatever else — another site, another port, no known
     * origin — collapses to the fallback, so this stays no open redirect;
     * the host of an accepted URL is never kept, only its path.
     *
     * It exists for rows written before an address was stored as a path:
     * they hold `https://site/chefs/camps/sejours/N`, and refusing them
     * sent the reader to the notification centre instead of the page.
     */
    public static function internalPathOnOrigin(string $url, string $origin, string $fallback = '/'): string
    {
        if ($url !== '' && $url[0] === '/') {
            return self::internalPath($url, $fallback);
        }

        $wanted = self::originOf($origin);
        if ($wanted === null || self::originOf($url) !== $wanted) {
            return $fallback;
        }

        return self::internalPathFromUrl($url, $fallback);
    }

    /**
     * « scheme://host:port » in lower case with the default port made
     * explicit, or null for anything that is not an http(s) URL with a host.
     */
    private static function originOf(string $url): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        // Credentials have no place in an address the site stored for itself.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }
}
