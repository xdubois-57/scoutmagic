<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

/**
 * How this feature reads an address: the same reading when a rule is saved
 * and when a visitor arrives, because a rule is an exact comparison and two
 * readings would make it miss — or match something it does not describe.
 *
 * The router compares the raw path (`Core\Http\Request` hands it whatever
 * `parse_url()` found, neither decoded nor trimmed), so this keeps the path
 * raw too. Only what two browsers may write differently for the same address
 * is settled: a byte no URL may contain is percent-encoded, and the letters
 * of an escape are in capitals. A trailing slash or a capital letter stays
 * what it is — for the router they already make another address.
 */
final class AddressParts
{
    public const MAX_PATH_LENGTH = 500;

    /**
     * The canonical path, or null for something that is not one.
     *
     * `.` and `..` segments are refused rather than resolved, encoded ones
     * included: every layer in front of PHP resolves them its own way.
     */
    public static function path(string $raw): ?string
    {
        if ($raw === '' || $raw[0] !== '/' || str_starts_with($raw, '//')) {
            return null;
        }
        if (preg_match('/[\x00-\x1f\x7f\\\\?#]/', $raw) === 1 || preg_match('/%(?![0-9A-Fa-f]{2})/', $raw) === 1) {
            return null;
        }

        $path = (string) preg_replace_callback(
            '#[^A-Za-z0-9\-._~!$&\'()*+,;=:@%/]#',
            static fn (array $match): string => rawurlencode($match[0]),
            $raw
        );
        $path = (string) preg_replace_callback(
            '/%[0-9A-Fa-f]{2}/',
            static fn (array $match): string => strtoupper($match[0]),
            $path
        );
        if (strlen($path) > self::MAX_PATH_LENGTH) {
            return null;
        }

        $decoded = rawurldecode($path);
        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $decoded) === 1) {
            return null;
        }
        // Not UTF-8: no page of this site is spelled so, and a sentence
        // quoting it could not be sent as JSON.
        if (!mb_check_encoding($decoded, 'UTF-8')) {
            return null;
        }
        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $path;
    }

    /**
     * Every value each parameter was given, in order.
     *
     * Read from the raw query string and not from `$_GET`, which keeps only
     * the last of two values and rewrites the names (`a.b` becomes `a_b`).
     * `uuid[]=…` counts under `uuid`, as null: PHP would read the two as the
     * same parameter, but a list is never the single value a rule requires.
     *
     * The values are the visitor's bytes, UTF-8 or not.
     *
     * @return array<string, list<?string>>
     */
    public static function query(string $raw): array
    {
        $values = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $name = explode('[', urldecode($parts[0]), 2);
            if ($name[0] !== '') {
                $values[$name[0]][] = isset($name[1]) ? null : urldecode($parts[1] ?? '');
            }
        }

        return $values;
    }

    /**
     * Whether a parameter's name says it carries a secret or a one-time
     * value: never required of an old link (it differs in every copy), and
     * never published in a destination.
     */
    public static function namesAToken(string $name): bool
    {
        return preg_match(
            '/token|xsrf|csrf|secret|signature|password|passwd|jeton|sess|^(?:sig|key|sid)$/i',
            $name
        ) === 1;
    }

    /** A parameter added by a mailing or an advertising network. */
    public static function namesTracking(string $name): bool
    {
        return preg_match('/^(?:utm_|mc_|_ga|fbclid$|gclid$|msclkid$)/i', $name) === 1;
    }
}
