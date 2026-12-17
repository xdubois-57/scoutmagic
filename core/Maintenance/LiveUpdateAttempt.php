<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Service\DateInput;

/**
 * An update attempt that is still alive — queued with a task that will run
 * it, or running and not silent past the watchdog (issue #1869). Built only
 * by {@see UpdateRequestGuard::liveAttempt()}.
 */
final class LiveUpdateAttempt
{
    /**
     * @param array<string, mixed>|null $task the `scheduled_actions` row that
     *        will run (or is running) this attempt, when there is one
     */
    public function __construct(
        public readonly UpdateHistory $history,
        public readonly ?array $task
    ) {
    }

    /**
     * Still queued, not yet started — the site has not been touched.
     */
    public function isQueued(): bool
    {
        return $this->history->status === 'pending';
    }

    /**
     * When the queued task is due, if that is later than $now — an install
     * waiting for its weekly slot. Null for anything due already (an
     * immediate install waiting for its artifact re-queues itself a minute
     * at a time, and that wait is not a planned date).
     */
    public function scheduledFor(?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        if (!$this->isQueued() || $this->task === null || ($this->task['status'] ?? '') !== 'pending') {
            return null;
        }

        $runAt = DateInput::fromStorage(is_string($this->task['run_at'] ?? null) ? $this->task['run_at'] : null);
        if ($runAt === null) {
            return null;
        }

        // A margin, so that the minute-by-minute re-queue of an install
        // waiting for its artifact never reads as « programmée ».
        $threshold = ($now ?? new \DateTimeImmutable())->add(new \DateInterval('PT5M'));

        return $runAt > $threshold ? $runAt : null;
    }

    /**
     * The reference the queued task carries — how a weekly slot is told from
     * an immediate install.
     */
    public function taskReference(): ?string
    {
        $reference = $this->task['reference'] ?? null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }
}
