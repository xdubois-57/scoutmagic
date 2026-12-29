<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/** A bank movement that carries a given structured communication (issue #2201). */
final class CarryingMovement
{
    /** A credit of the right account with something left to attach. */
    public const STATE_ATTACHABLE = 'attachable';
    public const STATE_DEBIT = 'debit';
    /** On another account than the receivable's (« Mauvais compte »). */
    public const STATE_OTHER_ACCOUNT = 'other_account';
    /** A treasurer said it pays no receivable. */
    public const STATE_NOT_A_PAYMENT = 'not_a_payment';
    /** Nothing left on it: other receivables have it all. */
    public const STATE_FULLY_ALLOCATED = 'fully_allocated';

    /**
     * @param int $amountCents signed: negative for a debit
     * @param int $availableCents what is left to attach; 0 unless attachable
     */
    public function __construct(
        public readonly int $transactionId,
        public readonly string $date,
        public readonly int $amountCents,
        public readonly string $accountName,
        public readonly string $state,
        public readonly int $availableCents
    ) {
    }

    public function isAttachable(): bool
    {
        return $this->state === self::STATE_ATTACHABLE;
    }
}
