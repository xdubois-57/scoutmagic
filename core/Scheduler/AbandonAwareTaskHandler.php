<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

/**
 * A task handler that has something to put right when the scheduler gives
 * up on its task (#2148).
 *
 * The scheduler abandons a task whose passes died under it too many times
 * in a row (`SchedulerRepository::ABANDON_AFTER_ATTEMPTS`) and marks the
 * ROW failed. What the task was working on — a video « en cours de
 * traitement », an album « en cours de migration » — knows nothing of that
 * row, and stayed in its in-between state for good. A handler implementing
 * this is told, once, with the payload the task was queued with.
 *
 * Called by `SchedulerRunner` at the start of a pass, never inside a task.
 * It must be quick and must not queue the same task again: the work it
 * gives up on is the work that kept killing the pass. A throw here is
 * journaled and does not stop the pass.
 */
interface AbandonAwareTaskHandler extends TaskHandlerInterface
{
    /**
     * @param array<string, mixed> $payload the payload the task was queued with
     */
    public function onAbandoned(array $payload, TaskContext $context): void;
}
