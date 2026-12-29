<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * A receivable to raise under a communication the payer was given
 * elsewhere, and what a person decided of the movements that carry it
 * already (issue #2201).
 */
final class ImposedReceivable
{
    /**
     * @param list<int> $attach the movements ticked: they pay for it
     * @param string $fingerprint what ImposedCommunication::fingerprint()
     *        gave with the list the choice was made on. The attachable
     *        movements of that list that are not in $attach pay nothing
     *        for this receivable, whatever the automatic pass would say.
     */
    public function __construct(
        public readonly string $sourceModule,
        public readonly int $sourceReferenceId,
        public readonly int $accountId,
        public readonly int $amountCents,
        public readonly string $communication,
        public readonly ?string $label,
        public readonly int $categoryId,
        public readonly array $attach,
        public readonly string $fingerprint,
        public readonly ?int $actorUserAccountId
    ) {
    }
}
