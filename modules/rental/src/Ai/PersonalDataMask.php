<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * Takes the e-mail addresses and phone numbers out of a text before it
 * leaves the site for an AI provider (#1836).
 *
 * **One function, applied before every call that carries free text** — a
 * renter's message, a thread — so that what is sent is what the unit's
 * privacy notice says is sent. It is a net, not a guarantee: a name typed in
 * a sentence is not recognisable by a pattern, which is why none of these
 * helpers is ever given the renter's own name field, and why the text that is
 * sent is written down in `modules/rental/PRIVACY.md`.
 */
final class PersonalDataMask
{
    public const EMAIL = '[adresse e-mail]';
    public const PHONE = '[téléphone]';

    /** A phone number has at least this many digits; fewer is a date, a price, an index. */
    private const MIN_PHONE_DIGITS = 8;

    public static function mask(string $text): string
    {
        $text = (string) preg_replace('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', self::EMAIL, $text);

        return (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}])\+?\(?\d[\d\s.\/()\-]{6,}\d(?![\p{L}\p{N}])/u',
            static fn(array $match): string => preg_match('/^\d{1,2}([\/.\-])\d{1,2}\1\d{2,4}$/', $match[0]) !== 1
                && preg_match_all('/\d/', $match[0]) >= self::MIN_PHONE_DIGITS
                    ? self::PHONE
                    : $match[0],
            $text
        );
    }
}
