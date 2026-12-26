<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Retention;

/**
 * How a purge task reads a retention duration from a setting (issue #2103,
 * same class as #1692): a whole number of at least one, nothing else.
 *
 * A cast would read `0.5` as 0 — a cutoff of today — `-1` as a cutoff in
 * the future, and `abc` as 0: each time, everything the purge covers would
 * go at once, or a duration of one day or one month would. So a value that
 * is not a whole number of at least one is never converted: the purge uses
 * its declared default, and the caller says so in the journal (maintainer's
 * decision of 26 December 2026). An absent or empty setting is the default,
 * silently. A whole number written another way (`180.0`, `+180`, `18e1`)
 * is read as that number, as the cast did. The setting's own
 * `validation_regex` refuses all of these when
 * it is saved; this is for a value saved before that, or written by hand.
 */
final class RetentionSetting
{
    private function __construct(
        public readonly int $amount,
        public readonly bool $invalid
    ) {
    }

    /**
     * @param int $maximum above it a duration reads as $maximum: PHP's date
     *        arithmetic on an absurd number wraps round into the future
     */
    public static function read(mixed $configured, int $default, int $maximum): self
    {
        if ($default < 1 || $maximum < $default) {
            throw new \InvalidArgumentException('A retention default is at least 1 and at most its maximum.');
        }
        if ($configured === null) {
            return new self($default, false);
        }
        if (!is_scalar($configured)) {
            return new self($default, true);
        }
        $value = trim((string) $configured);
        if ($value === '') {
            return new self($default, false);
        }
        if (preg_match('/^\+?0*([1-9][0-9]*)$/', $value, $digits) === 1) {
            $amount = filter_var($digits[1], FILTER_VALIDATE_INT);

            return new self(is_int($amount) ? min($amount, $maximum) : $maximum, false);
        }
        // A whole number written another way (`180.0`, `18e1`) was read as
        // that number before (PR #2107 review): kept, so an upgrade never
        // shortens a duration nobody changed. A fraction is not.
        if (is_numeric($value)) {
            $number = (float) $value;
            if (is_finite($number) && $number >= 1 && floor($number) === $number) {
                return new self($number >= $maximum ? $maximum : (int) $number, false);
            }
        }

        return new self($default, true);
    }
}
