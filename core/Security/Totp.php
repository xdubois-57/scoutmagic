<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The time-based one-time password of RFC 6238, as an authenticator app
 * computes it (issue #2261, lot B).
 *
 * **Written here rather than taken from a library.** The algorithm is
 * RFC 4226's HOTP over a counter of 30-second periods: an HMAC, a dynamic
 * truncation and a modulo, a dozen lines that RFC 6238's own test vectors
 * pin exactly (`Tests\Core\Security\TotpTest`). What a library would add is
 * what this site does not want from it — a choice of algorithms, digits and
 * periods to get wrong — while what the site does need, the anti-replay of
 * an accepted period and the throttle counted before the comparison, no
 * library does for it: they live in Core\Security\AuthenticatorAppService.
 * A dependency is one more package to audit, inventory and keep fresh at
 * every release (`scripts/release.sh`), for the part that is easiest to
 * write and to test.
 *
 * Production is fixed to SHA-1, six digits, thirty seconds: the only set
 * every authenticator app reads from an `otpauth://` URI, Google's and
 * Microsoft's included. The algorithm and the number of digits are
 * parameters of codeAt() only so the RFC's vectors (eight digits, SHA-256
 * and SHA-512 too) can be checked against it.
 */
final class Totp
{
    public const PERIOD_SECONDS = 30;
    public const DIGITS = 6;

    /** Periods accepted on each side of the current one: one, never two. */
    public const TOLERANCE_PERIODS = 1;

    /** 160 bits, the length RFC 4226 recommends and every app accepts. */
    public const SECRET_BYTES = 20;

    /** The period $unixTime falls in (RFC 6238's T, with T0 = 0). */
    public static function periodAt(int $unixTime): int
    {
        return intdiv($unixTime, self::PERIOD_SECONDS);
    }

    /**
     * The code for $period (RFC 4226 § 5.3): HMAC of the counter as eight
     * big-endian bytes, dynamic truncation, modulo 10^digits, left-padded.
     *
     * @param 'sha1'|'sha256'|'sha512' $algorithm
     */
    public static function codeAt(
        string $secret,
        int $period,
        int $digits = self::DIGITS,
        string $algorithm = 'sha1'
    ): string {
        $hash = hash_hmac($algorithm, pack('J', $period), $secret, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The period whose code $code is, among the current one and
     * TOLERANCE_PERIODS on each side of it, or null.
     *
     * Every candidate is computed and compared with hash_equals(), whatever
     * matched first: neither the comparison nor the number of comparisons
     * says which period, or which digit, was right. A code that is not six
     * digits is compared all the same, against nothing it could match.
     */
    public static function matchingPeriod(string $secret, string $code, int $unixTime): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        $wellFormed = preg_match('/^\d{' . self::DIGITS . '}$/', $code) === 1;
        $current = self::periodAt($unixTime);

        $matched = null;
        for ($delta = -self::TOLERANCE_PERIODS; $delta <= self::TOLERANCE_PERIODS; $delta++) {
            $period = $current + $delta;
            if (hash_equals(self::codeAt($secret, $period), $wellFormed ? $code : '') && $matched === null) {
                $matched = $period;
            }
        }

        return $wellFormed ? $matched : null;
    }
}
