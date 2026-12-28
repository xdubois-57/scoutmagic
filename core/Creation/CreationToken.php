<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation;

/**
 * The single-use token a creation form carries (issue #2144): drawn when
 * the page is rendered — `{{ creation_field()|raw }}` — or by the browser
 * for a creation sent with `fetch`, and repeated by every copy of the same
 * send. {@see CreationGuard} is what makes two of them create one object.
 *
 * Not a secret and not an authorisation: a creation route still checks its
 * CSRF token and its role first. A missing or malformed token is read as no
 * token at all, never as an error: the object is created, as it always was.
 */
final class CreationToken
{
    public const FIELD = 'creation_token';

    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public static function from(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $token = strtolower($value);

        return preg_match(self::PATTERN, $token) === 1 ? $token : null;
    }

    /** A random UUID, the shape `crypto.randomUUID()` gives in the browser. */
    public static function draw(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * `autocomplete="off"`: a browser that restores a form it kept would
     * otherwise put back the token of the previous send in a fresh page.
     */
    public static function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . self::draw() . '" autocomplete="off">';
    }
}
