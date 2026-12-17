<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Task;

use Core\Privacy\Retention\RetentionPurge;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * The retention purge of the RGPD chantier (#1672, IT-04, decisions D1, D2,
 * D7): erases the former members past the configured duration, then the
 * accounts nobody uses any more, a bounded batch per pass — see
 * {@see RetentionPurge} for what one pass does, and why nobody is erased
 * by the duration before a superadmin confirmed it.
 *
 * A core task, not a module's: the members and the accounts are the
 * core's, and the purge must run whatever modules are enabled. Seeded by
 * `public/scheduler-bootstrap.php`; re-armed (RecurringRun) whether the pass
 * worked or threw — daily, or within the hour while former members remain.
 */
class PurgeFormerMembersHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'privacy_retention_purge';
    public const REFERENCE = 'daily';

    private const INTERVAL_SECONDS = 86400;

    /** The next pass, while a batch did not reach everybody. */
    private const CATCH_UP_SECONDS = 3600;

    public function handle(array $payload, TaskContext $context): void
    {
        /** @var int $remaining set by the run, read by the re-arm (RecurringRun) */
        $remaining = 0;
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context, &$remaining): void {
                $result = (new RetentionPurge($context))->runPass(new \DateTimeImmutable());
                $remaining = $result['remaining'];
            },
            static function () use ($context, &$remaining): void {
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->rearmAfter(
                    'core',
                    self::TASK_KEY,
                    self::REFERENCE,
                    $remaining > 0 ? self::CATCH_UP_SECONDS : self::INTERVAL_SECONDS
                );
            }
        );
    }
}
