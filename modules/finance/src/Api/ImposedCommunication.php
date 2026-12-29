<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/** What {@see ImposedCommunicationInterface::check()} found. */
final class ImposedCommunication
{
    /** Not twelve digits, or the last two do not check the first ten. */
    public const STATUS_INVALID = 'invalid';
    /** Already given to a receivable of this site, deleted ones included. */
    public const STATUS_TAKEN = 'taken';
    public const STATUS_FREE = 'free';

    /**
     * @param ?string $communication the canonical `+++NNN/NNNN/NNNNN+++`,
     *        null when invalid
     * @param list<CarryingMovement> $movements oldest first; empty unless free
     * @param bool $historyComplete false when a movement may carry the
     *        communication and not be listed: one imported before the index
     *        existed and not read yet, or one whose text is unreadable
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $communication = null,
        public readonly array $movements = [],
        public readonly bool $historyComplete = true
    ) {
    }

    /**
     * What a choice made on this list is worth only as long as the list is
     * the same: {@see ImposedReceivable}. No secret.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->communication,
            array_map(
                static fn (CarryingMovement $m): array => [$m->transactionId, $m->state, $m->availableCents],
                $this->movements
            ),
        ]));
    }

    public function isFree(): bool
    {
        return $this->status === self::STATUS_FREE;
    }
}
