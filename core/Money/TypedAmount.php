<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Money;

/**
 * The one reading of an amount somebody typed, in cents (#2152).
 *
 * **An amount that can be read two ways is refused, never guessed.**
 * « 2.450 » is 2,45 € or 2 450 €, and nothing says which; « 45 (payé 20) »
 * is a sentence. Each screen that guessed billed or stored the wrong one.
 *
 * What is read: "2450", "2450,5", "2450.50", "1.234.567", "2.450,00", the
 * thousands separated by spaces ("2 450,50"), and a « € » before or after.
 * The sign, zero and the maximum are the caller's to judge.
 */
final class TypedAmount
{
    /** A plain, no-break (U+00A0), thin (U+2009) or narrow no-break (U+202F) space. */
    private const SPACE = '[\s\x{00A0}\x{2009}\x{202F}]';

    /** More digits than any column holds, and still an integer once in cents. */
    private const MAX_DIGITS = 15;

    /**
     * Bytes. No amount is this long, and trimming the spaces inside a longer
     * text costs the square of their number: a field has no other limit.
     */
    private const MAX_LENGTH = 100;

    private const MAX_QUOTED_LENGTH = 40;

    /** Null when there is no amount to read, or more than one. */
    public static function cents(string $raw): ?int
    {
        $amount = self::withoutPresentation($raw);
        // Between groups of three only: « 1,2 3 » is a slip, not 1,23.
        if (preg_match('/^-?[0-9]{1,3}(?:' . self::SPACE . '[0-9]{3})+(?:[.,][0-9]{1,2})?$/Du', $amount) === 1) {
            $amount = (string) preg_replace('/' . self::SPACE . '/u', '', $amount);
        }

        return self::bareCents($amount);
    }

    /**
     * The same rule for an amount written by a machine: no space and no
     * « € » belongs in it, so neither is forgiven.
     */
    public static function bareCents(string $amount): ?int
    {
        if (preg_match('/^(-?)([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]+),([0-9]{1,2})$/D', $amount, $parts) === 1) {
            [, $sign, $whole, $decimals] = $parts;
        } elseif (preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D', $amount, $parts) === 1) {
            [, $sign, $whole] = $parts;
            $decimals = $parts[3] ?? '';
        } elseif (preg_match('/^(-?)([0-9]{1,3}(?:\.[0-9]{3}){2,})$/D', $amount, $parts) === 1) {
            [, $sign, $whole] = $parts;
            $decimals = '';
        } else {
            return null;
        }

        $whole = ltrim(str_replace('.', '', $whole), '0');
        if (strlen($whole) > self::MAX_DIGITS) {
            return null;
        }

        $cents = (int) $whole * 100 + (int) str_pad($decimals, 2, '0');

        return $sign === '-' ? -$cents : $cents;
    }

    /**
     * What to tell whoever typed an amount {@see cents()} refused: what
     * they wrote, and what to write instead.
     */
    public static function refusal(string $raw): string
    {
        $raw = trim(mb_scrub($raw));
        $quoted = mb_strlen($raw) > self::MAX_QUOTED_LENGTH
            ? mb_substr($raw, 0, self::MAX_QUOTED_LENGTH - 1) . '…'
            : $raw;

        // « 0,005 » has one reading only, so it is not this case: nobody
        // writes a thousand with a leading zero.
        if (preg_match('/^(-?)([1-9][0-9]{0,2})[.,]([0-9]{3})$/D', self::withoutPresentation($raw), $parts) === 1) {
            [, $sign, $whole, $rest] = $parts;
            $cents = (int) $whole * 100 + intdiv((int) $rest + 5, 10);

            return sprintf(
                'Le montant « %s » peut se lire de deux façons : écrivez %s ou %s.',
                $quoted,
                $sign . $whole . $rest,
                $sign . intdiv($cents, 100) . ',' . sprintf('%02d', $cents % 100)
            );
        }

        return sprintf('Le montant « %s » n\'est pas lisible : écrivez-le comme 1234,56.', $quoted);
    }

    /**
     * Without the spaces around it nor its « € », before or after but not
     * both. Empty, which is no amount, for a text too long to be one.
     */
    private static function withoutPresentation(string $raw): string
    {
        if (strlen($raw) > self::MAX_LENGTH) {
            return '';
        }

        $around = self::SPACE . '*';
        $amount = (string) preg_replace("/^{$around}|{$around}$/Du", '', $raw);

        return str_starts_with($amount, '€')
            ? (string) preg_replace("/^€{$around}/u", '', $amount)
            : (string) preg_replace("/{$around}€$/Du", '', $amount);
    }
}
