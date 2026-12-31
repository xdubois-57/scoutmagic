<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * What this site knows of a communication a former site gave (issue
 * #2273): whether it can be a new receivable's, and which movements would
 * pay for it. The analysis and the writing read it here, so that the
 * preview counts exactly what the import attaches.
 */
final class CommunicationStanding
{
    public function __construct(private ImposedCommunication $found)
    {
    }

    /** Twelve digits, the last two checking the first ten. */
    public function isValid(): bool
    {
        return $this->found->status !== ImposedCommunication::STATUS_INVALID;
    }

    /** Already given to a receivable of this site, deleted ones included. */
    public function isTaken(): bool
    {
        return $this->found->status === ImposedCommunication::STATUS_TAKEN;
    }

    /** False when a movement may carry it and not be listed. */
    public function isHistoryComplete(): bool
    {
        return $this->found->historyComplete;
    }

    /**
     * The movements that pay for the receivable: they can be attached and
     * are dated from $reconcileFrom (`Y-m-d`) on, oldest first.
     *
     * @return list<CarryingMovement>
     */
    public function paying(string $reconcileFrom): array
    {
        return $this->attachable(static fn (string $date): bool => $date >= $reconcileFrom);
    }

    /**
     * Those set aside for their date alone: they paid an earlier campaign.
     *
     * @return list<CarryingMovement>
     */
    public function tooEarly(string $reconcileFrom): array
    {
        return $this->attachable(static fn (string $date): bool => $date < $reconcileFrom);
    }

    /**
     * @param \Closure(string): bool $dated
     * @return list<CarryingMovement>
     */
    private function attachable(\Closure $dated): array
    {
        return array_values(array_filter(
            $this->found->movements,
            static fn (CarryingMovement $m): bool => $m->isAttachable() && $dated(substr($m->date, 0, 10))
        ));
    }
}
