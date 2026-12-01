<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Task;

use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Groups\Repository\RateLimitRepository;

/**
 * Deletes discussion_group_rate_limits rows older than the rate-limit
 * window. Self-reschedules daily, exactly like
 * Modules\Retro\Task\PurgeRateLimitHandler (and, before it,
 * Core\Maintenance\Task\AutoBackupHandler), rather than being a
 * first-class recurring task.
 */
class PurgeRateLimitHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_rate_limits';
    private const REFERENCE = 'daily';

    /**
     * An hour: the first run follows the first request by the time the rows
     * it would delete are already old, and the chain is daily from there.
     */
    private const FIRST_RUN_DELAY_SECONDS = 3600;

    /**
     * Seed the chain — from the shared scheduler bootstrap, inside the
     * module's enabled block (issue #1595). The handler only re-arms its
     * successor; without this first occurrence nothing ever started it, and
     * the table of rate-limit rows grew for ever. seed() and not rearm(),
     * see SchedulerService::seed(): a chain already live, running included,
     * is left alone, and one that was doubled collapses to one.
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('groups', self::TASK_KEY, self::REFERENCE, self::FIRST_RUN_DELAY_SECONDS);
    }

    /**
     * Comfortably longer than Service\RateLimitService::WINDOW_MINUTES —
     * the rows are useless well before this, and keeping the retention
     * loose means a missed run never silently widens someone's budget.
     */
    private const RETENTION_HOURS = 6;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $repository = new RateLimitRepository($pdo);

        $cutoff = (new \DateTimeImmutable('-' . self::RETENTION_HOURS . ' hours'))->format('Y-m-d H:i:s');
        $repository->deleteOlderThan($cutoff);

        $schedulerService = new SchedulerService(new SchedulerRepository($pdo));
        $existing = $schedulerService->find('groups', self::TASK_KEY, self::REFERENCE);
        if ($existing !== null && $existing['status'] === 'pending' && strtotime($existing['run_at']) > time()) {
            return;
        }

        $schedulerService->rearm('groups', self::TASK_KEY, self::REFERENCE, new \DateTimeImmutable('+1 day'));
    }
}
