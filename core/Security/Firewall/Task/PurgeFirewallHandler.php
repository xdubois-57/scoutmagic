<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\Task;

use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\UsedPuzzleRepository;

/**
 * Deletes what the firewall no longer needs (#2108): the sources past their
 * term, the scores past their day, the spent puzzles past theirs, the daily
 * figures past the retention below. Hourly, because a source that only met a few 404 is kept an hour.
 *
 * It decides nothing: a tier past its term is over whether the row is gone
 * or not (FirewallSource::activeTier()).
 */
class PurgeFirewallHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_firewall';
    public const REFERENCE = 'hourly';
    private const INTERVAL_SECONDS = 3600;
    private const COUNTER_RETENTION_DAYS = 62;

    public function handle(array $payload, TaskContext $context): void
    {
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context): void {
                self::purge($context->connection->getPdo());
            },
            static function () use ($context): void {
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))
                    ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }

    private static function purge(\PDO $pdo): void
    {
        $now = new \DateTimeImmutable();
        $sources = new FirewallSourceRepository($pdo);
        $sources->deleteExpired($now);
        $sources->forgetReputations($now->modify('-' . SecondOpinion::SCORE_KEPT_HOURS . ' hours'));
        $sources->forgetConfirmations($now);
        (new UsedPuzzleRepository($pdo))->deleteExpired($now);
        (new FirewallCounterRepository($pdo))->deleteBefore($now->modify('-' . self::COUNTER_RETENTION_DAYS . ' days'));
    }
}
