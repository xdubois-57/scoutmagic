<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\AuthenticatorAppRepository;
use Core\Security\EncryptionService;
use Core\Security\StrongAuthRepository;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * StrongAuthRepository on the engine production runs (issue #2261): the
 * column of schema/core.sql, the one query the policy decides from, and
 * choose()/unchoose() deciding on rowCount() — rows CHANGED on MySQL and
 * MariaDB, which is what « already chosen » relies on.
 */
#[Group('database')]
final class StrongAuthRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private StrongAuthRepository $repository;
    private AuthenticatorAppRepository $apps;
    private int $account;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new StrongAuthRepository($this->pdo);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->account = (new UserAccountRepository($this->pdo, $encryption))->create('renforce@example.org')->id;
    }

    public function testTheFactsOfAnAccountWithNothing(): void
    {
        $this->assertSame(
            ['chosen' => false, 'has_password' => false, 'has_app' => false],
            $this->repository->factsOf($this->account)
        );
        $this->assertNull($this->repository->factsOf($this->account + 1000));
    }

    public function testTheFactsFollowThePasswordTheAppAndTheChoice(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $this->account]);
        $this->apps->save($this->account, random_bytes(20), 100);

        $this->assertTrue($this->repository->choose($this->account, new \DateTimeImmutable('2026-12-31 10:00:00')));

        $this->assertSame(
            ['chosen' => true, 'has_password' => true, 'has_app' => true],
            $this->repository->factsOf($this->account)
        );
    }

    /** The staff's counter (D7): every active account, with the same facts, a deactivated one left out. */
    public function testTheFactsOfEveryActiveAccountAtOnce(): void
    {
        $users = new UserAccountRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $withAll = $users->create('complet@example.org')->id;
        $inactive = $users->create('inactif@example.org')->id;
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $withAll]);
        $this->apps->save($withAll, random_bytes(20), 100);
        $this->repository->choose($withAll, new \DateTimeImmutable('2026-12-31 10:00:00'));
        $this->pdo->prepare('UPDATE user_accounts SET is_active = 0 WHERE id = ?')->execute([$inactive]);

        $facts = $this->repository->factsOfActiveAccounts();

        $this->assertSame(['chosen' => false, 'has_password' => false, 'has_app' => false], $facts[$this->account]);
        $this->assertSame(['chosen' => true, 'has_password' => true, 'has_app' => true], $facts[$withAll]);
        $this->assertArrayNotHasKey($inactive, $facts);
    }

    public function testChoosingIsRecordedOnceAndUnchoosingOnce(): void
    {
        $this->assertTrue($this->repository->choose($this->account, new \DateTimeImmutable()));
        $this->assertFalse($this->repository->choose($this->account, new \DateTimeImmutable()), 'Already chosen.');
        $this->assertTrue($this->repository->unchoose($this->account));
        $this->assertFalse($this->repository->unchoose($this->account), 'Already off.');
    }
}
