<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Review;

/**
 * One confirmed review of the register and of the privacy policy: the
 * review's year, when it was confirmed and by which account (« Décidé » :
 * the confirmation keeps its date and its author). A date or an author
 * that could not be read is null, never invented.
 */
final class PrivacyReview
{
    public function __construct(
        public readonly int $year,
        public readonly ?\DateTimeImmutable $confirmedAt,
        public readonly ?int $confirmedBy
    ) {
    }
}
