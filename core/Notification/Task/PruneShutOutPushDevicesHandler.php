<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification\Task;

use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Removes the push devices of accounts that can no longer sign in (issue
 * #1915): an address taken off a member record, a family that left the
 * unit. A notification not yet dispatched is already withheld from them
 * (NotificationService::isShutOut()); this is what stops their devices
 * being kept at all, including those orphaned before it existed.
 *
 * Self-reschedules daily; seeded by public/scheduler-bootstrap.php.
 */
class PruneShutOutPushDevicesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'prune_shut_out_push_devices';
    public const REFERENCE = 'daily';
    private const INTERVAL_SECONDS = 86400;

    public function handle(array $payload, TaskContext $context): void
    {
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context): void {
                $context->notifications?->pruneDevicesOfShutOutAccounts();
            },
            static function () use ($context): void {
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))
                    ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }
}
