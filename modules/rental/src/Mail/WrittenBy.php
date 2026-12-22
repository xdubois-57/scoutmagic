<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

/**
 * Who wrote an e-mail from « Écrire au locataire », and what (#1966, D3):
 * the member, or the account when no member did — a superadmin acts as
 * their account (#1418) — and the words alone, without the e-mail the
 * module puts around them.
 */
final class WrittenBy
{
    public function __construct(
        public readonly string $text,
        public readonly ?int $memberId,
        public readonly ?int $accountId
    ) {
    }
}
