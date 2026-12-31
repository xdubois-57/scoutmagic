<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * What became of a code from an authenticator app (issue #2261): accepted,
 * refused, or not even compared because the account or the source is
 * locked out (Core\Security\LoginThrottler, counted before comparing).
 */
final class TotpCodeCheck
{
    private function __construct(
        public readonly bool $accepted,
        public readonly int $lockedSeconds,
        /** Only for an enrolment: whether a previous app was replaced. */
        public readonly bool $replaced = false
    ) {
    }

    public static function accepted(bool $replaced = false): self
    {
        return new self(true, 0, $replaced);
    }

    public static function refused(): self
    {
        return new self(false, 0);
    }

    public static function locked(int $seconds): self
    {
        return new self(false, max(1, $seconds));
    }

    public function isLocked(): bool
    {
        return $this->lockedSeconds > 0;
    }
}
