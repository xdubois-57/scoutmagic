<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\CoreTaskHandlers;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\DetachedCredentialsService;
use Core\Security\EncryptionService;
use Core\Security\Task\RetireDetachedCredentialsHandler;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class RetireDetachedCredentialsHandlerTest extends TestCase
{
    public function testItRetiresThenArmsTheNextDay(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new UserAccountRepository($pdo, $encryption);
        $account = $accounts->create('partie@example.be');
        $accounts->updatePasswordHash($account->id, 'hash');
        $accounts->setUnreferencedSince($account->id, new \DateTimeImmutable('-40 days'));
        $pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('A', '2020-09-01', '2021-08-31')");
        $yearId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO import_journal (scout_year_id, user_account_id, line_count, member_count, imported_at)
             VALUES (?, ?, 1, 1, ?)'
        )->execute([$yearId, $account->id, (new \DateTimeImmutable('-50 days'))->format('Y-m-d H:i:s')]);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($pdo);
        // The real service: the time of the pass is a setting it declares itself.
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '', 'text', 'Année', 'D');
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $yearId);
        $settings->register(DetachedCredentialsService::LAST_PASS_SETTING, '', 'text', 'L', 'D', editable: false);
        $settings->setInternal(
            DetachedCredentialsService::LAST_PASS_SETTING,
            (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s')
        );

        (new RetireDetachedCredentialsHandler())->handle([], new TaskContext(
            $connection,
            $encryption,
            $this->createStub(MailService::class),
            $this->createStub(JournalService::class),
            $settings,
            $accounts,
            sys_get_temp_dir()
        ));

        $this->assertFalse($accounts->hasPassword($account->id));
        $this->assertGreaterThan(
            (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
            $settings->get(DetachedCredentialsService::LAST_PASS_SETTING)
        );
        $next = (new SchedulerService(new SchedulerRepository($pdo)))->find(
            'core',
            RetireDetachedCredentialsHandler::TASK_KEY,
            RetireDetachedCredentialsHandler::REFERENCE
        );
        $this->assertSame('pending', $next['status'] ?? null);
    }
}
