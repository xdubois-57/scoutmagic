<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support;

/**
 * Masks the capability tokens a server log line carries, before the line
 * is copied into the support package (ARCHITECTURE.md §8.48, SECURITY.md
 * §12).
 *
 * A web server's access log writes the URL each visitor asked for, and its
 * error log the `referer:` of the page that failed. Several URLs of this
 * application ARE the access they grant — a sign-in link
 * (`/auth/verify?token=…`), an e-mail confirmation, an unsubscribe link, a
 * personal calendar feed, a shared page, a retro board, a rental's
 * follow-up page — and the support package leaves the installation. A line
 * copied as the server wrote it hands that access to whoever reads the
 * archive, for as long as the token stays valid.
 *
 * What is masked, by structure rather than by a list of query names:
 *
 *  - in every URL and every absolute path found on the line (the request
 *    line, the Referer, an Apache `referer:`, a JSON-escaped `\/path`):
 *    - the segment a TOKENISED_ROUTES pattern declares as a token, whatever
 *      it looks like — a six-letter short code looks like a word;
 *    - any segment that looks like a token on its own (looksLikeToken()):
 *      sixteen characters or more mixing letters and digits, or an address;
 *    - the VALUE of every query parameter that is not a short bare number,
 *      the parameter's name kept;
 *    - the fragment;
 *  - anywhere on the line: a long hexadecimal run, a long run mixing
 *    letters and digits, and the value after `token=`, `key=` and their
 *    kin.
 *
 * What stays, because it is what a diagnosis reads: the method, the path's
 * shape, the status, the size, the time, the client address, the user
 * agent. The over-redaction is deliberate — a masked asset name costs a
 * reader a guess, a kept token costs a unit its access.
 *
 * Byte-oriented, never `/u`: a log line is routinely not valid UTF-8, and a
 * `/u` pattern returns null on such a subject. A pattern that fails anyway
 * (a backtracking limit) yields a line reduced to MARKER, never the line
 * unredacted.
 */
final class LogTokenRedaction
{
    /**
     * The version of this masking, recorded with every support package
     * (SupportPackageState::LOG_REDACTION_VERSION) when its logs went
     * through it.
     *
     * A package is only transmitted while its recorded version is at least
     * this one: the consent sentence (Ticket\ArchiveContents) says the
     * tokens are masked, and an archive built before the masking — or
     * before a later strengthening of it — must not leave under that
     * sentence. **Raise it whenever the masking is strengthened**: every
     * package built with the weaker rules then stops being sendable and is
     * regenerated before a ticket takes it.
     */
    public const VERSION = 1;

    /** What replaces a token. No space, so a log line keeps its fields. */
    public const MARKER = '[jeton]';

    /**
     * The routes whose path carries a capability, as public/index.php and
     * the modules declare them. A `{token}`, `{code}`, `{file}` or
     * `{slug}` placeholder of these patterns is masked; an `{id}` or any
     * other placeholder only has to match for the pattern to apply.
     * The more specific pattern comes first: the first that matches wins.
     *
     * `Tests\Core\Support\LogTokenRedactionTest` walks the real route table
     * and fails on a route with a token-like placeholder that no pattern
     * here covers, and on a non-identifier placeholder nobody classified.
     */
    public const TOKENISED_ROUTES = [
        '/calendar/feed/personal/{token}.ics',
        '/calendar/feed/unit/{token}.ics',
        '/calendar/feed/{token}.ics',
        '/document/telecharger/{token}',
        '/document/{token}',
        '/documents/{slug}',
        '/files/{file}',
        '/finance/paiement/{id}/{token}',
        '/finance/qr/{id}/{token}',
        '/inscriptions/suivi/{id}/{token}',
        '/locations/suivi/{id}/{token}',
        '/news/qr/{reference}/{token}',
        '/partage/carte/{token}',
        '/partage/{token}',
        '/r/{token}',
        '/s/{code}',
    ];

    /** The placeholders masked in a TOKENISED_ROUTES pattern. */
    public const SECRET_PLACEHOLDERS = ['token', 'code', 'file', 'slug'];

    /**
     * An absolute URL (scheme, authority, then what follows), or an
     * absolute path that does not continue a word, a number or another
     * path — `[06/Sep/2026` and `Mozilla/5.0` are not paths.
     */
    private const URL_OR_PATH = '@(?<scheme>\b[A-Za-z][A-Za-z0-9+.\-]*://)(?<authority>[^/\s"\'<>?#\\\\]*)'
        . '(?<rest>[/?#][^\s"\'<>]*)?'
        . '|(?<![A-Za-z0-9_.~:/\\\\\-])(?<path>/[^\s"\'<>]*)@';

    /**
     * A path whose slashes are JSON-escaped, `\/r\/abc` or the tail of
     * `https:\/\/host\/r\/abc` — how an application log or a provider's
     * error body quotes a URL.
     */
    private const ESCAPED_PATH = '~(?:\\\\/[^\s"\'<>\\\\]*)+~';

    /** A long hexadecimal run: a hash, a session id, a token. */
    private const LONG_HEX = '/(?<![A-Za-z0-9])[0-9a-fA-F]{32,}(?![A-Za-z0-9])/';

    /** A long run of base64url characters holding both a digit and a letter. */
    private const MIXED_RUN = '/(?<![A-Za-z0-9_\-])(?=[A-Za-z0-9_\-]*[0-9])(?=[A-Za-z0-9_\-]*[A-Za-z])'
        . '[A-Za-z0-9_\-]{22,}(?![A-Za-z0-9_\-])/';

    /** `token=…`, `key=…` outside a query string: the name kept, the value masked. */
    private const NAMED_VALUE = '/(?<![A-Za-z0-9_])'
        . '((?:[a-z0-9_]*(?:token|key|secret|password)|code|state|signature|sig)=)'
        . '(?!\[jeton\])[^\s&"\',;]+/i';

    /** One frame of a PHP stack trace: `#1 /path/File.php(44): Class->method('arg')`. */
    private const STACK_FRAME = '/(#\d+ (?:[^\n]*?\(\d+\)|\[internal function\]): )([^\n]+)/';

    /** A non-empty quoted string argument of a stack frame, escaped quotes included. */
    private const QUOTED_ARGUMENT = "/'(?:[^'\\\\\n]|\\\\.)+'/";

    /** A source file name, alone or with the line a stack frame gives it. */
    private const SOURCE_FILE = '/\.(?:php|phtml|inc|twig|js)(?::\d+|\(\d+\):?)?$/i';

    /** @var array<int, array{regex: string, secret: list<int>}>|null compiled TOKENISED_ROUTES */
    private static ?array $compiled = null;

    /**
     * $text — one log line or several — with every token masked.
     */
    public static function redact(string $text): string
    {
        $redacted = self::mask($text);

        return $redacted ?? self::MARKER;
    }

    /**
     * A whole file, masked line by line: should a pattern ever fail on one
     * pathological line, that line alone becomes the marker — never the
     * megabytes around it.
     */
    public static function redactLines(string $text): string
    {
        return implode("\n", array_map(self::redact(...), explode("\n", $text)));
    }

    /**
     * Only the secrets of a text, none of the URL and path rewriting of
     * {@see self::redactLines()}: a long hexadecimal run, a long run mixing
     * letters and digits, the value after `token=`, `key=` and their kin.
     * For a configuration file, which must reach the triage as written
     * except for what could be a credential (issue #1535).
     */
    public static function redactSecrets(string $text): string
    {
        $maskLine = static function (string $line): string {
            foreach ([self::LONG_HEX, self::MIXED_RUN] as $pattern) {
                $line = preg_replace($pattern, self::MARKER, $line);
                if ($line === null) {
                    return self::MARKER;
                }
            }
            $line = preg_replace(self::NAMED_VALUE, '$1' . self::MARKER, $line);

            return $line ?? self::MARKER;
        };

        return implode("\n", array_map($maskLine, explode("\n", $text)));
    }

    /**
     * Whether a single path segment (or query name) reads as a token rather
     * than as a word of a route: sixteen characters or more mixing letters
     * and digits once a short file extension is set aside, a long run of
     * any base64url characters, or an e-mail address.
     */
    public static function looksLikeToken(string $segment): bool
    {
        $lower = strtolower($segment);
        if (str_contains($segment, '@') || str_contains($lower, '%40')) {
            return true;
        }

        // A source file of a stack frame — `Parser.php:193`, `Controller.php(187):`
        // — is what a diagnosis reads, and no token ends that way: the routes
        // that carry one are masked by their own pattern, whatever its shape.
        if (preg_match(self::SOURCE_FILE, $segment) === 1) {
            return false;
        }

        $stem = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $segment);
        if (strlen($stem) >= 32 && preg_match('/^[A-Za-z0-9_\-%]+$/', $stem) === 1) {
            return true;
        }

        return strlen($stem) >= 16
            && preg_match('/[0-9]/', $stem) === 1
            && preg_match('/[A-Za-z]/', $stem) === 1;
    }

    private static function mask(string $text): ?string
    {
        $text = preg_replace_callback(
            self::ESCAPED_PATH,
            static fn(array $m): string => str_replace('/', '\\/', self::redactPathOrUrlTail(
                str_replace('\\/', '/', $m[0])
            )),
            $text
        );
        if ($text === null) {
            return null;
        }

        $text = preg_replace_callback(
            self::URL_OR_PATH,
            static function (array $m): string {
                if (isset($m['path'])) {
                    return self::redactPathOrUrlTail($m['path']);
                }

                return $m['scheme'] . self::redactAuthority((string) $m['authority'])
                    . self::redactPathOrUrlTail((string) ($m['rest'] ?? ''));
            },
            $text,
            -1,
            $replacements,
            PREG_UNMATCHED_AS_NULL
        );
        if ($text === null) {
            return null;
        }

        foreach ([self::LONG_HEX => self::MARKER, self::MIXED_RUN => self::MARKER] as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
            if ($text === null) {
                return null;
            }
        }

        $text = preg_replace(self::NAMED_VALUE, '$1' . self::MARKER, $text);
        if ($text === null) {
            return null;
        }

        // A stack frame quotes the text arguments of its call, and a short
        // code handed to a function has no shape to be known by: every one
        // of them is masked. The file, the line and the call stay.
        return preg_replace_callback(
            self::STACK_FRAME,
            static fn(array $m): string => $m[1] . (string) preg_replace(
                self::QUOTED_ARGUMENT,
                "'" . self::MARKER . "'",
                $m[2]
            ),
            $text
        );
    }

    /** Credentials in an authority (`user:pass@host`) are masked, the host kept. */
    private static function redactAuthority(string $authority): string
    {
        $at = strrpos($authority, '@');

        return $at === false ? $authority : self::MARKER . substr($authority, $at);
    }

    /**
     * A path with its query and fragment, `//host/path` included (the tail
     * of a JSON-escaped absolute URL).
     */
    private static function redactPathOrUrlTail(string $tail): string
    {
        if ($tail === '') {
            return '';
        }

        $prefix = '';
        if (str_starts_with($tail, '//')) {
            // `//s/abc` is as often a request path with a doubled slash
            // (a base URL ending in `/` joined to a route) as `//host/…`.
            // Read as a path first: when a tokenised route recognises it,
            // it is one, and the authority reading would drop the very
            // segment the route is known by.
            $pathEnd = strcspn($tail, '?#');
            $collapsed = '/' . ltrim(substr($tail, 0, $pathEnd), '/');
            if (self::maskTokenisedRoute($collapsed) !== $collapsed) {
                $prefix = str_repeat('/', $pathEnd - strlen($collapsed));
                $tail = $collapsed . substr($tail, $pathEnd);
            }
        }
        if ($prefix === '' && str_starts_with($tail, '//')) {
            // The authority ends at the path, the query or the fragment,
            // whichever comes first: `//host?t=…` has no path at all.
            $authorityEnd = 2 + strcspn($tail, '/?#', 2);
            $prefix = '//' . self::redactAuthority(substr($tail, 2, $authorityEnd - 2));
            $tail = substr($tail, $authorityEnd);
        }

        $fragment = '';
        $hash = strpos($tail, '#');
        if ($hash !== false) {
            $fragment = $hash + 1 < strlen($tail) ? '#' . self::MARKER : '#';
            $tail = substr($tail, 0, $hash);
        }

        $query = '';
        $question = strpos($tail, '?');
        if ($question !== false) {
            $query = '?' . self::redactQuery(substr($tail, $question + 1));
            $tail = substr($tail, 0, $question);
        }

        return $prefix . self::redactPath($tail) . $query . $fragment;
    }

    private static function redactPath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $masked = self::maskTokenisedRoute($path);
        if ($masked === $path && str_contains($path, '//')) {
            // Slashes doubled anywhere — `//s/abc` left once a host is set
            // aside, `/s//abc` — reach the same route: when the collapsed
            // path is one a route knows, it is masked in that form.
            $collapsed = (string) preg_replace('~/{2,}~', '/', $path);
            $collapsedMasked = self::maskTokenisedRoute($collapsed);
            if ($collapsedMasked !== $collapsed) {
                $masked = $collapsedMasked;
            }
        }
        $path = $masked;

        $segments = explode('/', $path);
        foreach ($segments as $i => $segment) {
            if ($segment !== '' && !str_contains($segment, self::MARKER) && self::looksLikeToken($segment)) {
                $segments[$i] = self::MARKER . self::extensionOf($segment);
            }
        }

        return implode('/', $segments);
    }

    /** A short extension kept after a masked segment: `[jeton].ics` still says what was asked for. */
    private static function extensionOf(string $segment): string
    {
        if (str_contains($segment, '@') || str_contains(strtolower($segment), '%40')) {
            return '';
        }

        return preg_match('/(\.[A-Za-z][A-Za-z0-9]{0,4})$/', $segment, $m) === 1 && strlen($segment) > strlen($m[1])
            ? $m[1]
            : '';
    }

    private static function maskTokenisedRoute(string $path): string
    {
        foreach (self::compiledRoutes() as $route) {
            $matched = preg_match($route['regex'], $path, $m, PREG_OFFSET_CAPTURE);
            if ($matched === false) {
                return self::MARKER;
            }
            if ($matched !== 1) {
                continue;
            }

            // Right to left, so an earlier offset is still valid once a
            // later group has been replaced.
            foreach (array_reverse($route['secret']) as $group) {
                [$value, $offset] = $m[$group];
                if ($offset < 0 || $value === '') {
                    continue;
                }
                $path = substr($path, 0, $offset) . self::MARKER . substr($path, $offset + strlen($value));
            }

            return $path;
        }

        return $path;
    }

    /**
     * @return array<int, array{regex: string, secret: list<int>}>
     */
    private static function compiledRoutes(): array
    {
        if (self::$compiled !== null) {
            return self::$compiled;
        }

        $compiled = [];
        foreach (self::TOKENISED_ROUTES as $pattern) {
            $regex = '';
            $secret = [];
            $group = 0;
            $offset = 0;
            preg_match_all('/\{([a-zA-Z_]+)\}/', $pattern, $placeholders, PREG_OFFSET_CAPTURE);
            foreach ($placeholders[1] as $index => [$name]) {
                $at = $placeholders[0][$index][1];
                $regex .= preg_quote(substr($pattern, $offset, $at - $offset), '~');
                $group++;
                $regex .= self::isIdentifier($name) ? '(\d+)' : '([^/?#]+?)';
                if (in_array($name, self::SECRET_PLACEHOLDERS, true)) {
                    $secret[] = $group;
                }
                $offset = $at + strlen($placeholders[0][$index][0]);
            }
            $regex .= preg_quote(substr($pattern, $offset), '~');
            $compiled[] = ['regex' => '~^' . $regex . '(?=[/?#]|$)~i', 'secret' => $secret];
        }

        return self::$compiled = $compiled;
    }

    /** The router's own rule (Core\Http\Router::placeholderPattern()). */
    private static function isIdentifier(string $name): bool
    {
        return $name === 'id' || str_ends_with($name, '_id') || (str_ends_with($name, 'Id') && $name !== 'Id');
    }

    /**
     * Every value masked but a short bare number (`page=2`, `id=12`); a
     * name kept unless it reads as a token itself.
     */
    private static function redactQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = explode('&', $query);
        foreach ($pairs as $i => $pair) {
            $equals = strpos($pair, '=');
            if ($equals === false) {
                $pairs[$i] = ($pair === '' || preg_match('/^(?:\d{1,10}|[A-Za-z_\-]{1,32})$/', $pair) === 1)
                    ? $pair
                    : self::MARKER;
                continue;
            }

            $name = substr($pair, 0, $equals);
            $value = substr($pair, $equals + 1);
            if (self::looksLikeToken($name)) {
                $name = self::MARKER;
            }
            if ($value !== '' && preg_match('/^\d{1,10}$/', $value) !== 1) {
                $value = self::MARKER;
            }
            $pairs[$i] = $name . '=' . $value;
        }

        return implode('&', $pairs);
    }
}
