<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Task;

use Core\Config\ScoutYearService;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\ScoutYear\ScoutYearAdjacency;

/**
 * Creates the missing section groups, daily.
 *
 * The work itself is Service\SectionGroupSyncService's and is idempotent,
 * so this handler is a schedule and nothing more — the same service runs
 * on the module's own page load, and neither caller needs to know about
 * the other.
 *
 * Runs for the years people are actually SERVED, and those only
 * (issue #1685): the current PUBLIC year, and the year activated for the
 * staff (`staff_scout_year_id`) while it is the public year or the one
 * right after it — the same bound ScoutYearResolver::
 * getAuthorizationYear() puts on it. That second year is what lets a
 * chief prepare a new year's groups before the public switch: the
 * staff-year mechanism (ARCHITECTURE.md §8.26) already shows a chief that
 * year's content, so the group only has to exist. Activating it already
 * demands a successful import (Core\ScoutYear\ScoutYearAdminService), so
 * nothing more is asked here.
 *
 * A year that merely EXISTS is never enough. Finances declares the next
 * two years ahead (FiscalYearRepository::findAllOrdered()), the year
 * picker the next one: looping over every year from the public one on
 * gave each of them a full set of empty groups nobody could tell apart.
 * The page load covers the remaining case — the year of the session
 * opening /groups (Controller\GroupController::index()).
 */
class EnsureSectionGroupsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'ensure_section_groups';

    /**
     * An hour: creating the section groups of the current and staff years
     * is additive, and the module's own page already does it on load.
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
        $pdo = $context->connection->getPdo();
        $scoutYearService = new ScoutYearService($pdo);
        $sync = GroupsTaskFactory::sectionGroupSync($context);

        // The CONFIGURED public year, the same one the purge protects
        // (Service\GroupLifecycleService) — the two must agree, or one
        // would recreate what the other just deleted. Never a past year:
        // its groups either already exist or were deliberately purged.
        foreach (self::servedYearIds($context, $scoutYearService) as $yearId) {
            $created = $sync->sync($yearId);
            if ($created > 0) {
                $context->journal->log(
                    'groups',
                    'section_groups_created',
                    'info',
                    'Groupes de section créés automatiquement',
                    ['scout_year_id' => $yearId, 'created' => $created],
                    null
                );
            }
        }

        GroupsTaskFactory::rescheduleDaily($context, self::TASK_KEY);
    }

    /**
     * The public year, then the staff year when it is set, still exists
     * and is the public year or the next one.
     *
     * @return list<int>
     */
    private static function servedYearIds(TaskContext $context, ScoutYearService $scoutYearService): array
    {
        $resolver = GroupsTaskFactory::scoutYearResolver($context);
        $public = $resolver->getCurrentPublicYear();
        $ids = [(int) $public['id']];

        $staffId = $resolver->getStaffYearId();
        $staff = $staffId !== null ? $scoutYearService->findById($staffId) : null;
        if (
            $staff !== null && (int) $staff['id'] !== (int) $public['id']
            && ScoutYearAdjacency::isCandidateFor((string) $staff['label'], (string) $public['label'])
        ) {
            $ids[] = (int) $staff['id'];
        }

        return $ids;
    }
}
