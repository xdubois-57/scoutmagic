<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Finance\Api\CommunicationAlreadyIssued;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Task\IndexCommunicationsHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * An installation that lived before issue #2201: receivables in no
 * registry, some sharing a communication, and movements in no index.
 */
#[Group('database')]
final class IndexCommunicationsHandlerTest extends TestCase
{
    use UsesProductionEngine;

    private const COMMUNICATION = '+++123/4567/89002+++';
    private const OTHER = '+++100/0000/00034+++';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private ExpectedReceivableRepository $receivables;
    private TransactionRepository $transactions;
    private int $yearId;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $this->accountId = $accounts->create('Unité', Account::TYPE_BANK, null, 'BE00000000000001', 'Unité', 'intendant');
        $accounts->updateStatus($this->accountId, Account::STATUS_ACTIVE);
    }

    public function testWhatWasThereBeforeIsRegisteredAndIndexedThenTheTaskEnds(): void
    {
        $this->declareSetting();
        $first = $this->olderReceivable(1, self::COMMUNICATION, '2024-03-01 10:00:00');
        $second = $this->olderReceivable(2, self::COMMUNICATION, '2025-03-01 10:00:00');
        $this->olderReceivable(3, self::OTHER, '2025-04-01 10:00:00');
        $movement = $this->olderMovement('VIREMENT 097/0000/00097');

        $this->handle();

        $this->assertSame(
            ['+++100/0000/00034+++' => '2025-04-01 10:00:00', self::COMMUNICATION => '2024-03-01 10:00:00'],
            $this->pdo->query('SELECT communication, first_issued_at FROM finance_issued_communications
                ORDER BY communication')->fetchAll(\PDO::FETCH_KEY_PAIR)
        );
        $this->assertFalse($this->transactions->hasUnindexedCommunications());
        $this->assertSame($movement, $this->transactions->findCarrying('+++097/0000/00097+++')[0]->id);

        // The pair is told by its ids, never by the communication; and kept.
        $entry = $this->journal('communications_shared');
        $this->assertCount(1, $entry);
        $this->assertStringContainsString("[[{$first},{$second}]]", str_replace(' ', '', $entry[0]));
        $this->assertStringNotContainsString('123/4567', $entry[0]);
        $this->assertSame(self::COMMUNICATION, $this->receivables->findById($second)?->communication);
        try {
            $this->receivables->create('news', 9, $this->accountId, 2500, self::COMMUNICATION, null);
            $this->fail('A third receivable took a shared communication.');
        } catch (CommunicationAlreadyIssued) {
            $this->assertNotSame('', $this->done());
        }

        $this->assertSame(0, $this->pending(), 'nothing left: not rearmed');
        IndexCommunicationsHandler::bootstrap($this->scheduler(), $this->settings());
        $this->assertSame(0, $this->pending(), 'nor seeded again');
    }

    /** Deleting one of three entered the communication: nothing is left to register, two still share it. */
    public function testASharedCommunicationAlreadyRegisteredIsToldAllTheSame(): void
    {
        $this->declareSetting();
        $first = $this->olderReceivable(1, self::COMMUNICATION, '2024-03-01 10:00:00');
        $second = $this->olderReceivable(2, self::COMMUNICATION, '2025-03-01 10:00:00');
        $this->receivables->registerExistingCommunications();

        $this->handle();

        $entry = $this->journal('communications_shared');
        $this->assertCount(1, $entry);
        $this->assertStringContainsString("[[{$first},{$second}]]", str_replace(' ', '', $entry[0]));
    }

    /** The marker ends the task for good: never before the warning is written. */
    public function testAWarningThatCannotBeWrittenIsTriedAgain(): void
    {
        $this->declareSetting();
        $this->olderReceivable(1, self::COMMUNICATION, '2024-03-01 10:00:00');
        $this->olderReceivable(2, self::COMMUNICATION, '2025-03-01 10:00:00');
        $this->pdo->exec('ALTER TABLE event_log RENAME TO event_log_away');

        try {
            $this->handle();
            $this->fail('The journal was written.');
        } catch (\PDOException) {
            $this->assertSame('', $this->done());
            $this->assertSame(1, $this->pending());
        } finally {
            $this->pdo->exec('ALTER TABLE event_log_away RENAME TO event_log');
        }

        $this->handle();

        $this->assertCount(1, $this->journal('communications_shared'));
        $this->assertNotSame('', $this->done());
    }

    public function testEverySharedCommunicationIsNamed(): void
    {
        $this->declareSetting();
        $last = 0;
        for ($i = 0; $i < 21; $i++) {
            $communication = sprintf('+++000/0000/%05d+++', $i);
            $this->olderReceivable(2 * $i, $communication, '2024-03-01 10:00:00');
            $last = $this->olderReceivable(2 * $i + 1, $communication, '2024-03-01 10:00:00');
        }

        $this->handle();

        $entries = $this->journal('communications_shared');
        $this->assertCount(2, $entries);
        $this->assertStringContainsString("{$last}]]", str_replace(' ', '', implode('', $entries)));
    }

    public function testAnUnreadableMovementIsToldAndDoesNotHoldTheRest(): void
    {
        $this->declareSetting();
        $unreadable = $this->olderMovement('x');
        $this->pdo->exec("UPDATE finance_transactions SET label = 'abîmé' WHERE id = {$unreadable}");
        $this->olderMovement('VIREMENT 123/4567/89002');

        $this->handle();

        $this->assertTrue($this->transactions->hasUnindexedCommunications(), 'what it carries is not known');
        $this->assertSame(['read' => 0, 'unreadable' => 0], $this->transactions->indexNextCommunications(10));
        $this->assertNotSame('', $this->done(), 'the task ends all the same');
        $this->assertFalse($this->receivables->mayBeGenerated(self::COMMUNICATION));
        $this->assertCount(1, $this->journal('communications_index_unreadable'));
        $this->assertSame([], $this->journal('communications_shared'));
    }

    /** A backup older than the setting brings the task back, and it ends again. */
    public function testItIsSeededUntilTheMarkerIsThereAndComesBackWithoutIt(): void
    {
        IndexCommunicationsHandler::bootstrap($this->scheduler(), $this->settings());
        $this->assertSame(1, $this->pending());

        $this->pdo->exec('DELETE FROM scheduled_actions');
        $this->handle();
        $this->assertSame(1, $this->pending(), 'the marker could not be written: again later');
        $this->assertSame('', $this->done());
    }

    public function testTheBatchIsBounded(): void
    {
        $this->olderMovement('a');
        $this->olderMovement('b');
        $this->olderMovement('c');

        $this->assertSame(['read' => 2, 'unreadable' => 0], $this->transactions->indexNextCommunications(2));
        $this->assertTrue($this->transactions->hasUnindexedCommunications());
        $this->assertSame(['read' => 1, 'unreadable' => 0], $this->transactions->indexNextCommunications(2));
        $this->assertFalse($this->transactions->hasUnindexedCommunications());
    }

    private function olderReceivable(int $reference, string $communication, string $at): int
    {
        $this->pdo->prepare('INSERT INTO finance_expected_receivables
            (source_module, source_reference_id, account_id, amount_due_cents, communication, created_at)
            VALUES (?, ?, ?, ?, ?, ?)')->execute(['news', $reference, $this->accountId, 2500, $communication, $at]);

        return (int) $this->pdo->lastInsertId();
    }

    private function olderMovement(string $label): int
    {
        $id = $this->transactions->create(
            $this->accountId,
            $this->yearId,
            uniqid('ref-', true),
            '2026-10-01',
            $label,
            40.0,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            '2026-10-01 10:00:00'
        );
        $this->pdo->exec('DELETE FROM finance_movement_communications');
        $this->pdo->exec('UPDATE finance_transactions SET communications_indexed = 0');

        return $id;
    }

    /** @return list<string> message and context of the entries of that type */
    private function journal(string $type): array
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (in_array($type, $row, true)) {
                $rows[] = implode(' ', array_map('strval', $row));
            }
        }

        return $rows;
    }

    private function pending(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions
            WHERE task_key = 'index_communications' AND status = 'pending'")->fetchColumn();
    }

    private function done(): string
    {
        return (string) $this->settings()->get(IndexCommunicationsHandler::DONE_SETTING, 'finance', '');
    }

    /** As the manifest declares it: undeclared, the marker is never written. */
    private function declareSetting(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/finance/module.json'), true);
        $declared = array_column($manifest['settings'], null, 'key')[IndexCommunicationsHandler::DONE_SETTING];
        $this->settings()->register(
            $declared['key'],
            $declared['default_value'],
            $declared['type'],
            $declared['label'],
            $declared['description'],
            'finance',
            null,
            null,
            $declared['editable']
        );
    }

    private function scheduler(): SchedulerService
    {
        return new SchedulerService(new SchedulerRepository($this->pdo));
    }

    private function settings(): SettingService
    {
        return new SettingService(new SettingRepository($this->pdo));
    }

    private function handle(): void
    {
        (new IndexCommunicationsHandler())->handle([], new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings(),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        ));
    }
}
