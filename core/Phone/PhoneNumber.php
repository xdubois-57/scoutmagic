<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Phone;

/**
 * A phone number as somebody typed it, read once: the international form
 * every link is built from, the text a page shows, and whether it can
 * receive a message at all.
 *
 * This is the only place a stored number is interpreted. The display
 * filter (`|normalize_phone`), the exports, the contact card and the
 * clickable number all go through {@see parse()}, so a number cannot be
 * read one way on a page and another way in the link under it.
 *
 * Nothing here touches the database: a number is stored as it was typed
 * and read again on every display.
 *
 * Belgium is the default country, as everywhere on the site: a number
 * written nationally (« 0472 … ») is Belgian. A leading « 00 » is the
 * international prefix as it is dialled from Belgium, the same as « + ».
 */
final class PhoneNumber
{
    private const BELGIUM = '32';

    /**
     * Belgian zones whose code is a single digit: Brussels, Antwerp, Liège
     * and Ghent. Every other landline zone has two.
     */
    private const BELGIAN_ONE_DIGIT_ZONES = ['2', '3', '4', '9'];

    /** The fewest digits of a real number, its country code included. */
    private const MIN_DIGITS = 8;

    /** The most digits E.164 allows, its country code included. */
    private const MAX_DIGITS = 15;

    /** A Belgian landline after +32 (2 123 45 67, 81 22 33 44). */
    private const BELGIAN_MIN_DIGITS = 8;

    /** A Belgian mobile after +32 (472 54 67 71). */
    private const BELGIAN_MAX_DIGITS = 9;

    private function __construct(
        /** The number in E.164 form with its « + »: « +32478123456 ». */
        public readonly string $international,
        /** The text a page shows: « +32 478 12 34 56 ». */
        public readonly string $display,
        /**
         * Whether a text message makes sense: false for a Belgian landline
         * only. A foreign number is offered everything, since nothing here
         * can tell its landlines from its mobiles.
         */
        public readonly bool $canReceiveMessages,
    ) {
    }

    /**
     * What the number is, as far as this reading can tell: a Belgian
     * `mobile`, a Belgian `landline`, or a `foreign` number, whose kind
     * nothing here can know.
     *
     * @return 'mobile'|'landline'|'foreign'
     */
    public function kind(): string
    {
        if (!str_starts_with($this->international, '+' . self::BELGIUM)) {
            return 'foreign';
        }

        return $this->canReceiveMessages ? 'mobile' : 'landline';
    }

    /**
     * Null when the text holds no digit at all — nothing to show, nothing
     * to call.
     */
    public static function parse(string $raw): ?self
    {
        // « +32 (0)472 … »: the national trunk zero written beside the
        // country code, to be dialled from inside the country only. It is
        // dropped where it is written that way and nowhere else — an
        // Italian number keeps its leading zero after « +39 ».
        $raw = trim((string) preg_replace('/\(\s*0\s*\)/', '', $raw));
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($raw, '+')) {
            $international = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $international = substr($digits, 2);
        } elseif (str_starts_with($digits, self::BELGIUM)) {
            $international = $digits;
        } elseif (str_starts_with($digits, '0')) {
            $international = self::BELGIUM . substr($digits, 1);
        } else {
            $international = self::BELGIUM . $digits;
        }

        if ($international === '') {
            return null;
        }

        if (str_starts_with($international, self::BELGIUM)) {
            $national = substr($international, strlen(self::BELGIUM));
            // No Belgian number starts with 0 after its country code:
            // « 0032 0472 … » is the trunk zero kept by habit.
            if (str_starts_with($national, '0')) {
                $national = ltrim($national, '0');
                $international = self::BELGIUM . $national;
            }

            return new self(
                '+' . $international,
                self::belgian($national),
                strlen($national) === 9 && preg_match('/^4[5-9]/', $national) === 1,
            );
        }

        return new self('+' . $international, self::foreign($international), true);
    }

    /**
     * The number the text IS, or null when it is not exactly one.
     *
     * {@see parse()} keeps only the digits, so « 0475 12 34 56 ou 02 123 45 67 »
     * or « Tel +33 6 12 34 56 78 » would be read as one number nobody wrote.
     * Whoever shows a number as a link, or hands it to another application
     * (vCard, QR code, CardDAV), goes through this guard instead: a value
     * that is not one number is left as it was typed, never reinterpreted.
     *
     * Only what a number is written with — digits, spaces, ( ) . / - and
     * one leading + — and, once read, as many digits as one number has.
     * A Belgian number is exactly 8 or 9 digits after its +32, so two
     * Belgian numbers typed one after the other (« 02 123 45 67 / 112 »)
     * never read as one; the « / » itself cannot be refused, Belgians
     * write « 02/123.45.67 ». A foreign number's length is not known here:
     * it only has to fit E.164 (8 to 15 digits, country code included).
     */
    public static function parseOne(string $raw): ?self
    {
        $raw = trim($raw);
        if (preg_match('#^\+?[\d\s()./-]+$#u', $raw) !== 1) {
            return null;
        }
        $number = self::parse($raw);
        if ($number === null) {
            return null;
        }

        $digits = strlen($number->international) - 1;
        if ($number->kind() !== 'foreign') {
            $national = $digits - strlen(self::BELGIUM);

            return $national >= self::BELGIAN_MIN_DIGITS && $national <= self::BELGIAN_MAX_DIGITS ? $number : null;
        }

        return $digits >= self::MIN_DIGITS && $digits <= self::MAX_DIGITS ? $number : null;
    }

    /**
     * « +32 478 12 34 56 », « +32 2 123 45 67 », « +32 81 22 33 44 ».
     */
    private static function belgian(string $national): string
    {
        $length = strlen($national);
        if ($length === 0) {
            return '+32';
        }

        if ($length === 9 && $national[0] === '4') {
            return '+32 ' . implode(' ', [
                substr($national, 0, 3),
                substr($national, 3, 2),
                substr($national, 5, 2),
                substr($national, 7, 2),
            ]);
        }

        if ($length === 8) {
            $zone = in_array($national[0], self::BELGIAN_ONE_DIGIT_ZONES, true) ? 1 : 2;

            return '+32 ' . substr($national, 0, $zone) . ' '
                . ($zone === 1 ? substr($national, 1, 3) : substr($national, 2, 2)) . ' '
                . substr($national, 4, 2) . ' '
                . substr($national, 6, 2);
        }

        return '+32 ' . self::pairs($national);
    }

    /**
     * The calling code, set apart from the rest. How the rest is grouped is
     * only known for the neighbours a Belgian unit actually calls; anywhere
     * else it is grouped in pairs, and a code the ITU list does not hold is
     * not separated at all rather than cut in the wrong place.
     */
    private static function foreign(string $international): string
    {
        $code = CountryCallingCodes::of($international);
        if ($code === null || strlen($international) === strlen($code)) {
            return '+' . $international;
        }

        $rest = substr($international, strlen($code));

        $grouped = match ($code) {
            // France: « 6 12 34 56 78 ».
            '33' => strlen($rest) === 9
                ? $rest[0] . ' ' . implode(' ', str_split(substr($rest, 1), 2))
                : self::pairs($rest),
            // Luxembourg: « 691 123 456 ».
            '352' => implode(' ', str_split($rest, 3)),
            default => self::pairs($rest),
        };

        return '+' . $code . ' ' . $grouped;
    }

    /**
     * Pairs of digits, with a leading group of three when the count is odd.
     */
    private static function pairs(string $digits): string
    {
        if ($digits === '') {
            return '';
        }

        $head = strlen($digits) % 2 === 1 ? substr($digits, 0, 3) : '';
        $tail = substr($digits, strlen($head));
        $groups = $tail === '' ? [] : str_split($tail, 2);
        if ($head !== '') {
            array_unshift($groups, $head);
        }

        return implode(' ', $groups);
    }
}
