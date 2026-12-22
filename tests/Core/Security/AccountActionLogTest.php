<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Config\AppClock;
use Core\Security\AccountActionLog;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AccountActionLogTest extends TestCase
{
    private \PDO $pdo;
    private AccountActionLog $log;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->log = new AccountActionLog($this->pdo);
    }

    public function testItCountsOneAccountAndOneScopeWithinTheWindow(): void
    {
        $this->log->record('a', 1);
        $this->log->record('a', 1);
        $this->log->record('b', 1);
        $this->log->record('a', 2);
        $this->insert('a', 1, '-61 minutes');

        self::assertCount(2, $this->log->recent('a', 1, 60));
        self::assertCount(3, $this->log->recent('a', 1, 90));
        self::assertSame([], $this->log->recent('c', 1, 60));
    }

    public function testAClaimPastTheMaximumIsRefusedAndNotRecorded(): void
    {
        $this->insert('a', 1, '-61 minutes');

        self::assertTrue($this->log->claim('a', 1, 2, 60));
        self::assertTrue($this->log->claim('a', 1, 2, 60));
        self::assertFalse($this->log->claim('a', 1, 2, 60));
        self::assertCount(2, $this->log->recent('a', 1, 60));
        self::assertTrue($this->log->claim('a', 2, 2, 60), 'somebody else');
    }

    public function testRowsPastTheRetentionGoWithTheNextOne(): void
    {
        $this->insert('a', 1, '-25 hours');
        $this->insert('a', 1, '-23 hours');

        $this->log->record('b', 2);

        self::assertSame(
            2,
            (int) $this->pdo->query('SELECT COUNT(*) FROM account_action_log')->fetchColumn()
        );
    }

    private function insert(string $scope, int $account, string $when): void
    {
        $this->pdo->prepare('INSERT INTO account_action_log (scope, user_account_id, created_at) VALUES (?, ?, ?)')
            ->execute([$scope, $account, AppClock::now()->modify($when)->format('Y-m-d H:i:s')]);
    }
}
