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
 * Retention purge for individual posts, daily: a post is deleted
 * groups_post_retention_months after its LAST ACTIVITY — its publication,
 * a reply or a reaction — with its replies, reactions, reports, media and
 * cached link image, rows and stored objects alike.
 *
 * A pinned post is never purged, at any age: pinning is somebody
 * deliberately keeping it.
 *
 * One batch per run (Service\GroupLifecycleService), so the first run on
 * an install with years of history does not attempt thousands of
 * deletions — each of which is network I/O against a storage bucket — in
 * a single pass.
 */
class PurgePostsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_posts';

    /**
     * A week, not an hour. This is the one pass of the four that deletes
     * for good, and on a unit where it never ran it meets a backlog: every
     * message past the retention window starts going, a batch per night. The week is the
     * margin between the chain being armed by an update and the first
     * deletion — time for the archive pass to run, for the journal to show
     * what the module does, and for a unit that wants longer retention to
     * raise the setting first (issue #1649).
     */
    private const FIRST_RUN_DELAY_SECONDS = 7 * 86400;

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
        GroupsTaskFactory::lifecycle($context)->purgePosts();

        GroupsTaskFactory::rescheduleDaily($context, self::TASK_KEY);
    }
}
