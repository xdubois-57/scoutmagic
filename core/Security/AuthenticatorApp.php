<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * What « Mon compte » shows of an account's authenticator app (issue
 * #2261): when it was added and last used. Never the secret — that stays
 * inside AuthenticatorAppRepository and AuthenticatorAppService.
 */
final class AuthenticatorApp
{
    public function __construct(
        public readonly \DateTimeImmutable $addedAt,
        public readonly ?\DateTimeImmutable $lastUsedAt
    ) {
    }
}
