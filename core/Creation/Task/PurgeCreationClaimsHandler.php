<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation\Task;

use Core\Creation\CreationClaimRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Drops the creation tokens older than a day (issue #2144). A double tap is
 * a matter of seconds and a form left open overnight is sent once; past
 * that a row only says that an account created something.
 *
 * Hourly rather than daily, so that « 24 heures » means a day and not two.
 */
class PurgeCreationClaimsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_creation_claims';
    public const REFERENCE = 'hourly';
    public const RETENTION_HOURS = 24;

    private const INTERVAL_SECONDS = 3600;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        $cutoff = (new \DateTimeImmutable('-' . self::RETENTION_HOURS . ' hours'))->format('Y-m-d H:i:s');
        (new CreationClaimRepository($pdo))->deleteClaimedBefore($cutoff);

        (new SchedulerService(new SchedulerRepository($pdo)))
            ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
