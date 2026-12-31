<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\AuthenticatorAppRepository;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The two decisions AuthenticatorAppRepository takes on rowCount() after
 * an UPDATE (issue #2261), on the engine production runs: the anti-replay
 * claim of a period, and « replace if there is one ». MySQL and MariaDB
 * report rows CHANGED where SQLite reports rows MATCHED, so the premise is
 * asserted first.
 */
#[Group('database')]
final class AuthenticatorAppRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private AuthenticatorAppRepository $repository;
    private int $account;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->account = (new UserAccountRepository($this->pdo, $encryption))->create('totp@example.org')->id;
    }

    public function testThisEngineReportsChangedRowsNotMatchedOnes(): void
    {
        $this->repository->save($this->account, random_bytes(20), 100);
        $stmt = $this->pdo->prepare('UPDATE account_totp_secrets SET last_accepted_period = 100 WHERE user_account_id = ?');
        $stmt->execute([$this->account]);

        $this->assertSame(0, $stmt->rowCount(), 'The premise: an UPDATE that changes nothing counts nothing.');
    }

    public function testAPeriodIsClaimedOnceAndOnlyForward(): void
    {
        $this->repository->save($this->account, random_bytes(20), 100);

        $this->assertTrue($this->repository->acceptPeriod($this->account, 101));
        $this->assertFalse($this->repository->acceptPeriod($this->account, 101), 'The same period again.');
        $this->assertFalse($this->repository->acceptPeriod($this->account, 100), 'An earlier one.');
        $this->assertTrue($this->repository->acceptPeriod($this->account, 102));
        $this->assertNotNull($this->repository->find($this->account)?->lastUsedAt);
    }

    public function testSavingTwiceInTheSameSecondStillReplaces(): void
    {
        $first = random_bytes(20);
        $second = random_bytes(20);

        $this->assertFalse($this->repository->save($this->account, $first, 100));
        $this->assertTrue($this->repository->save($this->account, $second, 100));
        $this->assertSame($second, $this->repository->secretOf($this->account)['secret'] ?? null);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM account_totp_secrets')->fetchColumn());
    }

    public function testTheAppGoesWithTheAccount(): void
    {
        $this->repository->save($this->account, random_bytes(20), 100);
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$this->account]);

        $this->assertFalse($this->repository->exists($this->account));
    }
}
