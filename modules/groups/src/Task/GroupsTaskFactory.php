<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Task;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Import\MemberYearRepository;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Modules\Gallery\Api\DelegatedAlbumManager;
use Modules\Gallery\Api\DelegatedAlbumManagerFactory;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Repository\PostLinkRepository;
use Modules\Groups\Repository\PostMediaRepository;
use Modules\Groups\Repository\PostRepository;
use Modules\Groups\Repository\ReplyRepository;
use Modules\Groups\Service\GroupActivityService;
use Modules\Groups\Service\GroupArchiveRule;
use Modules\Groups\Service\GroupLifecycleService;
use Modules\Groups\Service\PostLinkService;
use Modules\Groups\Service\PostMediaService;
use Modules\Groups\Service\PostService;
use Modules\Groups\Service\RateLimitService;
use Modules\Groups\Service\ReplyService;
use Modules\Groups\Service\SectionGroupSyncService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * Builds this module's lifecycle services from a TaskContext.
 *
 * Core\Scheduler\SchedulerRunner instantiates every handler with a bare
 * `new $handlerClass()`, so a handler has no constructor injection to
 * lean on and must assemble what it needs from $context. Four handlers
 * needing overlapping stacks would otherwise be four copies of the same
 * twenty lines, drifting apart the first time a constructor changed —
 * hence one place.
 *
 * The gallery half comes from gallery's own
 * Api\DelegatedAlbumManagerFactory rather than being reassembled here:
 * a consuming module has no business knowing gallery's internal
 * constructors (ARCHITECTURE.md §7.5).
 */
final class GroupsTaskFactory
{
    /** The reference of the four daily lifecycle chains. */
    public const DAILY_REFERENCE = 'daily';

    public static function lifecycle(
        TaskContext $context,
        ?DelegatedAlbumManager $albumManager = null
    ): GroupLifecycleService
    {
        $pdo = $context->connection->getPdo();
        $albumManager ??= DelegatedAlbumManagerFactory::fromTaskContext($context);

        $groupRepository = new GroupRepository($pdo);
        $postRepository = new PostRepository($pdo);
        $replyRepository = new ReplyRepository($pdo);
        $fileRepository = new FileRepository($pdo);

        $postMediaService = new PostMediaService(
            $albumManager,
            new PostMediaRepository($pdo),
            $groupRepository,
            $replyRepository
        );

        return new GroupLifecycleService(
            $groupRepository,
            $postRepository,
            $postMediaService,
            // The link service is only ever asked to DELETE here, so its
            // fetch-side collaborators are the cheapest thing that
            // satisfies the constructor — nothing below reaches the
            // network on a deletion path.
            new PostLinkService(
                new NullLinkPreviewFetcher(),
                new \Modules\Groups\Service\LinkFetchThrottleService(
                    new \Modules\Groups\Repository\LinkFetchLogRepository($pdo)
                ),
                new PostLinkRepository($pdo),
                new UploadHandler(
                    $fileRepository,
                    $context->storagePath,
                    new \Core\Storage\DiskBudget($context->storagePath, $context->settings)
                ),
                $fileRepository,
                $context->storagePath
            ),
            new ReplyService(
                $replyRepository,
                new GroupActivityService($groupRepository, $postRepository),
                $postMediaService,
                new RateLimitService(new \Modules\Groups\Repository\RateLimitRepository($pdo))
            ),
            new PostService(
                $postRepository,
                new GroupActivityService($groupRepository, $postRepository),
                new RateLimitService(new \Modules\Groups\Repository\RateLimitRepository($pdo))
            ),
            $albumManager,
            new ScoutYearService($pdo),
            self::scoutYearResolver($context),
            $context->settings,
            $context->journal,
            self::archiveRule($context)
        );
    }

    /**
     * The CONFIGURED public year is what both the ensure task and the
     * purge protection have to agree on — see
     * Service\GroupLifecycleService::protectedScoutYearIds().
     */
    public static function scoutYearResolver(TaskContext $context): ScoutYearResolver
    {
        $pdo = $context->connection->getPdo();

        return new ScoutYearResolver(
            new ScoutYearService($pdo),
            $context->settings,
            new MemberYearRepository($pdo)
        );
    }

    /**
     * Service\GroupArchiveRule over the same configured public year the
     * resolver above serves — what decides which years are over.
     */
    public static function archiveRule(TaskContext $context): GroupArchiveRule
    {
        return new GroupArchiveRule(
            self::scoutYearResolver($context),
            new ScoutYearService($context->connection->getPdo())
        );
    }

    public static function sectionGroupSync(TaskContext $context): SectionGroupSyncService
    {
        $pdo = $context->connection->getPdo();

        return new SectionGroupSyncService(
            new SectionService(
                new SectionRepository($context->connection),
                new MemberProfileRepository($context->connection, $context->encryption, new MemberBadgeRepository($pdo))
            ),
            new GroupRepository($pdo),
            new GroupSectionRepository($pdo)
        );
    }

    /**
     * The daily self-reschedule every handler in this module ends with.
     * Core\Scheduler has no first-class recurring task, so each run books
     * its own successor — the same pattern as Core\Notification\Task\
     * PurgeNotificationsHandler and Core\Maintenance\Task\
     * AutoBackupHandler, and the reason a changed setting takes effect on
     * the next run rather than needing a restart.
     */
    public static function rescheduleDaily(TaskContext $context, string $taskKey): void
    {
        // Guarded (`rearmAfter`, not `scheduleAfter`): a successor already
        // queued — by a seeder that ran in the meantime, or by a run that was
        // started by hand — is the chain, and a second one would double the
        // work every night from then on. The row this very run claimed is
        // `processing`, so the guard does not see it and queues the successor.
        $scheduler = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));
        $scheduler->rearmAfter('groups', $taskKey, self::DAILY_REFERENCE, 86400);
    }

    /**
     * Queues the FIRST run of one of the four daily lifecycle chains, from
     * the shared scheduler bootstrap (issue #1649): the handlers only re-arm
     * their successor, and nothing ever started them. `seedAfter()`, not a
     * re-arm: a chain already alive — running included — is left alone, and
     * one that was doubled collapses to one (SchedulerService::seed()). The
     * reference is the one `rescheduleDaily()` re-arms under.
     */
    public static function seedDaily(SchedulerService $scheduler, string $taskKey, int $firstRunDelaySeconds): void
    {
        $scheduler->seedAfter('groups', $taskKey, self::DAILY_REFERENCE, $firstRunDelaySeconds);
    }
}
