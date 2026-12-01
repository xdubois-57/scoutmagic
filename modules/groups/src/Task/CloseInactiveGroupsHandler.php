<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Task;

use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * The daily automatic archiving (issue #1350), in two passes:
 *
 * - groups whose scout year is over (ended before the public year
 *   started) get their archive date — Service\GroupLifecycleService::
 *   archiveEndedYears();
 * - groups nobody has used for groups_inactivity_close_months are
 *   archived — archiveInactive().
 *
 * An archived group is read-only and stays fully visible to its members —
 * this is not a deletion and not a hiding, and the purge that eventually
 * follows is a separate task months later, counted from the date stamped
 * here. Neither pass touches a group that already has a date.
 *
 * The class and its task key keep their historical names on purpose:
 * the key is what each install's scheduler queue holds a pending run
 * under, and renaming it would leave that run pointing at nothing.
 */
class CloseInactiveGroupsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'close_inactive_groups';

    /**
     * An hour. Archiving is not hiding: an archived group stays fully visible
     * to its members, read-only, and its date is what the purge counts from —
     * so the groups this first pass archives start their purge clock now.
     */
    private const FIRST_RUN_DELAY_SECONDS = 3600;

    /**
     * Seed the chain — from the shared scheduler bootstrap, inside the
     * module's enabled block (issue #1649). The handler only re-arms its
     * successor; without this first occurrence nothing ever started it.
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        GroupsTaskFactory::seedDaily($scheduler, self::TASK_KEY, self::FIRST_RUN_DELAY_SECONDS);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $lifecycle = GroupsTaskFactory::lifecycle($context);
        $lifecycle->archiveEndedYears();
        $lifecycle->archiveInactive();

        GroupsTaskFactory::rescheduleDaily($context, self::TASK_KEY);
    }
}
