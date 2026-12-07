<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * One follow-up note on a data-subject request (chantier RGPD, IT-10):
 * added, never rewritten, so that a page shown before another note can
 * never overwrite it. Decrypted; written by a superadmin, it may name
 * somebody, and it proves how the unit answered.
 */
final class PrivacyRequestNote
{
    public function __construct(
        public readonly int $id,
        public readonly int $requestId,
        public readonly string $text,
        public readonly \DateTimeImmutable $createdAt
    ) {
    }
}
