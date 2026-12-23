<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Dmarc\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Feedback\Dmarc\DmarcRecord;
use Core\Mail\Feedback\Dmarc\DmarcReport;
use Core\Mail\Feedback\Dmarc\DmarcReportRepository;
use Core\Mail\Feedback\Dmarc\SourceNames;
use Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler;
use Core\Mail\MailService;
use Core\Net\ReverseLookup;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Net\ScriptedReverseLookup;
use Tests\DatabaseTestHelper;

/** The daily reading of the names the DMARC page shows (issue #2016). */
#[Group('database')]
final class ResolveDmarcSourceNamesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private TaskContext $context;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(SourceNames::SETTING_KEY, '', 'text', 'Noms', '', null, null, null, false, 58);
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );

        $now = new \DateTimeImmutable();
        (new DmarcReportRepository($this->pdo))->record(new DmarcReport(
            'google.com',
            'r-1',
            'unite.be',
            $now->modify('-2 days'),
            $now->modify('-1 day'),
            'none',
            [new DmarcRecord('203.0.113.42', 5, 'none', true, false, 'unite.be')]
        ), $now);
    }

    public function testItKeepsTheNamesAndArmsItsSuccessor(): void
    {
        $lookup = new ScriptedReverseLookup(
            ['203.0.113.42' => ['mail.hebergeur.example']],
            ['mail.hebergeur.example' => ['203.0.113.42']]
        );

        (new ResolveDmarcSourceNamesHandler($lookup))->handle([], $this->context);

        $this->assertSame(
            'mail.hebergeur.example',
            SourceNames::remembered($this->settings)->nameFor('203.0.113.42')
        );
        $this->assertSame(1, $this->rows('event_log', 'event_type', 'mail_dmarc_source_names_resolved'));
        $this->assertSame(1, $this->armed());
    }

    /** A handler that throws ends its own chain: this one says so and goes on. */
    public function testAFailureIsJournaledAndTheChainGoesOn(): void
    {
        $broken = $this->createStub(ReverseLookup::class);
        $broken->method('namesFor')->willThrowException(new \RuntimeException('secret'));

        (new ResolveDmarcSourceNamesHandler($broken))->handle([], $this->context);

        $this->assertSame(1, $this->rows('event_log', 'event_type', 'mail_dmarc_source_names_failed'));
        $this->assertSame(1, $this->armed());
    }

    private function armed(): int
    {
        return $this->rows('scheduled_actions', 'task_key', ResolveDmarcSourceNamesHandler::TASK_KEY);
    }

    private function rows(string $table, string $column, string $value): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $statement->execute([$value]);

        return (int) $statement->fetchColumn();
    }
}
