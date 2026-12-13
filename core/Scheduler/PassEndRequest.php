<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

/**
 * The one thing a task may leave on its context for the scheduler: that
 * its pass must end after it ({@see PassEnd}, issue #1440).
 *
 * A separate object, held readonly by {@see TaskContext}, so that the
 * context itself stays what `Tests\Core\Scheduler\TaskContextTest` pins —
 * nothing a handler can change for the tasks after it. This is not an
 * exception to that: {@see SchedulerRunner} reads the request after every
 * task and clears it as it reads, so it never reaches the next one.
 */
final class PassEndRequest
{
    private ?PassEnd $end = null;

    /** Asked twice, the stronger request wins ({@see PassEnd::strongest()}). */
    public function ask(PassEnd $end): void
    {
        $this->end = $end->strongest($this->end);
    }

    /** The request, cleared as it is read. */
    public function take(): ?PassEnd
    {
        $end = $this->end;
        $this->end = null;

        return $end;
    }
}
