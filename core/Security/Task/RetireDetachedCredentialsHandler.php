<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Task;

use Core\Config\ScoutYearService;
use Core\Contact\Device\DeviceCredentialRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\MemberYearRepository;
use Core\Member\MemberEmailRepository;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\AccountAccessRevoker;
use Core\Security\DetachedCredentialsService;
use Core\Security\RoleResolver;
use Core\Security\WebAuthnCredentialRepository;

/**
 * Daily: DetachedCredentialsService over every account (issue #2043). What
 * it takes back is journaled account by account, by AccountAccessRevoker.
 *
 * Self-reschedules; seeded by public/scheduler-bootstrap.php.
 */
class RetireDetachedCredentialsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'retire_detached_credentials';
    public const REFERENCE = 'daily';
    private const INTERVAL_SECONDS = 86400;

    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context, $pdo): void {
                (new DetachedCredentialsService(
                    $pdo,
                    $context->userAccounts,
                    new RoleResolver(
                        new MemberYearRepository($pdo),
                        $context->encryption,
                        $pdo,
                        new MemberEmailRepository($pdo, $context->encryption)
                    ),
                    new AuthorizationYearService(new ScoutYearService($pdo), $context->settings),
                    new ImportJournalRepository($pdo),
                    new AccountAccessRevoker(
                        new WebAuthnCredentialRepository($pdo),
                        new DeviceCredentialRepository($pdo),
                        $context->journal,
                        $context->notifications
                    ),
                    $context->settings
                ))->run();
            },
            static function () use ($pdo): void {
                (new SchedulerService(new SchedulerRepository($pdo)))
                    ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }
}
