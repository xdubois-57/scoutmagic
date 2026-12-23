<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Modules\Registration\Repository\ImportedMember;

/**
 * What « Lier à un membre Desk » would do, before it does it (issue
 * #2029): the member the number designates, how they differ from the
 * request's child, and the addresses that would become logins on their
 * record. Built by {@see ManualLinkPreviewService}, never stored.
 */
final class ManualLinkPreview
{
    /**
     * @param ?ImportedMember $member null for a member no scout year holds
     * @param ?string $memberSince label of their first scout year
     * @param array<int, string> $addresses secondary e-mail id => address,
     *        confirmed on the request and not yet on the member
     */
    public function __construct(
        public readonly int $memberId,
        public readonly string $deskId,
        public readonly ?ImportedMember $member,
        public readonly ?string $memberSince,
        public readonly bool $nameDiffers,
        public readonly bool $birthDateDiffers,
        public readonly bool $predatesRequest,
        public readonly array $addresses
    ) {
    }

    /**
     * Whether the link must be confirmed explicitly, and defaults to
     * leaving the addresses behind.
     */
    public function needsConfirmation(): bool
    {
        return $this->nameDiffers || $this->birthDateDiffers || $this->predatesRequest;
    }
}
