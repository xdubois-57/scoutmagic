<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

class MagicLinkRecord
{
    public function __construct(
        public readonly int $id,
        public readonly string $emailBlindIndex,
        public readonly string $tokenHash,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly bool $used,
        public readonly ?\DateTimeImmutable $confirmedAt,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?string $matchCodeHash = null,
        public readonly int $matchAttempts = 0,
        public readonly ?\DateTimeImmutable $collectedAt = null,
        /**
         * The version of the privacy policy whose box was ticked when the
         * link was asked for (chantier RGPD, IT-06) — recorded once the
         * session opens. Null on a link from before it, or when the form
         * carried no version.
         */
        public readonly ?string $policyVersion = null
    ) {
    }
}
