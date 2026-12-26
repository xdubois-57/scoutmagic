<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * How far a source is held back (#2108, D3): first a check a person passes,
 * then a suspension that gets longer each time it comes back within
 * OFFENCE_MEMORY_DAYS.
 */
enum FirewallTier: int
{
    /** A source that stays quiet this long starts again from the check. */
    public const OFFENCE_MEMORY_DAYS = 30;

    case None = 0;
    case Check = 1;
    case OneHour = 2;
    case OneDay = 3;
    case OneWeek = 4;

    public static function forOffence(int $number): self
    {
        return match (true) {
            $number <= 0 => self::None,
            $number === 1 => self::Check,
            $number === 2 => self::OneHour,
            $number === 3 => self::OneDay,
            default => self::OneWeek,
        };
    }

    public function durationSeconds(): int
    {
        return match ($this) {
            self::None => 0,
            self::Check, self::OneHour => 3600,
            self::OneDay => 86400,
            self::OneWeek => 7 * 86400,
        };
    }

    /** As « Sources freinées en ce moment » names it. */
    public function label(): string
    {
        return match ($this) {
            self::None => 'Aucun',
            self::Check => 'Vérification',
            self::OneHour => 'Bloquée 1 h',
            self::OneDay => 'Bloquée 24 h',
            self::OneWeek => 'Bloquée 7 jours',
        };
    }

    /** A suspension, as opposed to a check the visitor can pass. */
    public function isSuspension(): bool
    {
        return $this->value >= self::OneHour->value;
    }

    public function atLeast(self $other): self
    {
        return $this->value >= $other->value ? $this : $other;
    }
}
