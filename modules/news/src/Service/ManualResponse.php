<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

/** What a superadmin decides when adding a response by hand (issue #2201). */
final class ManualResponse
{
    /**
     * @param string $token the dialog's single-use token, 32 hexadecimal digits
     * @param ?string $communication the structured communication the family
     *        already has, null to make one up
     * @param list<int> $attach the bank movements ticked as paying for it
     * @param string $fingerprint what the check of the communication
     *        returned with those movements
     */
    public function __construct(
        public readonly string $token,
        public readonly int $actorUserAccountId,
        public readonly bool $sendConfirmation = false,
        public readonly ?string $communication = null,
        public readonly array $attach = [],
        public readonly string $fingerprint = ''
    ) {
    }
}
